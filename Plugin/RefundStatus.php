<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\OrderUpdater;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Model\Order\Creditmemo;

/**
 * After every credit memo of a CMI order (CMI actions, order page, online or offline), the order
 * status says what was refunded: "Partially refunded", or Closed once the payment is all refunded.
 */
class RefundStatus
{
    /** @var OrderUpdater */
    private $orders;
    /** @var Log */
    private $log;

    public function __construct(OrderUpdater $orders, Log $log)
    {
        $this->orders = $orders;
        $this->log = $log;
    }

    /**
     * @param mixed $result the credit memo
     * @return mixed
     */
    public function afterRefund(CreditmemoManagementInterface $subject, $result)
    {
        $order = $result instanceof Creditmemo ? $result->getOrder() : null;
        if ($order && $order->getPayment() && $order->getPayment()->getMethod() === Settings::METHOD_CODE) {
            try {
                $this->orders->markRefunded($order);
            } catch (\Exception $e) {
                $this->log->error('CMI: status after the refund of order ' . $order->getIncrementId() . ' not set: ' . $e->getMessage());
            }
        }

        return $result;
    }
}
