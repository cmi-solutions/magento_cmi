<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Adminhtml\Transaction;

use CMI\Payment\Model\Config\Settings;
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

/** Actions of the CMI payment tab, allowed by the "CMI payment" permission. */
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

    public function __construct(
        Context $context,
        OrderRepositoryInterface $orderRepository,
        TransactionRepository $repository,
        LegacyTransactions $legacy,
        TransactionManager $manager
    ) {
        parent::__construct($context);
        $this->orderRepository = $orderRepository;
        $this->repository = $repository;
        $this->legacy = $legacy;
        $this->manager = $manager;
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
     * @param \Magento\Sales\Model\Order|null $order
     * @return \Magento\Backend\Model\View\Result\Redirect
     */
    protected function back($order)
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        return $order ? $redirect->setPath('sales/order/view', ['order_id' => (int) $order->getId()]) : $redirect->setPath('sales/order/index');
    }
}
