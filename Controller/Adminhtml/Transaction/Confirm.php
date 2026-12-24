<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Service\AdminActions;
use CMI\Payment\Model\Transaction;
use Magento\Sales\Model\Order;

/**
 * Confirm (CMI actions): captures a pre-authorization on CMI and invoices the order. Opened with
 * a link (Magento 2.0's orders grid), it asks first.
 */
class Confirm extends AbstractAction
{
    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        if (!$this->getRequest()->isPost()) {
            $order = $this->order();

            return $this->confirmation(
                (string) __('Confirm the payment'),
                (string) __('Capture the pre-authorized payment of order #%1 on CMI? The order is invoiced.', $order ? $order->getIncrementId() : ''),
                (string) __('Confirm')
            );
        }

        return $this->run(AdminActions::CONFIRM, function (Order $order, Transaction $transaction) {
            return $this->actions->confirm($order, $transaction);
        });
    }
}
