<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Block\Adminhtml\Order\View\Tab;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Protocol\CmiProtocol;
use CMI\Payment\Model\Service\AdminActions;
use CMI\Payment\Model\Service\LegacyTransactions;
use CMI\Payment\Model\Service\TransactionManager;
use CMI\Payment\Model\Source\PaymentStateOptions;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Block\Widget\Tab\TabInterface;
use Magento\Framework\Registry;
use Magento\Sales\Model\Order;

/**
 * "CMI payment" tab of the order page: the OrderId, amounts and state at CMI, the payment's
 * history, and the CMI actions (Check CMI, Confirm, Void, Refund), as in the orders grid.
 */
class CmiPayment extends Template implements TabInterface
{
    /** @var string */
    protected $_template = 'CMI_Payment::order/cmi_payment.phtml';

    /** @var Registry */
    private $registry;
    /** @var TransactionRepository */
    private $repository;
    /** @var LegacyTransactions */
    private $legacy;
    /** @var Settings */
    private $settings;
    /** @var TransactionManager */
    private $manager;
    /** @var PaymentStateOptions */
    private $states;
    /** @var AdminActions */
    private $actions;
    /** @var Transaction|null|false */
    private $transaction = false;

    public function __construct(
        Context $context,
        Registry $registry,
        TransactionRepository $repository,
        LegacyTransactions $legacy,
        Settings $settings,
        TransactionManager $manager,
        PaymentStateOptions $states,
        AdminActions $actions,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->registry = $registry;
        $this->repository = $repository;
        $this->legacy = $legacy;
        $this->settings = $settings;
        $this->manager = $manager;
        $this->states = $states;
        $this->actions = $actions;
    }

    /**
     * @return \Magento\Sales\Model\Order|null
     */
    public function getOrder()
    {
        $order = $this->registry->registry('current_order');

        return $order instanceof Order ? $order : null;
    }

    /**
     * @return \CMI\Payment\Model\Transaction|null
     */
    public function getTransaction()
    {
        if ($this->transaction === false) {
            $order = $this->getOrder();
            $this->transaction = $order ? ($this->repository->findByOrderId((int) $order->getId()) !== null ? $this->repository->findByOrderId((int) $order->getId()) : $this->legacy->forOrder($order)) : null;
        }

        return $this->transaction ?: null;
    }

    /**
     * @return bool
     */
    public function isCmiOrder()
    {
        $order = $this->getOrder();

        return $order && $order->getPayment() && $order->getPayment()->getMethod() === Settings::METHOD_CODE;
    }

    /** @return array<string, mixed> what the template shows */
    public function getPanel()
    {
        $order = $this->getOrder();
        $transaction = $this->getTransaction();
        if (!$order || !$transaction) {
            return [];
        }
        $storeId = (int) $order->getStoreId();
        $state = $transaction->getPaymentState();
        $balance = $transaction->balance();
        $last = $transaction->getLastResponse();
        $api = $this->settings->isApiEnabled($storeId);
        $id = ['order_id' => (int) $order->getId()];

        return [
            'oid' => $transaction->getOid(),
            'state' => $state,
            'state_label' => $this->states->label(PaymentStateOptions::displayState($transaction)),
            'test' => $transaction->text('environment') === Settings::ENV_TEST,
            'legacy' => $transaction->isLegacy(),
            'charged' => $transaction->hasKnownAmount() ? CmiProtocol::formatAmount($balance['total']) . ' ' . $transaction->text('currency_iso') : (string) __('not recorded (order paid with version 1.x)'),
            'converted' => $transaction->isConverted() ? CmiProtocol::formatAmount($transaction->number('amount_order')) . ' ' . $transaction->text('order_currency') : '',
            'refunded' => $balance['refunded'] > 0 ? CmiProtocol::formatAmount($balance['refunded']) . ' ' . $transaction->text('currency_iso') : '',
            // After refunds: what remains charged (the amount charged is then shown struck through).
            'remaining' => $balance['refunded'] > 0 && $transaction->hasKnownAmount() ? CmiProtocol::formatAmount(max(0.0, $balance['remaining'])) . ' ' . $transaction->text('currency_iso') : '',
            'trans_id' => (string) (isset($last['TransId']) ? $last['TransId'] : ''),
            'auth_code' => (string) (isset($last['AuthCode']) ? $last['AuthCode'] : ''),
            'card' => $transaction->cardLastDigits() !== '' ? trim($transaction->cardBrand() . ' **** ' . $transaction->cardLastDigits()) : '',
            'api' => $api,
            'preauth_days' => $state === PaymentState::PRE_CONFIRMATION_REQUIRED ? $this->manager->preauthWarningDays($transaction, false) : 0,
            'actions' => array_values(array_filter(AdminActions::forState($state, $api), function ($action) {
                $action = (string) $action;
                return $this->actions->isAllowed($action);
            })),
            'hint' => $this->hint($state, $api),
            'check_url' => $this->getUrl('cmi/transaction/check', $id),
            'confirm_url' => $this->getUrl('cmi/transaction/confirm', $id),
            'void_url' => $this->getUrl('cmi/transaction/voidPreauth', $id),
            'refund_url' => $this->getUrl('cmi/transaction/refund', $id),
            'logs' => $this->repository->logs($transaction),
        ];
    }

    /**
     * @param string $state
     * @param bool $api
     * @return string
     */
    private function hint($state, $api)
    {
        $state = (string) $state;
        $api = (bool) $api;
        if (!$api) {
            return (string) __('CMI Standard Kit: confirm, void and refund payments in the CMI back office, then record them in Magento (invoice with Capture Offline, Cancel, credit memo with Refund Offline). The Complete Kit does it from here.');
        }
        if ($state === PaymentState::PRE_CONFIRMATION_REQUIRED) {
            return (string) __('Confirm captures the payment on CMI and invoices the order. Void cancels the order on CMI and in Magento: the customer is not charged.');
        }

        return '';
    }

    /**
     * @return bool
     */
    public function canCheck()
    {
        $order = $this->getOrder();

        return $order !== null && $this->settings->isApiEnabled((int) $order->getStoreId()) && $this->_authorization->isAllowed('CMI_Payment::actions');
    }

    public function getTabLabel()
    {
        return __('CMI payment');
    }

    public function getTabTitle()
    {
        return __('CMI payment');
    }

    public function canShowTab()
    {
        return $this->isCmiOrder();
    }

    public function isHidden()
    {
        return !$this->isCmiOrder();
    }
}
