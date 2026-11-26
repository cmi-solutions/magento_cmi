<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Payment\PaymentState;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;

/**
 * Void at CMI: voids a pre-authorization that Magento no longer manages, for example one
 * approved by CMI after the order was cancelled. Orders with an open authorization use
 * Magento's own Cancel and Void.
 */
class VoidPreauth extends AbstractAction implements HttpPostActionInterface
{
    public function execute(): ResultInterface
    {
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
            $order->addCommentToStatusHistory($result->message);
            $this->orderRepository->save($order);
            $this->messageManager->addSuccessMessage($result->message);
        } else {
            $this->messageManager->addErrorMessage($result->message);
        }

        return $this->back($order);
    }
}
