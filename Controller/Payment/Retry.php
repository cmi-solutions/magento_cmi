<?php

declare(strict_types=1);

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
use CMI\Payment\Model\Front\ResultAccess;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;

/**
 * "Pay again": a new attempt to pay an order whose payment was declined or not completed.
 *
 * Posted from the result page or the customer's account, with the form key and a Pay again token
 * of the current attempt: it starts a new attempt, which makes that token unusable.
 */
class Retry extends Action implements HttpPostActionInterface
{
    /** @var RequestInterface */
    private $request;
    /** @var OrderFromLink */
    private $orderFromLink;
    /** @var PaymentStarter */
    private $starter;
    /** @var RawPage */
    private $rawPage;
    /** @var ResultAccess */
    private $access;
    /** @var FormKeyValidator */
    private $formKeyValidator;
    /** @var Log */
    private $log;

    public function __construct(
        Context $context,
        RequestInterface $request,
        OrderFromLink $orderFromLink,
        PaymentStarter $starter,
        ResultFactory $resultFactory,
        RawPage $rawPage,
        ResultAccess $access,
        FormKeyValidator $formKeyValidator,
        Log $log
    ) {
        parent::__construct($context);
        $this->request = $request;
        $this->orderFromLink = $orderFromLink;
        $this->starter = $starter;
        $this->resultFactory = $resultFactory;
        $this->rawPage = $rawPage;
        $this->access = $access;
        $this->formKeyValidator = $formKeyValidator;
        $this->log = $log;
    }

    public function execute(): ResultInterface
    {
        if (!$this->request->isPost() || !$this->formKeyValidator->validate($this->request)) {
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('');
        }
        $order = $this->orderFromLink->get($this->request, ResultLinks::RETRY);
        if (!$order) {
            return $this->access->refused();
        }
        $this->access->grant($order);
        try {
            $page = $this->starter->page($order, true);
        } catch (\Exception $e) {
            $this->log->error('CMI: new payment attempt of order ' . $order->getIncrementId() . ' failed: ' . $e->getMessage());
            $page = null;
        }
        if ($page === null) {
            return $this->access->redirect($order);
        }

        return $this->rawPage->create($page);
    }
}
