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
 * Refund (CMI actions): the form to enter the amount (the whole remaining amount by default),
 * shown in a window (requested with isAjax) or as a page, then an online credit memo of that
 * amount, refunded on CMI.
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
        $ajax = (bool) $this->getRequest()->getParam('isAjax');
        $order = $this->order();
        $transaction = $order ? $this->transaction($order) : null;
        if (!$order || !$transaction || !$this->actions->isAllowed(AdminActions::REFUND)) {
            if ($ajax) {
                return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                    ->setContents('<div class="message message-error cmi-refund-done">' . $this->escape((string) __('No CMI payment was found for this order.')) . '</div>');
            }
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
            if ($ajax) {
                return $this->resultFactory->create(ResultFactory::TYPE_RAW)->setContents((string) $block->toHtml());
            }
        }

        return $page;
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
