<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Front\PaymentStarter;
use CMI\Payment\Model\Front\RawPage;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * After Place Order: sends the customer to CMI's payment page with the order just placed.
 */
class Redirect extends Action implements HttpGetActionInterface
{
    /** @var CheckoutSession */
    private $checkoutSession;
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
        CheckoutSession $checkoutSession,
        PaymentStarter $starter,
        ResultFactory $resultFactory,
        RawPage $rawPage,
        ResultLinks $links,
        Log $log
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->starter = $starter;
        $this->resultFactory = $resultFactory;
        $this->rawPage = $rawPage;
        $this->links = $links;
        $this->log = $log;
    }

    public function execute(): ResultInterface
    {
        $order = $this->checkoutSession->getLastRealOrder();
        if (!$order || !$order->getId()) {
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('checkout/cart');
        }
        try {
            $page = $this->starter->page($order, false);
        } catch (\Exception $e) {
            $this->log->error('CMI: payment form of order ' . $order->getIncrementId() . ' failed: ' . $e->getMessage());
            $page = null;
        }
        if ($page === null) {
            // Already paid, cancelled, or not payable with CMI: the result page explains.
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setUrl($this->links->resultUrl($order));
        }

        return $this->rawPage->create($page);
    }
}
