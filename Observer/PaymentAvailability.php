<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Observer;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\PaymentRequest;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;

/**
 * CMI is offered at checkout only when the payment can be made: the connection to CMI is set
 * up and the cart's amount can be charged in MAD (MAD cart, MAD base currency, or a rate from
 * the base currency to MAD).
 */
class PaymentAvailability implements ObserverInterface
{
    /** @var PaymentRequest */
    private $paymentRequest;

    public function __construct(PaymentRequest $paymentRequest)
    {
        $this->paymentRequest = $paymentRequest;
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        /** @var MethodInterface|null $method */
        $method = $observer->getEvent()->getData('method_instance');
        /** @var DataObject|null $result */
        $result = $observer->getEvent()->getData('result');
        if (!$method || !$result || $method->getCode() !== Settings::METHOD_CODE || !$result->getData('is_available')) {
            return;
        }
        /** @var Quote|null $quote */
        $quote = $observer->getEvent()->getData('quote');
        if (!$quote) {
            return;
        }
        $charge = $this->paymentRequest->charge(
            (string) $quote->getQuoteCurrencyCode(),
            (float) $quote->getGrandTotal(),
            (string) $quote->getBaseCurrencyCode(),
            (float) $quote->getBaseGrandTotal(),
            (int) $quote->getStoreId()
        );
        // An empty cart total (still being calculated) is not a reason to hide CMI.
        if (!is_array($charge) && !($charge === PaymentRequest::ERROR_RATE && (float) $quote->getBaseGrandTotal() <= 0)) {
            $result->setData('is_available', false);
        }
    }
}
