<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Payment\TransactionGuard;
use CMI\Payment\Model\Protocol\ApiException;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository as Repo;

/**
 * Automatic status checks (Complete Kit) of orders left awaiting payment: the CMI callback
 * failed or never came, or the customer was declined and left (CMI then sends nothing).
 *
 * Read-only towards CMI: only ever sends status queries, never confirms, voids or refunds.
 * Checks run about 15 minutes, 1 h 15 and 7 h 15 after the customer was sent to CMI, from
 * Magento's cron.
 */
class PendingChecker
{
    /** @var Settings */
    private $settings;
    /** @var Repo */
    private $repository;
    /** @var TransactionManager */
    private $manager;
    /** @var OrderUpdater */
    private $orders;

    public function __construct(Settings $settings, Repo $repository, TransactionManager $manager, OrderUpdater $orders)
    {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->manager = $manager;
        $this->orders = $orders;
    }

    /**
     * @return int number of orders checked
     * @param int $limit
     */
    public function runDue($limit = 20)
    {
        $checked = 0;
        foreach ($this->repository->findDueChecks(time(), $limit) as $transaction) {
            if ($this->check($transaction)) {
                ++$checked;
            }
        }

        return $checked;
    }

    /**
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return bool
     */
    public function check(Transaction $transaction)
    {
        if (!$this->settings->isApiEnabled($transaction->getStoreId())) {
            $transaction->setData('next_check_at', 0);
            $this->repository->save($transaction);

            return false;
        }
        if (!$this->repository->acquireLock($transaction)) {
            return false;
        }
        try {
            $transaction = $this->repository->refresh($transaction);
            $order = $this->orders->orderOf($transaction);
            if ($order && $transaction->getPaymentState() === PaymentState::CONFIRMED
                && !PaymentState::isCapturedTransStat($transaction->text('trans_stat'))) {
                return $this->checkCapture($transaction, $order);
            }
            if (!$order || !PaymentState::isAwaitingPayment($transaction->getPaymentState()) || !$this->orders->isAwaiting($order)) {
                $transaction->setData('next_check_at', 0);
                $this->repository->save($transaction);

                return false;
            }

            $checksDone = $transaction->integer('pending_checks') + 1;
            $lastCheck = PaymentState::pendingCheckDelay($checksDone) === null;
            try {
                $status = $this->manager->queryStatus($transaction);
                $notFound = TransactionGuard::isNotFound($status);
                if (!$notFound && PaymentState::pendingCheckApplies((string) $status['TRANS_STAT'], $lastCheck, (string) $status['ProcReturnCode'])) {
                    $result = $this->manager->sync($transaction, $status);
                    $transaction = $this->repository->refresh($transaction);
                    $order = $this->orders->orderOf($transaction);
                    if ($result['status'] === 'FOREIGN' || !$order || !$this->orders->isAwaiting($order)) {
                        // Paid, authorized, or another website's payment: no more checks.
                        $transaction->setData('next_check_at', 0);
                        $this->repository->save($transaction);

                        return true;
                    }
                    if ($lastCheck && $result['status'] === 'DECLINED') {
                        $this->cancelUnpaid($transaction, (string) __('Automatic check: the payment is still declined on CMI hours after the customer was sent there. The order was cancelled.'));
                    }
                } elseif ($lastCheck && $notFound) {
                    // Still no payment hours later: the customer left. Cancel the order so its
                    // products return to stock.
                    $this->cancelUnpaid($transaction, (string) __('Automatic check: still no payment on CMI hours after the customer was sent there. The order was cancelled.'));
                }
            } catch (ApiException $e) {
                $this->repository->log($transaction, Repo::LOG_WARNING, (string) __('Automatic check: CMI could not be reached (%1).', $e->getMessage()));
            }

            $delay = PaymentState::pendingCheckDelay($checksDone);
            $transaction->setData('pending_checks', $checksDone);
            $transaction->setData('next_check_at', $delay !== null ? time() + $delay : 0);
            $this->repository->save($transaction);

            return true;
        } finally {
            $this->repository->releaseLock($transaction);
        }
    }

    /**
     * A payment recorded as captured from CMI's callback: make sure CMI captured it. When it
     * did not, the order (already invoiced) is put on hold so that it is not shipped unpaid.
     * @return bool
     */
    private function checkCapture(Transaction $transaction, \Magento\Sales\Model\Order $order)
    {
        $checksDone = $transaction->integer('pending_checks') + 1;
        $delay = PaymentState::pendingCheckDelay($checksDone);
        $result = $this->manager->verifyCapture($transaction, $delay === null);
        $transaction = $this->repository->refresh($transaction);
        $transaction->setData('pending_checks', $checksDone);
        $transaction->setData('next_check_at', $result === 'retry' && $delay !== null ? time() + $delay : 0);
        $this->repository->save($transaction);
        if ($result === 'amount_mismatch') {
            $message = (string) __('CMI shows a payment of a different amount than the order\'s (see the CMI payment history). The order was put on hold: do not ship it before checking the payment in the CMI back office.');
            $this->repository->log($transaction, Repo::LOG_ERROR, $message);
            $this->orders->hold($order, $message);
        } elseif ($result === 'not_captured') {
            $message = (string) __('CMI did not capture the payment of this order (state at CMI: %1). The order was put on hold: do not ship it before checking the payment in the CMI back office.', $transaction->text('trans_stat') !== '' ? $transaction->text('trans_stat') : (string) __('unknown'));
            $this->repository->log($transaction, Repo::LOG_ERROR, $message);
            $this->orders->hold($order, $message);
        }

        return true;
    }

    /**
     * @return void
     * @param string $message
     */
    private function cancelUnpaid(Transaction $transaction, $message)
    {
        $message = (string) $message;
        $order = $this->orders->orderOf($transaction);
        if (!$order || !$this->orders->isAwaiting($order)) {
            return;
        }
        $transaction->setPaymentState(PaymentState::FAILED);
        $this->repository->save($transaction);
        if ($this->orders->cancel($order, $message)) {
            $this->repository->log($transaction, Repo::LOG_INFO, $message);
        }
    }
}
