<?php

declare(strict_types=1);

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

    /** @return int number of orders checked */
    public function runDue(int $limit = 20): int
    {
        $checked = 0;
        foreach ($this->repository->findDueChecks(time(), $limit) as $transaction) {
            if ($this->check($transaction)) {
                ++$checked;
            }
        }

        return $checked;
    }

    public function check(Transaction $transaction): bool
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

    private function cancelUnpaid(Transaction $transaction, string $message): void
    {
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
