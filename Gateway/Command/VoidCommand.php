<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Gateway\Command;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\SyncContext;
use CMI\Payment\Model\Service\TransactionManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;

/**
 * Void, or Cancel of a pre-authorized order: voids the pre-authorization on CMI.
 */
class VoidCommand implements CommandInterface
{
    /** @var TransactionManager */
    private $manager;
    /** @var PaymentTransactions */
    private $transactions;
    /** @var SyncContext */
    private $sync;
    /** @var Settings */
    private $settings;
    /** @var bool Cancel of the order (true) or Void (false) */
    private $cancelling;

    public function __construct(TransactionManager $manager, PaymentTransactions $transactions, SyncContext $sync, Settings $settings, bool $cancelling = false)
    {
        $this->manager = $manager;
        $this->transactions = $transactions;
        $this->sync = $sync;
        $this->settings = $settings;
        $this->cancelling = $cancelling;
    }

    /** @throws LocalizedException */
    public function execute(array $commandSubject)
    {
        /** @var Payment $payment */
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        /** @var Order $order */
        $order = $payment->getOrder();
        $transaction = $this->transactions->forOrder($order);

        if ($this->sync->isOffline() || !PaymentState::canConfirm($transaction->getPaymentState())) {
            // Nothing (left) to void on CMI: no live pre-authorization is recorded.
            return null;
        }
        if (!$this->settings->isApiEnabled((int) $order->getStoreId())) {
            if ($this->cancelling) {
                $order->addCommentToStatusHistory((string) __('The order was cancelled in Magento only: void its pre-authorization in the CMI back office (CMI Standard Kit).'));

                return null;
            }
            throw new LocalizedException(__('Voiding from Magento needs the CMI Complete Kit. Void the payment in the CMI back office, then cancel the order.'));
        }
        $result = $this->manager->void($transaction);
        if (!$result->success) {
            throw new LocalizedException(__('%1', $result->message));
        }
        $payment->setTransactionId(PaymentTransactions::transactionId($transaction, $result->answer, 'void'));
        $order->addCommentToStatusHistory($this->cancelling ? $result->message : $result->message . ' ' . __('Cancel the order to return its items to stock.'));

        return null;
    }
}
