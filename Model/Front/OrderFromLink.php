<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;

/** The CMI order named by a customer link (order number + key), or null. */
class OrderFromLink
{
    /** @var CollectionFactory */
    private $collectionFactory;
    /** @var ResultLinks */
    private $links;

    public function __construct(CollectionFactory $collectionFactory, ResultLinks $links)
    {
        $this->collectionFactory = $collectionFactory;
        $this->links = $links;
    }

    /**
     * @param \Magento\Framework\App\RequestInterface $request
     * @return \Magento\Sales\Model\Order|null
     */
    public function get(RequestInterface $request)
    {
        $incrementId = trim((string) $request->getParam('order'));
        $key = trim((string) $request->getParam('key'));
        if ($incrementId === '' || $key === '' || !preg_match('/^[A-Za-z0-9_-]{1,50}$/', $incrementId)) {
            return null;
        }
        /** @var Order $order */
        $order = $this->collectionFactory->create()
            ->addFieldToFilter('increment_id', $incrementId)
            ->setPageSize(1)
            ->getFirstItem();
        if (!$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE
            || !$this->links->isValidKey($order, $key)) {
            return null;
        }

        return $order;
    }
}
