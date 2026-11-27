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
 * Void (CMI actions): voids a pre-authorization on CMI by cancelling the order, or on CMI only
 * when the order can no longer be cancelled (for example a payment approved by CMI after the
 * order was cancelled). Opened with a link (Magento 2.0's orders grid), it asks first.
 */
class VoidPreauth extends AbstractAction
{
    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        if (!$this->getRequest()->isPost()) {
            $order = $this->order();

            return $this->confirmation(
                (string) __('Void the payment'),
                (string) __('Void the pre-authorization of order #%1 on CMI and cancel the order? The customer will not be charged.', $order ? $order->getIncrementId() : ''),
                (string) __('Void')
            );
        }

        return $this->run(AdminActions::VOID, function (Order $order, Transaction $transaction) {
            return $this->actions->void($order, $transaction);
        });
    }
}
