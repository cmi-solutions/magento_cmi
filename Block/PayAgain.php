<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Block;

use CMI\Payment\Model\Front\PaymentStarter;
use CMI\Payment\Model\Service\ResultLinks;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Sales\Model\Order;

/** "Pay again" in the customer's order details, for a CMI payment not completed. */
class PayAgain extends Template
{
    /** @var Registry */
    private $registry;
    /** @var TransactionRepository */
    private $repository;
    /** @var PaymentStarter */
    private $starter;
    /** @var ResultLinks */
    private $links;

    /** @var FormKey */
    private $formKeys;

    public function __construct(Context $context, Registry $registry, TransactionRepository $repository, PaymentStarter $starter, ResultLinks $links, FormKey $formKeys, array $data = [])
    {
        parent::__construct($context, $data);
        $this->formKeys = $formKeys;
        $this->registry = $registry;
        $this->repository = $repository;
        $this->starter = $starter;
        $this->links = $links;
    }

    /**
     * @return string
     */
    public function getRetryUrl()
    {
        $order = $this->registry->registry('current_order');
        if (!$order instanceof Order || !$order->getId()) {
            return '';
        }
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        if (!$transaction || !$this->starter->canPay($order, $transaction)) {
            return '';
        }

        return $this->links->retryUrl($order);
    }

    /**
     * The session's form key, posted with Pay again.
     *
     * @return string
     */
    public function getPayAgainFormKey()
    {
        return (string) $this->formKeys->getFormKey();
    }

    /**
     * Hidden fields of the Pay again form (the order, its token and expiry).
     *
     * @return array<string, string>
     */
    public function getRetryFields()
    {
        $order = $this->registry->registry('current_order');

        return $order instanceof Order && $order->getId() ? $this->links->formFields($order, ResultLinks::RETRY) : [];
    }
}
