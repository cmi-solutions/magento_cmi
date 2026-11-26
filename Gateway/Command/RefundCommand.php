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
use CMI\Payment\Model\Service\TransactionManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;

/**
 * Credit memo with Refund (online): refunds the amount on CMI (Credit), fully or partly.
 */
class RefundCommand implements CommandInterface
{
    /** @var TransactionManager */
    private $manager;
    /** @var PaymentTransactions */
    private $transactions;
    /** @var Settings */
    private $settings;

    public function __construct(TransactionManager $manager, PaymentTransactions $transactions, Settings $settings)
    {
        $this->manager = $manager;
        $this->transactions = $transactions;
        $this->settings = $settings;
    }

    /** @throws LocalizedException */
    public function execute(array $commandSubject)
    {
        /** @var Payment $payment */
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        /** @var Order $order */
        $order = $payment->getOrder();
        if (!$this->settings->isApiEnabled((int) $order->getStoreId())) {
            throw new LocalizedException(__('Refunding from Magento needs the CMI Complete Kit. Refund the payment in the CMI back office, then use Refund Offline.'));
        }
        $transaction = $this->transactions->forOrder($order);
        $creditmemo = $payment->getCreditmemo();
        $reason = $creditmemo && $creditmemo->getCustomerNote() ? (string) $creditmemo->getCustomerNote() : '';
        $result = $this->manager->refund($transaction, (float) SubjectReader::readAmount($commandSubject), $reason);
        if (!$result->success) {
            throw new LocalizedException(__('%1', $result->message));
        }
        $payment->setTransactionId(PaymentTransactions::transactionId($transaction, $result->answer, 'refund'));
        $payment->setIsTransactionClosed(true);
        $payment->setShouldCloseParentTransaction($result->code === 'full');
        $order->addCommentToStatusHistory($result->message);

        return null;
    }
}
