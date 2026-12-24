<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\ResultLinks;
use CMI\Payment\Model\Transaction;
use Magento\Framework\Data\Form\FormKey;
use Magento\Sales\Model\Order;

/** What the customer is told about a CMI payment, and whether they may pay again. */
class CustomerResult
{
    /** @var PaymentStarter */
    private $starter;
    /** @var ResultLinks */
    private $links;

    /** @var FormKey */
    private $formKey;

    public function __construct(PaymentStarter $starter, ResultLinks $links, FormKey $formKey)
    {
        $this->starter = $starter;
        $this->links = $links;
        $this->formKey = $formKey;
    }

    /**
     * @param bool $approvedByCmi CMI's signed return said "approved" (the callback may be on its way)
     *
     * @return array{state: string, label: string, message: string, confirming: bool, retry_url: string, retry_fields: array<string, string>, form_key: string, refresh_url: string, increment_id: string}
     * @param \CMI\Payment\Model\Transaction|null $transaction
     * @param \Magento\Sales\Model\Order $order
     */
    public function describe($transaction, Order $order, $approvedByCmi = false)
    {
        $texts = [
            PaymentState::CONFIRMED => [__('Payment successful'), __('Your card payment was accepted.')],
            PaymentState::PRE_CONFIRMATION_REQUIRED => [__('Payment authorized'), __('Your payment was authorized. The amount will be charged when the shop confirms your order.')],
            PaymentState::VOIDED => [__('Payment cancelled'), __('The shop cancelled this payment. You were not charged.')],
            PaymentState::CLIENT_CANCELLED => [__('Payment cancelled'), __('You cancelled the payment.')],
            PaymentState::REFUNDED => [__('Payment refunded'), __('This payment was refunded.')],
            PaymentState::FAILED => [__('Payment not completed'), __('The card payment was not accepted. You can try again.')],
            PaymentState::INITIATED => [__('Awaiting payment'), __('We have not received the result of your card payment yet.')],
        ];
        $state = $transaction ? $transaction->getPaymentState() : PaymentState::INITIATED;
        list($label, $message) = isset($texts[$state]) ? $texts[$state] : $texts[PaymentState::INITIATED];
        if ($state === PaymentState::FAILED && $order->getState() === Order::STATE_CANCELED) {
            $message = __('The card payment was not accepted and the order was cancelled.');
        }
        $confirming = $approvedByCmi && in_array($state, ['', PaymentState::INITIATED], true);
        if ($confirming) {
            $label = __('Payment being confirmed');
            $message = __('CMI accepted your card payment and is confirming it to the shop. Your order will be updated in a few moments and you will receive an e-mail. Please do not pay again.');
        }
        $retry = !$confirming && $this->starter->canPay($order, $transaction);

        return [
            'state' => $state,
            'label' => (string) $label,
            'message' => (string) $message,
            'confirming' => $confirming,
            // Pay again posts a form (with the form key): a link could be opened by anyone it reaches.
            'retry_url' => $retry ? $this->links->retryUrl($order) : '',
            'retry_fields' => $retry ? $this->links->formFields($order, ResultLinks::RETRY, $transaction) : [],
            'form_key' => $retry ? (string) $this->formKey->getFormKey() : '',
            'refresh_url' => $this->links->resultPageUrl($order),
            'increment_id' => (string) $order->getIncrementId(),
        ];
    }
}
