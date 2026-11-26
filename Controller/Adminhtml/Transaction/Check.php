<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;

/**
 * Check CMI: reads the payment's state at CMI and brings the order in line (order page button,
 * protected by the admin URL key, and the CMI payment tab, by the form key).
 */
class Check extends AbstractAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public function execute(): ResultInterface
    {
        $order = $this->order();
        $transaction = $order ? $this->transaction($order) : null;
        if (!$order || !$transaction) {
            $this->messageManager->addErrorMessage(__('No CMI payment was found for this order.'));

            return $this->back($order);
        }
        $result = $this->manager->check($transaction);
        if ($result->success) {
            $this->messageManager->addSuccessMessage($result->message);
        } else {
            $this->messageManager->addErrorMessage($result->message);
        }

        return $this->back($order);
    }
}
