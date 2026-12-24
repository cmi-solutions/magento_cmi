<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Observer;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;

/**
 * Once a CMI payment is captured (invoice paid), the order gets the status chosen in
 * "Order status after capture", instead of Magento's default "Processing".
 */
class CapturedStatus implements ObserverInterface
{
    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $invoice = $observer->getEvent()->getData('invoice');
        if (!$invoice instanceof Invoice) {
            return;
        }
        $order = $invoice->getOrder();
        if (!$order instanceof Order || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE) {
            return;
        }
        $status = $this->settings->capturedStatus((int) $order->getStoreId());
        if ($order->getState() === Order::STATE_PROCESSING
            && in_array((string) $order->getStatus(), ['processing', Settings::STATUS_PREAUTHORIZED], true)
            && $order->getStatus() !== $status) {
            $order->setStatus($status);
        }
    }
}
