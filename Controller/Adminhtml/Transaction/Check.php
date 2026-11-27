<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Service\AdminActions;
use CMI\Payment\Model\Transaction;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

/** Check CMI: reads the payment's state at CMI and updates the order. */
class Check extends AbstractAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public function execute(): ResultInterface
    {
        return $this->run(AdminActions::CHECK, function (Order $order, Transaction $transaction): string {
            $result = $this->manager->check($transaction);
            if (!$result->success) {
                throw new LocalizedException(__('%1', $result->message));
            }

            return $result->message;
        });
    }
}
