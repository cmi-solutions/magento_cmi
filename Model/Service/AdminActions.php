<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Transaction;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService;

/**
 * The CMI actions of the orders grid and of the order's CMI tab (Complete Kit): Check CMI,
 * Confirm, Void and Refund. They run Magento's own operations, which call CMI: an invoice captured
 * online (PostAuth), the order's cancellation (Void), an online credit memo (Credit), so orders,
 * invoices and credit memos stay as if made from the order page.
 */
class AdminActions
{
    const CHECK = 'check';
    const CONFIRM = 'confirm';
    const VOID = 'void';
    const REFUND = 'refund';

    /** The permissions each action needs, besides CMI_Payment::actions. */
    const RESOURCES = [
        self::CHECK => [],
        self::CONFIRM => ['Magento_Sales::invoice'],
        self::VOID => ['Magento_Sales::cancel'],
        self::REFUND => ['Magento_Sales::creditmemo'],
    ];

    /** @var AuthorizationInterface */
    private $authorization;
    /** @var TransactionManager */
    private $manager;
    /** @var InvoiceService */
    private $invoices;
    /** @var TransactionFactory */
    private $dbTransactions;
    /** @var OrderManagementInterface */
    private $orderManagement;
    /** @var OrderRepositoryInterface */
    private $orderRepository;
    /** @var CreditmemoFactory */
    private $creditmemos;
    /** @var CreditmemoManagementInterface */
    private $creditmemoManagement;

    public function __construct(
        AuthorizationInterface $authorization,
        TransactionManager $manager,
        InvoiceService $invoices,
        TransactionFactory $dbTransactions,
        OrderManagementInterface $orderManagement,
        OrderRepositoryInterface $orderRepository,
        CreditmemoFactory $creditmemos,
        CreditmemoManagementInterface $creditmemoManagement
    ) {
        $this->authorization = $authorization;
        $this->manager = $manager;
        $this->invoices = $invoices;
        $this->dbTransactions = $dbTransactions;
        $this->orderManagement = $orderManagement;
        $this->orderRepository = $orderRepository;
        $this->creditmemos = $creditmemos;
        $this->creditmemoManagement = $creditmemoManagement;
    }

    /**
     * The actions a payment in this state allows (Complete Kit only; Check CMI is always there).
     *
     * @return string[]
     * @param string $state
     * @param bool $apiEnabled
     */
    public static function forState($state, $apiEnabled)
    {
        if (!$apiEnabled) {
            return [];
        }
        $actions = [self::CHECK];
        if ($state === PaymentState::PRE_CONFIRMATION_REQUIRED) {
            $actions[] = self::CONFIRM;
            $actions[] = self::VOID;
        } elseif ($state === PaymentState::CONFIRMED) {
            $actions[] = self::REFUND;
        }

        return $actions;
    }

    /**
     * Whether the admin user may run this action.
     *
     * @param string $action
     * @return bool
     */
    public function isAllowed($action)
    {
        $resources = self::RESOURCES; // isset() only takes variables before PHP 7.0
        if (!isset($resources[$action]) || !$this->authorization->isAllowed('CMI_Payment::actions')) {
            return false;
        }
        foreach ($resources[$action] as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Confirm a pre-authorization: the order is invoiced with Capture Online (PostAuth on CMI).
     *
     * @throws LocalizedException
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return string
     */
    public function confirm(Order $order, Transaction $transaction)
    {
        if ($transaction->getPaymentState() !== PaymentState::PRE_CONFIRMATION_REQUIRED) {
            throw new LocalizedException(__('This order has no CMI pre-authorization to confirm.'));
        }
        if (!$order->canInvoice()) {
            throw new LocalizedException(__('This order cannot be invoiced, so its payment cannot be confirmed from Magento.'));
        }
        $invoice = $this->invoices->prepareInvoice($order);
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
        $invoice->register();
        $invoice->getOrder()->setIsInProcess(true);
        $this->dbTransactions->create()->addObject($invoice)->addObject($invoice->getOrder())->save();

        return (string) __('The payment was confirmed on CMI and the order invoiced.');
    }

    /**
     * Void a pre-authorization: the order is cancelled (which voids it on CMI and returns the items
     * to stock); if Magento cannot cancel the order, the pre-authorization is voided on CMI only.
     *
     * @throws LocalizedException
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return string
     */
    public function void(Order $order, Transaction $transaction)
    {
        if ($transaction->getPaymentState() !== PaymentState::PRE_CONFIRMATION_REQUIRED) {
            throw new LocalizedException(__('This order has no CMI pre-authorization to void.'));
        }
        if ($order->canCancel()) {
            $this->orderManagement->cancel((int) $order->getId());

            return (string) __('The pre-authorization was voided on CMI and the order cancelled.');
        }
        $result = $this->manager->void($transaction);
        if (!$result->success) {
            throw new LocalizedException(__('%1', $result->message));
        }
        $order->addStatusHistoryComment($result->message);
        $this->orderRepository->save($order);

        return $result->message;
    }

    /**
     * What can still be refunded online, in the order's base currency.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return float
     */
    public function refundable(Order $order)
    {
        return max(0.0, round((float) $order->getBaseTotalPaid() - (float) $order->getBaseTotalRefunded(), 2));
    }

    /**
     * Refund an amount (base currency) with an online credit memo: the whole remaining amount
     * refunds the items and shipping as Magento does; a smaller amount is a credit memo of that
     * amount (an adjustment refund).
     *
     * @throws LocalizedException
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param float $amount
     * @param string $reason
     * @return string
     */
    public function refund(Order $order, Transaction $transaction, $amount, $reason = '')
    {
        if ($transaction->getPaymentState() !== PaymentState::CONFIRMED) {
            throw new LocalizedException(__('This order has no captured CMI payment to refund.'));
        }
        $refundable = $this->refundable($order);
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > $refundable + 0.001) {
            throw new LocalizedException(__('Enter an amount between 0.01 and %1.', $order->getBaseCurrency()->formatTxt($refundable)));
        }
        $invoice = null;
        foreach ($order->getInvoiceCollection() as $candidate) {
            if ($candidate->canRefund()) {
                $invoice = $candidate;
                break;
            }
        }
        if (!$invoice) {
            throw new LocalizedException(__('This order has no paid invoice to refund.'));
        }
        $invoice->setOrder($order);
        $data = [];
        if (abs($amount - $refundable) >= 0.005 || (float) $order->getBaseTotalRefunded() > 0) {
            $qtys = [];
            foreach ($order->getAllItems() as $item) {
                $qtys[(int) $item->getId()] = 0;
            }
            $data = ['qtys' => $qtys, 'shipping_amount' => 0, 'adjustment_positive' => $amount];
        }
        $creditmemo = $this->creditmemos->createByInvoice($invoice, $data);
        if ($reason !== '') {
            $creditmemo->setCustomerNote($reason);
        }
        $this->creditmemoManagement->refund($creditmemo, false);

        return (string) __('%1 refunded on CMI; a credit memo was created.', $order->getBaseCurrency()->formatTxt($amount));
    }
}
