<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\AdminActions;
use CMI\Payment\Model\Service\LegacyTransactions;
use CMI\Payment\Model\Service\TransactionManager;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * CMI actions of the orders grid and of the order's CMI tab, allowed by the "CMI payment"
 * permission (and, for Confirm, Void and Refund, Magento's own invoice, cancel and credit memo
 * permissions).
 */
abstract class AbstractAction extends Action
{
    const ADMIN_RESOURCE = 'CMI_Payment::actions';

    /** @var OrderRepositoryInterface */
    protected $orderRepository;
    /** @var TransactionRepository */
    protected $repository;
    /** @var LegacyTransactions */
    protected $legacy;
    /** @var TransactionManager */
    protected $manager;
    /** @var AdminActions */
    protected $actions;

    public function __construct(
        Context $context,
        OrderRepositoryInterface $orderRepository,
        TransactionRepository $repository,
        LegacyTransactions $legacy,
        TransactionManager $manager,
        AdminActions $actions
    ) {
        parent::__construct($context);
        $this->orderRepository = $orderRepository;
        $this->repository = $repository;
        $this->legacy = $legacy;
        $this->manager = $manager;
        $this->actions = $actions;
    }

    /**
     * Checked here rather than left to Magento: on Magento 2.0.0 the parent class reads its own
     * ADMIN_RESOURCE (self::), which lets any admin user in.
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }

    /**
     * @return \Magento\Sales\Model\Order|null
     */
    protected function order()
    {
        $id = (int) $this->getRequest()->getParam('order_id');
        if ($id <= 0) {
            return null;
        }
        try {
            $order = $this->orderRepository->get($id);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        if (!$order instanceof Order || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE) {
            return null;
        }

        return $order;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return \CMI\Payment\Model\Transaction|null
     */
    protected function transaction(Order $order)
    {
        return $this->repository->findByOrderId((int) $order->getId()) !== null ? $this->repository->findByOrderId((int) $order->getId()) : $this->legacy->forOrder($order);
    }

    /**
     * Back to the orders grid when the action came from it, otherwise to the order.
     *
     * @param \Magento\Sales\Model\Order|null $order
     * @return \Magento\Backend\Model\View\Result\Redirect
     */
    protected function back($order)
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        if (!$order || $this->getRequest()->getParam('back') === 'grid') {
            return $redirect->setPath('sales/order/index');
        }

        return $redirect->setPath('sales/order/view', ['order_id' => (int) $order->getId()]);
    }

    /**
     * Run one of the CMI actions on the requested order and go back with its message.
     *
     * @param callable $operation function (Order, Transaction): string, may throw
     * @param string $action
     * @return \Magento\Backend\Model\View\Result\Redirect
     */
    protected function run($action, callable $operation)
    {
        // Every CMI action changes the payment or the order: only a form posted from the admin,
        // with its form key, runs one (never a link, an image or a page of another site).
        if (!$this->getRequest()->isPost() || !$this->_formKeyValidator->validate($this->getRequest())) {
            $this->messageManager->addErrorMessage(__('Invalid request: CMI actions are run from the buttons of the order or of the orders grid.'));

            return $this->back(null);
        }
        $order = $this->order();
        $transaction = $order ? $this->transaction($order) : null;
        if (!$order || !$transaction) {
            $this->messageManager->addErrorMessage(__('No CMI payment was found for this order.'));

            return $this->back($order);
        }
        if (!$this->actions->isAllowed($action)) {
            $this->messageManager->addErrorMessage(__('You are not allowed to do this action on CMI payments.'));

            return $this->back($order);
        }
        try {
            $this->messageManager->addSuccessMessage(__('Order #%1: %2', $order->getIncrementId(), $operation($order, $transaction)));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->messageManager->addErrorMessage(__('Order #%1: %2', $order->getIncrementId(), $e->getMessage()));
        } catch (\Exception $e) {
            $this->messageManager->addExceptionMessage($e, __('Order #%1: the action failed. See var/log/cmi_payment.log.', $order->getIncrementId()));
        }

        return $this->back($order);
    }

    /**
     * A page asking to confirm an action, whose button posts it. Magento 2.0's orders grid opens
     * its actions with a link (2.1 and later post them after their own confirmation).
     *
     * @param string $title
     * @param string $message
     * @param string $button
     * @return \Magento\Framework\Controller\ResultInterface
     */
    protected function confirmation($title, $message, $button)
    {
        $order = $this->order();
        if (!$order) {
            $this->messageManager->addErrorMessage(__('No CMI payment was found for this order.'));

            return $this->back(null);
        }
        $back = (string) $this->getRequest()->getParam('back');
        /** @var \Magento\Backend\Model\View\Result\Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('Magento_Sales::sales_order');
        $page->getConfig()->getTitle()->prepend($title);
        $block = $page->getLayout()->getBlock('cmi.action.confirm');
        if ($block) {
            $params = ['order_id' => (int) $order->getId()] + ($back === 'grid' ? ['back' => 'grid'] : []);
            $block->setData('message', $message)->setData('button', $button)
                ->setData('action_url', $this->getUrl('*/*/*', $params))
                ->setData('back_url', $back === 'grid' ? $this->getUrl('sales/order/index') : $this->getUrl('sales/order/view', ['order_id' => (int) $order->getId()]));
        }

        return $page;
    }
}
