<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Front\OrderFromLink;
use CMI\Payment\Model\Front\PaymentStarter;
use CMI\Payment\Model\Front\RawPage;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * "Pay again": a new attempt to pay an order whose payment was declined or not completed.
 */
class Retry extends Action
{
    /** @var OrderFromLink */
    private $orderFromLink;
    /** @var PaymentStarter */
    private $starter;
    /** @var RawPage */
    private $rawPage;
    /** @var ResultLinks */
    private $links;
    /** @var Log */
    private $log;

    public function __construct(
        Context $context,
        OrderFromLink $orderFromLink,
        PaymentStarter $starter,
        RawPage $rawPage,
        ResultLinks $links,
        Log $log
    ) {
        parent::__construct($context);
        $this->orderFromLink = $orderFromLink;
        $this->starter = $starter;
        $this->rawPage = $rawPage;
        $this->links = $links;
        $this->log = $log;
    }

    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $order = $this->orderFromLink->get($this->getRequest());
        if (!$order) {
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('');
        }
        try {
            $page = $this->starter->page($order, true);
        } catch (\Exception $e) {
            $this->log->error('CMI: new payment attempt of order ' . $order->getIncrementId() . ' failed: ' . $e->getMessage());
            $page = null;
        }
        if ($page === null) {
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setUrl($this->links->resultUrl($order));
        }

        return $this->rawPage->create($page);
    }
}
