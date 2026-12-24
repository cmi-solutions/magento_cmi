<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Gateway\Command;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\SyncContext;
use CMI\Payment\Model\Service\TransactionManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;

/**
 * Invoice > Capture Online of a pre-authorized order: confirms the payment on CMI (PostAuth).
 */
class CaptureCommand implements CommandInterface
{
    /** @var TransactionManager */
    private $manager;
    /** @var PaymentTransactions */
    private $transactions;
    /** @var SyncContext */
    private $sync;
    /** @var Settings */
    private $settings;

    public function __construct(TransactionManager $manager, PaymentTransactions $transactions, SyncContext $sync, Settings $settings)
    {
        $this->manager = $manager;
        $this->transactions = $transactions;
        $this->sync = $sync;
        $this->settings = $settings;
    }

    /**
     * @throws LocalizedException
     * @param mixed[] $commandSubject
     */
    public function execute(array $commandSubject)
    {
        /** @var Payment $payment */
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        /** @var Order $order */
        $order = $payment->getOrder();
        $transaction = $this->transactions->forOrder($order);

        if ($this->sync->isOffline()) {
            // Already captured on CMI (e.g. in the CMI back office): only recorded in Magento.
            $payment->setTransactionId(PaymentTransactions::transactionId($transaction, $this->sync->answer(), 'capture'));
            $payment->setIsTransactionClosed(true);

            return null;
        }
        if (!$this->settings->isApiEnabled((int) $order->getStoreId())) {
            throw new LocalizedException(__('Capturing from Magento needs the CMI Complete Kit. Confirm the payment in the CMI back office, then create the invoice with Capture Offline.'));
        }
        if (abs((float) SubjectReader::readAmount($commandSubject) - (float) $order->getBaseGrandTotal()) > 0.009) {
            throw new LocalizedException(__('CMI pre-authorizations are confirmed in full: invoice the whole order.'));
        }
        $result = $this->manager->confirm($transaction);
        if (!$result->success) {
            throw new LocalizedException(__('%1', $result->message));
        }
        $payment->setTransactionId(PaymentTransactions::transactionId($transaction, $result->answer, 'capture'));
        $payment->setIsTransactionClosed(true);
        $order->addStatusHistoryComment($result->message);

        return null;
    }
}
