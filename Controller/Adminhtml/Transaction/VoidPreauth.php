<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Payment\PaymentState;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;

/**
 * Void at CMI: voids a pre-authorization that Magento no longer manages, for example one
 * approved by CMI after the order was cancelled. Orders with an open authorization use
 * Magento's own Cancel and Void.
 */
class VoidPreauth extends AbstractAction
{
    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        // Magento 2.0 to 2.2 do not restrict actions to an HTTP method.
        if (!$this->getRequest()->isPost()) {
            throw new NotFoundException(__('Page not found.'));
        }
        $order = $this->order();
        $transaction = $order ? $this->transaction($order) : null;
        if (!$order || !$transaction || $transaction->getPaymentState() !== PaymentState::PRE_CONFIRMATION_REQUIRED) {
            $this->messageManager->addErrorMessage(__('This order has no CMI pre-authorization to void.'));

            return $this->back($order);
        }
        $authorization = $order->getPayment()->getAuthorizationTransaction();
        if ($authorization && !$authorization->getIsClosed()) {
            $this->messageManager->addErrorMessage(__('Use the Cancel (or Void) button of the order: it voids the pre-authorization on CMI.'));

            return $this->back($order);
        }
        $result = $this->manager->void($transaction);
        if ($result->success) {
            $order->addStatusHistoryComment($result->message);
            $this->orderRepository->save($order);
            $this->messageManager->addSuccessMessage($result->message);
        } else {
            $this->messageManager->addErrorMessage($result->message);
        }

        return $this->back($order);
    }
}
