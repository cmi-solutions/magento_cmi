<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Front\CustomerResult;
use CMI\Payment\Model\Front\OrderFromLink;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\TransactionRepository;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * The payment result for the customer: Magento's order success page once the payment is
 * captured or authorized, otherwise a page explaining the result, with "Pay again".
 */
class Result extends Action
{
    /** @var OrderFromLink */
    private $orderFromLink;
    /** @var TransactionRepository */
    private $repository;
    /** @var CustomerResult */
    private $customerResult;
    /** @var CheckoutSession */
    private $checkoutSession;
    /** @var PageFactory */
    private $pageFactory;

    public function __construct(
        Context $context,
        OrderFromLink $orderFromLink,
        TransactionRepository $repository,
        CustomerResult $customerResult,
        CheckoutSession $checkoutSession,
        PageFactory $pageFactory
    ) {
        parent::__construct($context);
        $this->orderFromLink = $orderFromLink;
        $this->repository = $repository;
        $this->customerResult = $customerResult;
        $this->checkoutSession = $checkoutSession;
        $this->pageFactory = $pageFactory;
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
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        $state = $transaction ? $transaction->getPaymentState() : '';
        $paid = in_array($state, [PaymentState::CONFIRMED, PaymentState::PRE_CONFIRMATION_REQUIRED], true);
        if ($paid && (string) $this->checkoutSession->getLastRealOrderId() === (string) $order->getIncrementId()) {
            // Magento's own success page, as for any other payment method.
            $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId())
                ->setLastQuoteId($order->getQuoteId())
                ->setLastOrderId($order->getId())
                ->setLastRealOrderId($order->getIncrementId())
                ->setLastOrderStatus($order->getStatus());

            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('checkout/onepage/success');
        }

        $page = $this->pageFactory->create();
        $result = $this->customerResult->describe($transaction, $order, (string) $this->getRequest()->getParam('outcome') === 'approved');
        $page->getConfig()->getTitle()->set($result['label']);
        $block = $page->getLayout()->getBlock('cmi.payment.result');
        if ($block) {
            $block->setData('result', $result);
        }

        return $page;
    }
}
