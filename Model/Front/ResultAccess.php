<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use CMI\Payment\Model\Service\ResultLinks;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;

/**
 * The orders whose payment result this browser may see.
 *
 * A valid result link is opened once: the order is then remembered in the customer's session for
 * the link's lifetime and the browser is sent to the same page without the token. The token thus
 * never stays in the address bar, in the browsing history, or in what the page's scripts
 * (analytics...) and the sites it links to can read.
 */
class ResultAccess
{
    const SESSION_KEY = 'cmi_result_orders';
    const MAX_ORDERS = 10;

    /** @var CheckoutSession */
    private $session;
    /** @var OrderFromLink */
    private $orders;
    /** @var ResultFactory */
    private $resultFactory;
    /** @var RawPage */
    private $rawPage;
    /** @var ManagerInterface */
    private $messages;

    public function __construct(CheckoutSession $session, OrderFromLink $orders, ResultFactory $resultFactory, RawPage $rawPage, ManagerInterface $messages)
    {
        $this->session = $session;
        $this->orders = $orders;
        $this->resultFactory = $resultFactory;
        $this->rawPage = $rawPage;
        $this->messages = $messages;
    }

    /**
     * @param Order $order
     * @return void
     */
    public function grant(Order $order)
    {
        $allowed = $this->allowed();
        unset($allowed[(string) $order->getIncrementId()]);
        $allowed[(string) $order->getIncrementId()] = [(int) $order->getId(), time() + ResultLinks::LIFETIME[ResultLinks::RESULT]];
        $this->session->setData(self::SESSION_KEY, array_slice($allowed, -self::MAX_ORDERS, null, true));
    }

    /**
     * The order of this number, if this browser opened a valid result link for it.
     *
     * @param string $incrementId
     * @return Order|null
     */
    public function order($incrementId)
    {
        $allowed = $this->allowed();
        if (!isset($allowed[$incrementId])) {
            return null;
        }
        $order = $this->orders->byId((int) $allowed[$incrementId][0]);

        return $order && (string) $order->getIncrementId() === $incrementId ? $order : null;
    }

    /**
     * The result page of an order this browser may see, without any token.
     *
     * @param Order $order
     * @param string $outcome
     * @return ResultInterface
     */
    public function redirect(Order $order, $outcome = '')
    {
        $query = ['order' => (string) $order->getIncrementId()];
        if (in_array($outcome, ['approved', 'declined'], true)) {
            $query['outcome'] = $outcome;
        }

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)
            ->setPath('cmi/payment/result', ['_secure' => true, '_nosid' => true, '_query' => $query]);
    }

    /**
     * Answer to a wrong, expired or used link: 429 when this client tried too many.
     *
     * @return ResultInterface
     */
    public function refused()
    {
        if ($this->orders->isThrottled()) {
            return $this->rawPage->text((string) __('Too many requests. Please try again later.'), 429)
                ->setHeader('Retry-After', (string) OrderFromLink::WINDOW_SECONDS, true);
        }
        $this->messages->addErrorMessage(__('This link is no longer valid. The status of your order is in the e-mail we sent you, or in your account.'));

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('');
    }

    /** @return array<string, array{0: int, 1: int}> order number => [order id, valid until] */
    private function allowed()
    {
        $now = time();
        $allowed = [];
        foreach ((array) $this->session->getData(self::SESSION_KEY) as $incrementId => $grant) {
            if (is_array($grant) && count($grant) === 2 && (int) $grant[1] > $now) {
                $allowed[(string) $incrementId] = [(int) $grant[0], (int) $grant[1]];
            }
        }

        return $allowed;
    }
}
