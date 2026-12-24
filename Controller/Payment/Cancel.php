<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Front\CancelPage;
use CMI\Payment\Model\Front\OrderFromLink;
use CMI\Payment\Model\Front\PaymentStarter;
use CMI\Payment\Model\Front\RawPage;
use CMI\Payment\Model\Front\ResultAccess;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\OrderUpdater;
use CMI\Payment\Model\Service\ResultLinks;
use CMI\Payment\Model\Service\TransactionManager;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository as Repo;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Model\Order;

/**
 * The customer clicked Cancel on CMI's payment page (shopurl). Opening the link only asks the
 * customer to confirm; the confirmation is posted with the form key. The order is cancelled only
 * when CMI shows no payment for it: this never undoes a payment, only the merchant can void or
 * refund one.
 */
class Cancel extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    /** @var RequestInterface */
    private $request;
    /** @var OrderFromLink */
    private $orderFromLink;
    /** @var Repo */
    private $repository;
    /** @var OrderUpdater */
    private $orders;
    /** @var TransactionManager */
    private $manager;
    /** @var Settings */
    private $settings;
    /** @var ResultLinks */
    private $links;
    /** @var Log */
    private $log;
    /** @var ResultAccess */
    private $access;
    /** @var PaymentStarter */
    private $starter;
    /** @var CancelPage */
    private $page;
    /** @var RawPage */
    private $rawPage;
    /** @var FormKeyValidator */
    private $formKeyValidator;

    public function __construct(
        Context $context,
        RequestInterface $request,
        OrderFromLink $orderFromLink,
        Repo $repository,
        OrderUpdater $orders,
        TransactionManager $manager,
        Settings $settings,
        ResultLinks $links,
        ResultFactory $resultFactory,
        Log $log,
        ResultAccess $access,
        PaymentStarter $starter,
        CancelPage $page,
        RawPage $rawPage,
        FormKeyValidator $formKeyValidator
    ) {
        parent::__construct($context);
        $this->request = $request;
        $this->orderFromLink = $orderFromLink;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->manager = $manager;
        $this->settings = $settings;
        $this->links = $links;
        $this->resultFactory = $resultFactory;
        $this->log = $log;
        $this->access = $access;
        $this->starter = $starter;
        $this->page = $page;
        $this->rawPage = $rawPage;
        $this->formKeyValidator = $formKeyValidator;
    }

    public function execute(): ResultInterface
    {
        $post = $this->request->isPost();
        if ($post && !$this->formKeyValidator->validate($this->request)) {
            return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('');
        }
        $order = $this->orderFromLink->get($this->request, ResultLinks::CANCEL);
        if (!$order) {
            return $this->access->refused();
        }
        $this->access->grant($order);
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        if (!$post) {
            if (!$transaction || !$this->starter->canPay($order, $transaction)) {
                return $this->access->redirect($order);
            }
            $fields = [
                'order' => (string) $order->getIncrementId(),
                'exp' => trim((string) $this->request->getParam('exp')),
                'key' => trim((string) $this->request->getParam('key')),
            ];

            return $this->rawPage->create($this->page->render($order, $this->links->cancelPostUrl($order), $fields, $this->links->resultPageUrl($order)));
        }
        if ($transaction && $this->repository->acquireLockWaiting($transaction, 5)) {
            try {
                $this->cancel($this->repository->refresh($transaction));
            } catch (\Exception $e) {
                $this->log->error('CMI: customer cancel of order ' . $order->getIncrementId() . ' failed: ' . $e->getMessage());
            } finally {
                $this->repository->releaseLock($transaction);
            }
        }

        return $this->access->redirect($order);
    }

    private function cancel(Transaction $transaction): void
    {
        $order = $this->orders->orderOf($transaction);
        if (!$order) {
            return;
        }
        if ($this->orders->isPaid($order) || !$this->orders->isAwaiting($order) || !PaymentState::isAwaitingPayment($transaction->getPaymentState())) {
            $allowed = false;
            $check = $transaction->getPaymentState();
        } else {
            $check = '';
            if ($this->settings->isApiEnabled($transaction->getStoreId())) {
                $check = (string) $this->manager->sync($transaction)['status'];
                // The check may have updated the payment and the order.
                $transaction = $this->repository->refresh($transaction);
                $order = $this->orders->orderOf($transaction) ?? $order;
            }
            $allowed = PaymentState::customerCancelAllowed($check)
                && PaymentState::isAwaitingPayment($transaction->getPaymentState())
                && $this->orders->isAwaiting($order);
        }
        if (!$allowed) {
            $this->repository->log($transaction, Repo::LOG_WARNING, (string) __('The customer clicked Cancel on CMI\'s payment page, but the order has a payment on CMI or its status could not be checked (%1). The order was not cancelled; if the customer wants to cancel, void or refund the payment.', $check !== '' ? $check : 'unknown'));

            return;
        }
        $transaction->setPaymentState(PaymentState::CLIENT_CANCELLED);
        $transaction->setData('next_check_at', 0);
        $this->repository->save($transaction);
        $message = (string) __('The customer cancelled the payment on CMI\'s payment page: the order was cancelled.');
        if ($order instanceof Order && $this->orders->cancel($order, $message)) {
            $this->repository->log($transaction, Repo::LOG_INFO, $message);
        }
    }
}
