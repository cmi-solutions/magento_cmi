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
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Model\Order;

/**
 * Refund (CMI actions): a page to enter the amount (the whole remaining amount by default), then
 * an online credit memo of that amount, refunded on CMI.
 */
class Refund extends AbstractAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public function execute(): ResultInterface
    {
        if ($this->getRequest()->isPost()) {
            $amount = (float) str_replace([' ', ','], ['', '.'], (string) $this->getRequest()->getParam('amount'));
            $reason = trim(strip_tags((string) $this->getRequest()->getParam('reason')));

            return $this->run(AdminActions::REFUND, function (Order $order, Transaction $transaction) use ($amount, $reason): string {
                return $this->actions->refund($order, $transaction, $amount, $reason);
            });
        }
        $order = $this->order();
        $transaction = $order ? $this->transaction($order) : null;
        if (!$order || !$transaction || !$this->actions->isAllowed(AdminActions::REFUND)) {
            $this->messageManager->addErrorMessage(__('No CMI payment was found for this order.'));

            return $this->back($order);
        }
        /** @var \Magento\Backend\Model\View\Result\Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('Magento_Sales::sales_order');
        $page->getConfig()->getTitle()->prepend(__('Refund on CMI: order #%1', $order->getIncrementId()));
        $block = $page->getLayout()->getBlock('cmi.refund');
        if ($block) {
            $block->setData('order', $order)->setData('transaction', $transaction)
                ->setData('refundable', $this->actions->refundable($order))
                ->setData('back', (string) $this->getRequest()->getParam('back'));
        }

        return $page;
    }
}
