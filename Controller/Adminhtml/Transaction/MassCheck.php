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
use CMI\Payment\Model\TransactionRepository;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Sales\Controller\Adminhtml\Order\AbstractMassAction;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Ui\Component\MassAction\Filter;

/** Check CMI for the orders selected in the orders grid. */
class MassCheck extends AbstractMassAction
{
    const ADMIN_RESOURCE = 'CMI_Payment::actions';

    /** At most this many orders per click: each one asks CMI. */
    const LIMIT = 50;

    /** @var TransactionRepository */
    private $repository;
    /** @var LegacyTransactions */
    private $legacy;
    /** @var TransactionManager */
    private $manager;
    /** @var Settings */
    private $settings;

    public function __construct(
        Context $context,
        Filter $filter,
        CollectionFactory $collectionFactory,
        TransactionRepository $repository,
        LegacyTransactions $legacy,
        TransactionManager $manager,
        Settings $settings
    ) {
        parent::__construct($context, $filter);
        $this->collectionFactory = $collectionFactory;
        $this->repository = $repository;
        $this->legacy = $legacy;
        $this->manager = $manager;
        $this->settings = $settings;
    }

    /**
     * Checked here: on Magento 2.0.0 the parent class reads its own ADMIN_RESOURCE (self::), the Sales one.
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE);
    }

    /**
     * @param \Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection $collection
     */
    protected function massAction(AbstractCollection $collection)
    {
        if (!$this->getRequest()->isPost()) {
            $this->messageManager->addErrorMessage(__('Invalid request: CMI actions are run from the buttons of the order or of the orders grid.'));

            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('sales/order/index');
        }
        $checked = 0;
        $skipped = 0;
        $errors = [];
        /** @var Order $order */
        foreach ($collection->getItems() as $order) {
            if (!$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE
                || !$this->settings->isApiEnabled((int) $order->getStoreId()) || $checked >= self::LIMIT) {
                ++$skipped;
                continue;
            }
            $transaction = $this->repository->findByOrderId((int) $order->getId()) !== null ? $this->repository->findByOrderId((int) $order->getId()) : $this->legacy->forOrder($order);
            if (!$transaction) {
                ++$skipped;
                continue;
            }
            $result = $this->manager->check($transaction);
            ++$checked;
            if (!$result->success) {
                $errors[] = $order->getIncrementId() . ': ' . $result->message;
            }
        }
        if ($checked) {
            $this->messageManager->addSuccessMessage(__('Check CMI: %1 order(s) checked.', $checked));
        }
        if ($skipped) {
            $this->messageManager->addNoticeMessage(__('%1 order(s) skipped: not paid with CMI, CMI Complete Kit not set up for their website, or more than %2 orders selected.', $skipped, self::LIMIT));
        }
        foreach (array_slice($errors, 0, 10) as $error) {
            $this->messageManager->addErrorMessage($error);
        }

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('sales/order/index');
    }
}
