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
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;

/**
 * The CMI order named by a customer link (order number, expiry and token for one action), or null.
 *
 * Wrong tokens are counted per client address: past a limit the links answer "too many
 * requests" for a while, so tokens cannot be guessed by trying.
 */
class OrderFromLink
{
    /** Wrong links allowed per client address and window. */
    const MAX_FAILURES = 20;
    const WINDOW_SECONDS = 600;

    /** @var CollectionFactory */
    private $collectionFactory;
    /** @var ResultLinks */
    private $links;
    /** @var TransactionRepository */
    private $repository;
    /** @var CacheInterface */
    private $cache;
    /** @var RemoteAddress */
    private $remoteAddress;

    public function __construct(
        CollectionFactory $collectionFactory,
        ResultLinks $links,
        TransactionRepository $repository,
        CacheInterface $cache,
        RemoteAddress $remoteAddress
    ) {
        $this->collectionFactory = $collectionFactory;
        $this->links = $links;
        $this->repository = $repository;
        $this->cache = $cache;
        $this->remoteAddress = $remoteAddress;
    }

    /**
     * @param \Magento\Framework\App\RequestInterface $request
     * @param string $action ResultLinks::RESULT, CANCEL or RETRY
     * @return \Magento\Sales\Model\Order|null
     */
    public function get(RequestInterface $request, $action)
    {
        if ($this->isThrottled()) {
            return null;
        }
        $incrementId = trim((string) $request->getParam('order'));
        $key = trim((string) $request->getParam('key'));
        $expires = trim((string) $request->getParam('exp'));
        $order = null;
        if ($incrementId !== '' && $key !== '' && ctype_digit($expires) && strlen($expires) <= 11
            && preg_match('/^[A-Za-z0-9_-]{1,50}$/', $incrementId) && preg_match('/^[A-Za-z0-9_-]{20,64}$/', $key)) {
            $order = $this->find($incrementId, $key, (int) $expires, $action);
        }
        if ($order === null) {
            $this->recordFailure();
        }

        return $order;
    }

    /**
     * Whether this client sent too many wrong links lately.
     *
     * @return bool
     */
    public function isThrottled()
    {
        return (int) $this->cache->load($this->counterKey()) >= self::MAX_FAILURES;
    }

    /**
     * The order whose id the session holds (opened with a valid result link), or null.
     *
     * @param int $orderId
     * @return Order|null
     */
    public function byId($orderId)
    {
        if ($orderId <= 0) {
            return null;
        }
        /** @var Order $order */
        $order = $this->collectionFactory->create()->addFieldToFilter('entity_id', $orderId)->setPageSize(1)->getFirstItem();

        return $order->getId() && $order->getPayment() && $order->getPayment()->getMethod() === Settings::METHOD_CODE ? $order : null;
    }

    /**
     * @param string $incrementId
     * @param string $key
     * @param int $expires
     * @param string $action
     * @return Order|null
     */
    private function find($incrementId, $key, $expires, $action)
    {
        /** @var Order $order */
        $order = $this->collectionFactory->create()
            ->addFieldToFilter('increment_id', $incrementId)
            ->setPageSize(1)
            ->getFirstItem();
        if (!$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE) {
            return null;
        }
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        if (!$transaction || !$this->links->isValid($transaction, $action, $key, $expires)) {
            return null;
        }

        return $order;
    }

    /**
     * @return void
     */
    private function recordFailure()
    {
        $key = $this->counterKey();
        $this->cache->save((string) ((int) $this->cache->load($key) + 1), $key, [], self::WINDOW_SECONDS);
    }

    /**
     * @return string
     */
    private function counterKey()
    {
        return 'cmi_link_failures_' . hash('sha256', (string) $this->remoteAddress->getRemoteAddress());
    }
}
