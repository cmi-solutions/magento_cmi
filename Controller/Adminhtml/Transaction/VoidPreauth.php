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
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Model\Order;

/**
 * Void (CMI actions): voids a pre-authorization on CMI by cancelling the order, or on CMI only
 * when the order can no longer be cancelled (for example a payment approved by CMI after the
 * order was cancelled).
 */
class VoidPreauth extends AbstractAction implements HttpPostActionInterface
{
    public function execute(): ResultInterface
    {
        return $this->run(AdminActions::VOID, function (Order $order, Transaction $transaction): string {
            return $this->actions->void($order, $transaction);
        });
    }
}
