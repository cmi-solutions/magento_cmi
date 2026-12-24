<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Gateway\Command;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\PaymentRequest;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Sales\Model\Order;

/**
 * Order placed with CMI: it waits for the payment on CMI's page ("Awaiting CMI payment"),
 * without the order e-mail, which is sent once CMI approves the payment.
 */
class InitializeCommand implements CommandInterface
{
    /** @var PaymentRequest */
    private $paymentRequest;

    public function __construct(PaymentRequest $paymentRequest)
    {
        $this->paymentRequest = $paymentRequest;
    }

    /**
     * @throws LocalizedException when the order cannot be paid with CMI
     * @param mixed[] $commandSubject
     */
    public function execute(array $commandSubject)
    {
        $payment = SubjectReader::readPayment($commandSubject)->getPayment();
        /** @var Order $order */
        $order = $payment->getOrder();

        if (!$this->paymentRequest->hasValidName($order->getBillingAddress())) {
            throw new LocalizedException(__('To pay by card with CMI, please enter your name in Latin letters in your billing address.'));
        }
        $charge = $this->paymentRequest->chargeOrder($order);
        if ($charge === PaymentRequest::ERROR_RATE) {
            throw new LocalizedException(__('Card payment with CMI is not available for this currency. Please choose another payment method.'));
        }
        if (!is_array($charge)) {
            throw new LocalizedException(__('Card payment with CMI is not available at the moment. Please choose another payment method.'));
        }

        $order->setCanSendNewEmailFlag(false);
        /** @var DataObject $stateObject */
        $stateObject = $commandSubject['stateObject'];
        $stateObject->setData('state', Order::STATE_PENDING_PAYMENT);
        $stateObject->setData('status', Settings::STATUS_AWAITING);
        $stateObject->setData('is_notified', false);

        return null;
    }
}
