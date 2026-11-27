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
 * history, and what the merchant can do (Check CMI, Void at CMI).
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
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->registry = $registry;
        $this->repository = $repository;
        $this->legacy = $legacy;
        $this->settings = $settings;
        $this->manager = $manager;
        $this->states = $states;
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
        $authorization = $order->getPayment() ? $order->getPayment()->getAuthorizationTransaction() : false;

        return [
            'oid' => $transaction->getOid(),
            'state' => $state,
            'state_label' => $this->states->label($state),
            'test' => $transaction->text('environment') === Settings::ENV_TEST,
            'legacy' => $transaction->isLegacy(),
            'charged' => $transaction->hasKnownAmount() ? CmiProtocol::formatAmount($balance['total']) . ' ' . $transaction->text('currency_iso') : (string) __('not recorded (order paid with version 1.x)'),
            'converted' => $transaction->isConverted() ? CmiProtocol::formatAmount($transaction->number('amount_order')) . ' ' . $transaction->text('order_currency') : '',
            'refunded' => $balance['refunded'] > 0 ? CmiProtocol::formatAmount($balance['refunded']) . ' ' . $transaction->text('currency_iso') : '',
            'trans_id' => (string) (isset($last['TransId']) ? $last['TransId'] : ''),
            'auth_code' => (string) (isset($last['AuthCode']) ? $last['AuthCode'] : ''),
            'card' => $transaction->cardLastDigits() !== '' ? trim($transaction->cardBrand() . ' **** ' . $transaction->cardLastDigits()) : '',
            'api' => $api,
            'preauth_days' => $state === PaymentState::PRE_CONFIRMATION_REQUIRED ? $this->manager->preauthWarningDays($transaction, false) : 0,
            'can_void_at_cmi' => $api && $state === PaymentState::PRE_CONFIRMATION_REQUIRED && !($authorization && !$authorization->getIsClosed()),
            'hint' => $this->hint($state, $api, (bool) ($authorization && !$authorization->getIsClosed())),
            'check_url' => $this->getUrl('cmi/transaction/check', ['order_id' => (int) $order->getId()]),
            'void_url' => $this->getUrl('cmi/transaction/voidPreauth', ['order_id' => (int) $order->getId()]),
            'logs' => $this->repository->logs($transaction),
        ];
    }

    /**
     * @param string $state
     * @param bool $api
     * @param bool $openAuthorization
     * @return string
     */
    private function hint($state, $api, $openAuthorization)
    {
        $state = (string) $state;
        $api = (bool) $api;
        $openAuthorization = (bool) $openAuthorization;
        if (!$api) {
            return (string) __('CMI Standard Kit: confirm, void and refund payments in the CMI back office, then record them in Magento (invoice with Capture Offline, Cancel, credit memo with Refund Offline). The Complete Kit does it from here.');
        }
        if ($state === PaymentState::PRE_CONFIRMATION_REQUIRED && $openAuthorization) {
            return (string) __('To confirm the payment, create the invoice with Capture Online. To void it, click Cancel (or Void).');
        }
        if ($state === PaymentState::CONFIRMED) {
            return (string) __('To refund, open the invoice and create a credit memo with Refund (online): the amount is refunded on CMI.');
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
