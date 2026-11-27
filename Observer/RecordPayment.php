<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Observer;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\PaymentRequest;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Records the CMI payment of an order just placed (OrderId, amount in MAD), so it is known even
 * if the customer never reaches CMI's page, and the automatic checks can follow it.
 */
class RecordPayment implements ObserverInterface
{
    /** @var PaymentRequest */
    private $paymentRequest;
    /** @var Log */
    private $log;

    public function __construct(PaymentRequest $paymentRequest, Log $log)
    {
        $this->paymentRequest = $paymentRequest;
        $this->log = $log;
    }

    /**
     * @param \Magento\Framework\Event\Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $orders = [];
        $order = $observer->getEvent()->getData('order');
        if ($order instanceof Order) {
            $orders[] = $order;
        }
        foreach ((array) $observer->getEvent()->getData('orders') as $multishipping) {
            if ($multishipping instanceof Order) {
                $orders[] = $multishipping;
            }
        }
        foreach ($orders as $placed) {
            if (!$placed->getId() || !$placed->getPayment() || $placed->getPayment()->getMethod() !== Settings::METHOD_CODE) {
                continue;
            }
            try {
                $this->paymentRequest->recordAttempt($placed);
            } catch (\Exception $e) {
                // The payment page records it again when the customer reaches it.
                $this->log->error('CMI: payment record of order ' . $placed->getIncrementId() . ' not created: ' . $e->getMessage());
            }
        }
    }
}
