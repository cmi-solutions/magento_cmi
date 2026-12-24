<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config;

use CMI\Payment\Model\Log;
use CMI\Payment\Model\Payment\TransactionGuard;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The module's settings (Stores > Configuration > Sales > Payment Methods > CMI), read for a
 * store view. Credentials are set per website.
 */
class Settings
{
    /** Payment method code, unchanged since version 1.x so settings and older orders carry over. */
    public const METHOD_CODE = 'cmiecom';
    public const PATH = 'payment/' . self::METHOD_CODE . '/';

    public const KIT_STANDARD = 'standard';
    public const KIT_COMPLETE = 'complete';
    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_MANUAL = 'manual';
    public const ENV_TEST = 'test';
    public const ENV_PRODUCTION = 'production';

    /** Order statuses installed by the module. */
    public const STATUS_AWAITING = 'cmi_pending';
    public const STATUS_DECLINED = 'cmi_declined';
    public const STATUS_PREAUTHORIZED = 'cmi_preauthorized';
    /** A CMI order of which a part was refunded (Processing or Complete state); fully refunded orders are closed. */
    public const STATUS_PARTIALLY_REFUNDED = 'cmi_partially_refunded';
    /** Statuses offered for captured payments (all of the "processing" state), created when chosen. */
    public const STATUS_PAID = 'cmi_paid';
    public const STATUS_DELIVERED = 'cmi_delivered';
    public const STATUS_AWAITING_VALIDATION = 'cmi_awaiting_validation';
    /** The merchant's own status for captured payments, named in the settings. */
    public const STATUS_CUSTOM = 'cmi_custom';
    public const CAPTURED_STATUS_LABELS = [
        self::STATUS_PAID => 'Paid',
        self::STATUS_DELIVERED => 'Delivered',
        self::STATUS_AWAITING_VALIDATION => 'Waiting CMI validation',
    ];

    /** CMI's addresses for each platform: the payment page and the XML API. */
    public const PLATFORM_URLS = [
        self::ENV_TEST => ['gateway' => 'https://testpayment.cmi.co.ma/fim/est3Dgate', 'api' => 'https://testpayment.cmi.co.ma/fim/api'],
        self::ENV_PRODUCTION => ['gateway' => 'https://payment.cmi.co.ma/fim/est3Dgate', 'api' => 'https://payment.cmi.co.ma/fim/api'],
    ];

    /** @var ScopeConfigInterface */
    private $scopeConfig;
    /** @var EncryptorInterface */
    private $encryptor;

    /** @var UrlPolicy */
    private $urlPolicy;
    /** @var Log */
    private $log;

    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor, UrlPolicy $urlPolicy, Log $log)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->urlPolicy = $urlPolicy;
        $this->log = $log;
    }

    /** A setting as text: '' when it is not set. */
    public function get(string $field, ?int $storeId = null): string
    {
        $value = $this->scopeConfig->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * A secret setting, in clear. Magento already decrypts the values declared with the
     * Encrypted backend model in config.xml; a value still in Magento's encrypted form
     * ("<key version>:<cipher>:<data>", e.g. set with config:set --lock) is decrypted here.
     */
    private function secret(string $field, ?int $storeId): string
    {
        $value = $this->get($field, $storeId);
        if ($value !== '' && preg_match('/^\d+:\d+:\S+$/', $value)) {
            $decrypted = trim((string) $this->encryptor->decrypt($value));
            if ($decrypted !== '') {
                return $decrypted;
            }
        }

        return $value;
    }

    public function isActive(?int $storeId = null): bool
    {
        return $this->get('active', $storeId) === '1';
    }

    public function clientId(?int $storeId = null): string
    {
        return $this->get('client_id', $storeId);
    }

    public function storeKey(?int $storeId = null): string
    {
        return $this->secret('store_key', $storeId);
    }

    /** The CMI platform chosen: test or production. */
    public function environment(?int $storeId = null): string
    {
        return $this->get('environment', $storeId) === self::ENV_PRODUCTION ? self::ENV_PRODUCTION : self::ENV_TEST;
    }

    public function isTestMode(?int $storeId = null): bool
    {
        return $this->environment($storeId) === self::ENV_TEST;
    }

    /** CMI's payment page: the address entered, or the chosen platform's. */
    public function gatewayUrl(?int $storeId = null): string
    {
        return $this->trustedUrl('gateway_url', 'gateway', $storeId);
    }

    /** CMI's XML API: the address entered, or the chosen platform's. */
    public function apiUrl(?int $storeId = null): string
    {
        return $this->trustedUrl('api_url', 'api', $storeId);
    }

    /**
     * The address entered, or the chosen platform's. An address that is not CMI's (and that the
     * deployment does not allow, see UrlPolicy) is never used, and nothing replaces it: the
     * payment method (payment page) or the CMI API (API address) stays off until the address is
     * corrected, so neither the customers nor the API credentials go anywhere unexpected.
     */
    private function trustedUrl(string $field, string $kind, ?int $storeId): string
    {
        $url = $this->get($field, $storeId);
        if ($url === '') {
            return self::PLATFORM_URLS[$this->environment($storeId)][$kind];
        }
        $problem = $this->urlPolicy->problem($url);
        if ($problem === '') {
            return $url;
        }
        $this->log->error(sprintf('CMI: the %s address set in the configuration is refused (%s): only CMI\'s addresses (cmi.co.ma), or those app/etc/env.php allows, are used. %s until it is corrected or emptied.', $kind === 'api' ? 'API' : 'payment page', $problem, $kind === 'api' ? 'The CMI API is off' : 'The CMI payment method is off'));

        return '';
    }

    /** The CMI platform an address belongs to, or null for another address (proxy, mock...). */
    public static function environmentOfUrl(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach (self::PLATFORM_URLS as $environment => $urls) {
            if ($host !== '' && $host === strtolower((string) parse_url($urls['gateway'], PHP_URL_HOST))) {
                return $environment;
            }
        }

        return null;
    }

    public function kit(?int $storeId = null): string
    {
        return $this->get('kit', $storeId) === self::KIT_COMPLETE ? self::KIT_COMPLETE : self::KIT_STANDARD;
    }

    public function apiUsername(?int $storeId = null): string
    {
        return $this->get('api_username', $storeId);
    }

    public function apiPassword(?int $storeId = null): string
    {
        return $this->secret('api_password', $storeId);
    }

    public function confirmationMode(?int $storeId = null): string
    {
        return $this->get('confirmation_mode', $storeId) === self::MODE_MANUAL ? self::MODE_MANUAL : self::MODE_AUTOMATIC;
    }

    /** Order status given once the payment is captured (a status of the "processing" state). */
    public function capturedStatus(?int $storeId = null): string
    {
        $status = $this->get('order_status', $storeId);

        return $status !== '' && $status !== self::STATUS_PREAUTHORIZED ? $status : 'processing';
    }

    public function isAutoRedirect(?int $storeId = null): bool
    {
        return $this->get('auto_redirect', $storeId) !== '0';
    }

    /** Language of CMI's page: the setting, or the store's language (fr, en or ar). */
    public function paymentLanguage(string $locale, ?int $storeId = null): string
    {
        $setting = $this->get('payment_language', $storeId);
        if (in_array($setting, ['fr', 'en', 'ar'], true)) {
            return $setting;
        }
        $language = strtolower(substr($locale, 0, 2));

        return in_array($language, ['fr', 'en', 'ar'], true) ? $language : 'en';
    }

    public function oidPrefix(?int $storeId = null): string
    {
        return TransactionGuard::sanitizeOidPrefix($this->get('oid_prefix', $storeId));
    }

    public function title(?int $storeId = null): string
    {
        return $this->get('title', $storeId);
    }

    public function description(?int $storeId = null): string
    {
        return $this->get('description', $storeId);
    }

    /** Payment can be offered: the connection to CMI is configured. */
    public function isPaymentConfigured(?int $storeId = null): bool
    {
        return $this->clientId($storeId) !== '' && $this->storeKey($storeId) !== '' && $this->gatewayUrl($storeId) !== '';
    }

    public function hasApiCredentials(?int $storeId = null): bool
    {
        return $this->apiUrl($storeId) !== '' && $this->apiUsername($storeId) !== '' && $this->apiPassword($storeId) !== '';
    }

    /**
     * Whether the CMI API may be used: Complete Kit chosen and its credentials entered.
     * Everything that calls the API (actions, Check CMI, automatic checks) follows this, so a
     * Standard Kit store never calls it.
     */
    public function isApiEnabled(?int $storeId = null): bool
    {
        return $this->kit($storeId) === self::KIT_COMPLETE && $this->hasApiCredentials($storeId);
    }
}
