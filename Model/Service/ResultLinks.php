<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use Magento\Framework\Url;
use Magento\Sales\Model\Order;

/**
 * Links of the customer's pages for one order (payment result, Cancel on CMI's page, Pay again).
 * They carry a key derived from the order's secret protect code, so nobody can open another
 * customer's order with them.
 */
class ResultLinks
{
    /** @var Url */
    private $url;

    public function __construct(Url $url)
    {
        $this->url = $url;
    }

    public function key(Order $order): string
    {
        return substr(hash_hmac('sha256', 'cmi|' . (string) $order->getIncrementId(), (string) $order->getProtectCode()), 0, 40);
    }

    public function isValidKey(Order $order, string $key): bool
    {
        return (string) $order->getProtectCode() !== '' && $key !== '' && hash_equals($this->key($order), $key);
    }

    public function resultUrl(Order $order, string $outcome = ''): string
    {
        return $this->link('cmi/payment/result', $order, $outcome !== '' ? ['outcome' => $outcome] : []);
    }

    public function cancelUrl(Order $order): string
    {
        return $this->link('cmi/payment/cancel', $order);
    }

    public function retryUrl(Order $order): string
    {
        return $this->link('cmi/payment/retry', $order);
    }

    private function link(string $route, Order $order, array $extra = []): string
    {
        $this->url->setScope((int) $order->getStoreId());

        return $this->url->getUrl($route, [
            '_secure' => true,
            '_nosid' => true,
            '_query' => ['order' => (string) $order->getIncrementId(), 'key' => $this->key($order)] + $extra,
        ]);
    }
}
