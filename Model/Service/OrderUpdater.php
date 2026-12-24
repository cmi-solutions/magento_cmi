<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Transaction;
use Magento\Framework\DB\TransactionFactory as DbTransactionFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction as PaymentTransaction;
use Magento\Sales\Model\Service\InvoiceService;

/**
 * Applies a CMI payment's outcome to its Magento order: statuses, payment transactions,
 * invoice and e-mails.
 */
class OrderUpdater
{
    /** @var OrderRepositoryInterface */
    private $orderRepository;
    /** @var Settings */
    private $settings;
    /** @var InvoiceService */
    private $invoiceService;
    /** @var DbTransactionFactory */
    private $dbTransactionFactory;
    /** @var OrderSender */
    private $orderSender;
    /** @var InvoiceSender */
    private $invoiceSender;
    /** @var SyncContext */
    private $sync;
    /** @var OrderStatuses */
    private $statuses;
    /** @var Log */
    private $log;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        Settings $settings,
        InvoiceService $invoiceService,
        DbTransactionFactory $dbTransactionFactory,
        OrderSender $orderSender,
        InvoiceSender $invoiceSender,
        SyncContext $sync,
        OrderStatuses $statuses,
        Log $log
    ) {
        $this->orderRepository = $orderRepository;
        $this->settings = $settings;
        $this->invoiceService = $invoiceService;
        $this->dbTransactionFactory = $dbTransactionFactory;
        $this->orderSender = $orderSender;
        $this->invoiceSender = $invoiceSender;
        $this->sync = $sync;
        $this->statuses = $statuses;
        $this->log = $log;
    }

    /**
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return \Magento\Sales\Model\Order|null
     */
    public function orderOf(Transaction $transaction)
    {
        if ($transaction->getOrderId() <= 0) {
            return null;
        }
        try {
            /** @var Order $order */
            $order = $this->orderRepository->get($transaction->getOrderId());

            return $order;
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * Whether the order still waits for its payment on CMI.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    public function isAwaiting(Order $order)
    {
        return $order->getState() === Order::STATE_PENDING_PAYMENT;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    public function isPaid(Order $order)
    {
        return (float) $order->getBaseTotalPaid() > 0.0001;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    public function isClosed(Order $order)
    {
        return in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true);
    }

    /**
     * The payment was declined: the order keeps waiting (the customer may pay again).
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $message
     * @return void
     */
    public function markDeclined(Order $order, $message)
    {
        if (!$this->isAwaiting($order)) {
            return;
        }
        $order->setStatus(Settings::STATUS_DECLINED);
        $order->addStatusHistoryComment($message, Settings::STATUS_DECLINED);
        $this->orderRepository->save($order);
    }

    /**
     * The payment is pre-authorized on CMI: an open authorization, captured later with
     * Invoice > Capture Online (Complete Kit) or in the CMI back office.
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param mixed[] $answer
     * @param string $message
     * @return void
     */
    public function markPreauthorized(Order $order, Transaction $transaction, array $answer, $message)
    {
        if ($this->isPaid($order) || $this->isClosed($order)) {
            return;
        }
        /** @var Payment $payment */
        $payment = $order->getPayment();
        if (!$payment->getAuthorizationTransaction()) {
            $payment->setTransactionId($this->transactionId($transaction, $answer, 'auth'));
            $payment->setIsTransactionClosed(false);
            $payment->setTransactionAdditionalInfo(PaymentTransaction::RAW_DETAILS, $this->rawDetails($answer));
            $payment->registerAuthorizationNotification((float) $order->getBaseGrandTotal());
        }
        $order->setState(Order::STATE_PROCESSING)->setStatus(Settings::STATUS_PREAUTHORIZED);
        $order->addStatusHistoryComment($this->withTestNotice($message, $transaction), Settings::STATUS_PREAUTHORIZED);
        $this->orderRepository->save($order);
        $this->sendOrderEmail($order);
    }

    /**
     * The payment is captured on CMI: the order is invoiced and paid, with the status chosen
     * in the settings.
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param mixed[] $answer
     * @param string $message
     * @return void
     */
    public function markCaptured(Order $order, Transaction $transaction, array $answer, $message)
    {
        if ($this->isPaid($order) || $this->isClosed($order)) {
            return;
        }
        /** @var Payment $payment */
        $payment = $order->getPayment();
        $invoice = null;
        $authorization = $payment->getAuthorizationTransaction();
        if ($authorization && !$authorization->getIsClosed() && $order->canInvoice()) {
            // Pre-authorized in Magento, captured on CMI (back office): Magento's own capture,
            // which closes the authorization, without sending anything to CMI.
            $invoice = $this->sync->offline($answer, function () use ($order) {
                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
                $invoice->register();
                $order->addRelatedObject($invoice);

                return $invoice;
            });
        } else {
            $payment->setTransactionId($this->transactionId($transaction, $answer, 'capture'));
            $payment->setIsTransactionClosed(true);
            $payment->setTransactionAdditionalInfo(PaymentTransaction::RAW_DETAILS, $this->rawDetails($answer));
            $payment->registerCaptureNotification((float) $order->getBaseTotalDue(), true);
            $invoice = $payment->getCreatedInvoice();
        }
        $status = $this->settings->capturedStatus((int) $order->getStoreId());
        $order->setState(Order::STATE_PROCESSING)->setStatus($status);
        $order->addStatusHistoryComment($this->withTestNotice($message, $transaction), $status);

        $save = $this->dbTransactionFactory->create();
        if ($invoice instanceof Invoice) {
            $save->addObject($invoice);
        }
        $save->addObject($order)->save();

        $this->sendOrderEmail($order);
        if ($invoice instanceof Invoice && !$invoice->getEmailSent()) {
            try {
                $this->invoiceSender->send($invoice);
            } catch (\Exception $e) {
                $this->log->error('CMI: invoice e-mail of order ' . $order->getIncrementId() . ' not sent: ' . $e->getMessage());
            }
        }
    }

    /**
     * After a refund of a CMI order: "Partially refunded" while a part of the payment remains, closed
     * once it is all refunded (Magento leaves an order open after a refund made as an amount, when
     * its items were not refunded one by one).
     *
     * @return void
     */
    public function markRefunded(Order $order)
    {
        $paid = (float) $order->getBaseTotalPaid();
        $refunded = (float) $order->getBaseTotalRefunded();
        if ($refunded <= 0.0001 || $paid <= 0.0001 || !in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
            return;
        }
        if ($refunded >= $paid - 0.0001) {
            if ($order->getState() === Order::STATE_CLOSED) {
                return;
            }
            $status = (string) $order->getConfig()->getStateDefaultStatus(Order::STATE_CLOSED);
            $order->setState(Order::STATE_CLOSED)->setStatus($status);
            $order->addStatusHistoryComment((string) __('The CMI payment is fully refunded: the order is closed.'), $status);
        } else {
            if ($order->getState() === Order::STATE_CLOSED || $order->getStatus() === Settings::STATUS_PARTIALLY_REFUNDED) {
                return;
            }
            $this->statuses->ensurePartiallyRefunded();
            $order->setStatus(Settings::STATUS_PARTIALLY_REFUNDED);
        }
        $this->orderRepository->save($order);
    }

    /**
     * Cancel an order (stock returned) without sending anything to CMI.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $message
     * @return bool
     */
    public function cancel(Order $order, $message)
    {
        if (!$order->canCancel()) {
            return false;
        }
        $this->sync->offline([], static function () use ($order) {
            $order->cancel();
        });
        $order->addStatusHistoryComment($message);
        $this->orderRepository->save($order);

        return true;
    }

    /**
     * Put an order on hold (it cannot be shipped or invoiced until released), with a comment.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $message
     * @return void
     */
    public function hold(Order $order, $message)
    {
        if ($order->canHold()) {
            $order->hold();
        }
        $order->addStatusHistoryComment($message);
        $this->orderRepository->save($order);
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @param string $message
     * @return void
     */
    public function addComment(Order $order, $message)
    {
        $order->addStatusHistoryComment($message);
        $this->orderRepository->save($order);
    }

    /**
     * @return void
     */
    private function sendOrderEmail(Order $order)
    {
        if ($order->getEmailSent()) {
            return;
        }
        try {
            // The order e-mail is held back at checkout (CanSendNewEmailFlag) until CMI's answer.
            $order->setCanSendNewEmailFlag(true);
            $this->orderSender->send($order);
        } catch (\Exception $e) {
            $this->log->error('CMI: order e-mail of order ' . $order->getIncrementId() . ' not sent: ' . $e->getMessage());
        }
    }

    /**
     * Payments made on CMI's test platform say so on the order: no real money was taken.
     *
     * @param string $message
     * @return string
     */
    private function withTestNotice($message, Transaction $transaction)
    {
        $message = (string) $message;
        if ($transaction->text('environment') !== Settings::ENV_TEST) {
            return $message;
        }

        return $message . ' ' . __('TEST: paid on CMI\'s test platform, no real payment was made. Do not ship this order.');
    }

    /**
     * Magento transaction ID: CMI's TransId, unique per order.
     *
     * @param string $type
     * @return string
     */
    private function transactionId(Transaction $transaction, array $answer, $type)
    {
        $type = (string) $type;
        $transId = trim((string) (isset($answer['TransId']) ? $answer['TransId'] : ''));

        return ($transId !== '' ? $transId : $transaction->getOid()) . '-' . $type;
    }

    /**
     * CMI's answer as shown on Magento's transaction page (no secrets, card masked).
     *
     * @return mixed[]
     */
    private function rawDetails(array $answer)
    {
        $details = [];
        foreach (['oid', 'ReturnOid', 'Response', 'ProcReturnCode', 'ErrMsg', 'TransId', 'HostRefNum', 'AuthCode', 'mdStatus', 'MaskedPan', 'EXTRA_CARDBRAND', 'amount', 'currency', 'TRANS_STAT', 'CHARGE_TYPE_CD'] as $field) {
            if (isset($answer[$field]) && is_scalar($answer[$field]) && trim((string) $answer[$field]) !== '') {
                $details[$field] = (string) substr(strip_tags((string) $answer[$field]), 0, 255);
            }
        }

        return $details;
    }
}
