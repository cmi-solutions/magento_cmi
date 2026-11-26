<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Csp;

use CMI\Payment\Model\Config\Settings;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Allows the payment form to post to the payment page address entered in the settings, when it
 * is not one of CMI's own (csp_whitelist.xml lists those).
 *
 * Magento's Content Security Policy module arrived in 2.3.5: this class does not declare its
 * Magento\Csp\Api\PolicyCollectorInterface, so it still loads (and setup:di:compile still runs)
 * on 2.3.0 to 2.3.4. Magento_Csp only calls collect(), the one method of that interface.
 */
class GatewayPolicyCollector
{
    /** @var Settings */
    private $settings;
    /** @var StoreManagerInterface */
    private $storeManager;

    public function __construct(Settings $settings, StoreManagerInterface $storeManager)
    {
        $this->settings = $settings;
        $this->storeManager = $storeManager;
    }

    public function collect(array $defaultPolicies = []): array
    {
        try {
            $url = $this->settings->gatewayUrl((int) $this->storeManager->getStore()->getId());
        } catch (\Exception $e) {
            return $defaultPolicies;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '' || !in_array($scheme, ['https', 'http'], true) || Settings::environmentOfUrl($url) !== null) {
            return $defaultPolicies;
        }
        $port = parse_url($url, PHP_URL_PORT);
        $defaultPolicies[] = new FetchPolicy('form-action', false, [$scheme . '://' . $host . ($port ? ':' . $port : '')]);

        return $defaultPolicies;
    }
}
