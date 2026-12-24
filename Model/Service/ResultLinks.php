<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\Url;
use Magento\Sales\Model\Order;

/**
 * Links of the customer's pages for one order: the payment result, Cancel on CMI's page and
 * Pay again.
 *
 * Each link carries a token made for one action on one order, with an expiry: an HMAC-SHA256,
 * keyed with a random secret of the order's payment (never the order's protect code, short on
 * older Magento versions). Cancel and Pay again tokens are also bound to the payment attempt, so
 * they stop working once a new attempt starts. The token of one action never works for another.
 */
class ResultLinks
{
    const RESULT = 'result';
    const CANCEL = 'cancel';
    const RETRY = 'retry';

    /** How long each link works (seconds). Cancel is CMI's shopurl: it must outlive the payment page. */
    const LIFETIME = [self::RESULT => 7200, self::CANCEL => 86400, self::RETRY => 7200];

    /** @var Url */
    private $url;
    /** @var TransactionRepository */
    private $repository;

    public function __construct(Url $url, TransactionRepository $repository)
    {
        $this->url = $url;
        $this->repository = $repository;
    }

    /**
     * The token of an action on an order's payment, valid until $expires.
     *
     * @param Transaction $transaction
     * @param string $action
     * @param int $expires
     * @return string
     */
    public function token(Transaction $transaction, $action, $expires)
    {
        $secret = $this->repository->linkSecret($transaction);
        $message = implode('|', [
            'cmi-link-v2',
            $action,
            $transaction->text('increment_id'),
            $action === self::RESULT ? '' : (string) $transaction->integer('attempt_no'),
            (string) $expires,
        ]);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $secret, true)), '+/', '-_'), '=');
    }

    /**
     * @param Transaction $transaction
     * @param string $action
     * @param string $token
     * @param int $expires
     * @return bool
     */
    public function isValid(Transaction $transaction, $action, $token, $expires)
    {
        $now = time();
        $lifetimes = self::LIFETIME;
        if (!isset($lifetimes[$action]) || $token === '' || $expires < $now || $expires > $now + $lifetimes[$action] + 300) {
            return false;
        }

        return hash_equals($this->token($transaction, $action, $expires), $token);
    }

    /**
     * Link to the payment result (opened once by the customer's browser, then kept in the session).
     *
     * @param Order $order
     * @param string $outcome
     * @return string
     */
    public function resultUrl(Order $order, $outcome = '')
    {
        return $this->link('cmi/payment/result', $order, self::RESULT, $outcome !== '' ? ['outcome' => $outcome] : []);
    }

    /**
     * The result page of an order already opened in this browser (no token: see ResultAccess).
     *
     * @param Order $order
     * @return string
     */
    public function resultPageUrl(Order $order)
    {
        $this->url->setScope((int) $order->getStoreId());

        return $this->url->getUrl('cmi/payment/result', ['_secure' => true, '_nosid' => true, '_query' => ['order' => (string) $order->getIncrementId()]]);
    }

    /**
     * CMI's shopurl: Cancel on CMI's payment page. $nonce is the random value of the payment
     * form: CMI sends shopurl back, signed, with its result.
     *
     * @param Order $order
     * @param Transaction $transaction
     * @param string $nonce
     * @return string
     */
    public function cancelUrl(Order $order, Transaction $transaction, $nonce)
    {
        return $this->link('cmi/payment/cancel', $order, self::CANCEL, ['n' => $nonce], $transaction);
    }

    /**
     * Address the Pay again form posts to; its fields come from formFields().
     *
     * @param Order $order
     * @return string
     */
    public function retryUrl(Order $order)
    {
        $this->url->setScope((int) $order->getStoreId());

        return $this->url->getUrl('cmi/payment/retry', ['_secure' => true, '_nosid' => true]);
    }

    /**
     * Address the Cancel confirmation posts to; its fields come from formFields().
     *
     * @param Order $order
     * @return string
     */
    public function cancelPostUrl(Order $order)
    {
        $this->url->setScope((int) $order->getStoreId());

        return $this->url->getUrl('cmi/payment/cancel', ['_secure' => true, '_nosid' => true]);
    }

    /**
     * Hidden fields of a form that posts an action (Pay again, Cancel) for an order.
     *
     * @return array<string, string>
     * @param Order $order
     * @param string $action
     * @param Transaction|null $transaction
     */
    public function formFields(Order $order, $action, Transaction $transaction = null)
    {
        $transaction = isset($transaction) ? $transaction : $this->repository->findByOrderId((int) $order->getId());
        if (!$transaction) {
            return [];
        }
        $expires = time() + self::LIFETIME[$action];

        return ['order' => (string) $order->getIncrementId(), 'exp' => (string) $expires, 'key' => $this->token($transaction, $action, $expires)];
    }

    /**
     * @param string $route
     * @param Order $order
     * @param string $action
     * @param mixed[] $extra
     * @param Transaction|null $transaction
     * @return string
     */
    private function link($route, Order $order, $action, array $extra = [], Transaction $transaction = null)
    {
        $this->url->setScope((int) $order->getStoreId());

        return $this->url->getUrl($route, [
            '_secure' => true,
            '_nosid' => true,
            '_query' => $this->formFields($order, $action, $transaction) + $extra,
        ]);
    }
}
