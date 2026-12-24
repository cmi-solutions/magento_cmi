<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config;

use Magento\Framework\App\DeploymentConfig;

/**
 * Which addresses may be used as CMI's payment page and API.
 *
 * The API username and password are sent to the API address, and the customer is sent to the
 * payment page address: both must be CMI's. Checked each time they are used, not only when they
 * are saved, since a value can reach the database another way (the 1.x migration, an import,
 * a direct write).
 *
 * Allowed: https on port 443, a host of cmi.co.ma, no user name, password or fragment. Other
 * addresses only when the deployment allows them, in app/etc/env.php (never from the database,
 * which an admin or an import can change):
 *   'cmi_payment' => ['allowed_hosts' => ['gateway.example.com', 'http://localhost:8090']]
 *   a host name allows it over https on port 443; an origin (scheme://host:port) allows exactly
 *   that origin, for a test bench;
 * or 'system' => ['default' => ['payment' => ['cmiecom' => ['allow_custom_hosts' => 1]]]]
 *   (bin/magento config:set --lock-env payment/cmiecom/allow_custom_hosts 1): any https address.
 */
class UrlPolicy
{
    const DEPLOYMENT_ALLOWED_HOSTS = 'cmi_payment/allowed_hosts';
    const DEPLOYMENT_ALLOW_CUSTOM = 'system/default/payment/cmiecom/allow_custom_hosts';

    /** @var DeploymentConfig */
    private $deploymentConfig;

    public function __construct(DeploymentConfig $deploymentConfig)
    {
        $this->deploymentConfig = $deploymentConfig;
    }

    /**
     * @param string $url
     * @return bool
     */
    public function isAllowed($url)
    {
        return $this->problem($url) === '';
    }

    /**
     * Why an address may not be used as CMI's ('' when it may).
     *
     * @param string $url
     * @return string
     */
    public function problem($url)
    {
        $url = trim($url);
        $parts = $url !== '' ? parse_url($url) : false;
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url)) {
            return 'invalid';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return 'credentials_or_fragment';
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (in_array($scheme . '://' . $host . ':' . $port, $this->allowedOrigins(), true)) {
            return '';
        }
        if ($scheme !== 'https') {
            return 'not_https';
        }
        if (self::isCmiHost($host) && $port === 443) {
            return '';
        }
        if ($port === 443 && in_array($host, $this->allowedHosts(), true)) {
            return '';
        }
        if ($this->allowsCustomHosts()) {
            return '';
        }

        return 'not_cmi';
    }

    /**
     * Whether the deployment lets any https address be used.
     *
     * @return bool
     */
    public function allowsCustomHosts()
    {
        return in_array(strtolower(trim((string) $this->deploymentConfig->get(self::DEPLOYMENT_ALLOW_CUSTOM))), ['1', 'true', 'yes'], true);
    }

    /**
     * @param string $host
     * @return bool
     */
    public static function isCmiHost($host)
    {
        return (bool) preg_match('/(^|\.)cmi\.co\.ma$/', strtolower($host));
    }

    /** @return string[] host names allowed over https on port 443 */
    private function allowedHosts()
    {
        $hosts = [];
        foreach ($this->entries() as $entry) {
            if (strpos($entry, '://') === false && preg_match('/^[a-z0-9.-]+$/', $entry)) {
                $hosts[] = $entry;
            }
        }

        return $hosts;
    }

    /** @return string[] origins (scheme://host:port) allowed as they are */
    private function allowedOrigins()
    {
        $origins = [];
        foreach ($this->entries() as $entry) {
            $parts = strpos($entry, '://') !== false ? parse_url($entry) : false;
            if (is_array($parts) && isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
                $scheme = strtolower($parts['scheme']);
                $origins[] = $scheme . '://' . strtolower($parts['host']) . ':' . (isset($parts['port']) ? $parts['port'] : ($scheme === 'https' ? 443 : 80));
            }
        }

        return $origins;
    }

    /** @return string[] */
    private function entries()
    {
        $value = $this->deploymentConfig->get(self::DEPLOYMENT_ALLOWED_HOSTS);
        $entries = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static function ($entry) {
            return strtolower(trim((string) $entry));
        }, $entries)));
    }
}
