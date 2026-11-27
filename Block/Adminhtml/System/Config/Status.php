<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Block\Adminhtml\System\Config;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\Amounts;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Url;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Top of the CMI settings: what still prevents payments, the test-mode warning, and the
 * addresses CMI calls.
 */
class Status extends Field
{
    /** @var Settings */
    private $settings;
    /** @var StoreManagerInterface */
    private $stores;
    /** @var CurrencyFactory */
    private $currencyFactory;
    /** @var Url */
    private $frontendUrl;
    /** @var ResourceConnection */
    private $resource;

    public function __construct(
        Context $context,
        Settings $settings,
        CurrencyFactory $currencyFactory,
        Url $frontendUrl,
        ResourceConnection $resource,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->settings = $settings;
        $this->stores = $context->getStoreManager();
        $this->currencyFactory = $currencyFactory;
        $this->frontendUrl = $frontendUrl;
        $this->resource = $resource;
    }

    /**
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     */
    public function render(AbstractElement $element)
    {
        $storeId = $this->scopeStoreId();
        $notices = [];
        foreach ($this->warnings($storeId) as $warning) {
            $notices[] = '<div class="message message-warning">' . $this->escapeHtml($warning) . '</div>';
        }
        if ($this->settings->isTestMode($storeId)) {
            $notices[] = '<div class="message message-notice">' . $this->escapeHtml(__('Test mode: payments go to CMI\'s test platform and no card is charged. Choose CMI platform: Production before taking real orders.')) . '</div>';
        }
        if (!$notices && $this->settings->isActive($storeId)) {
            $notices[] = '<div class="message message-success">' . $this->escapeHtml(__('CMI is offered at checkout.')) . '</div>';
        }
        $this->frontendUrl->setScope(isset($storeId) ? $storeId : $this->defaultStoreId());
        $addresses = '<p>' . $this->escapeHtml(__('CMI calls the shop after each payment at %1. The shop must use HTTPS and be reachable from the internet.', $this->frontendUrl->getUrl('cmi/payment/callback', ['_secure' => true, '_nosid' => true]))) . '</p>';

        return '<tr id="row_' . htmlspecialchars((string) $element->getHtmlId(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><td colspan="4"><div class="cmi-settings-status">'
            . implode('', $notices) . $addresses . '</div></td></tr>';
    }

    /**
     * @return string[]
     * @param int|null $storeId
     */
    private function warnings($storeId)
    {
        $warnings = [];
        if (!$this->settings->isPaymentConfigured($storeId)) {
            $warnings[] = (string) __('CMI is not offered at checkout yet: enter the Client ID and the store key.');
        } elseif (!$this->settings->isActive($storeId)) {
            $warnings[] = (string) __('CMI is set up but not enabled: set Enabled to Yes to offer it at checkout.');
        }
        if ($this->settings->kit($storeId) === Settings::KIT_COMPLETE && !$this->settings->hasApiCredentials($storeId)) {
            $warnings[] = (string) __('Complete Kit: enter the API username and password provided by CMI. Until then the module works like the Standard Kit.');
        }
        $baseCurrency = strtoupper((string) $this->_scopeConfig->getValue('currency/options/base', ScopeInterface::SCOPE_STORE, $storeId));
        if ($baseCurrency !== Amounts::MAD) {
            $rate = (float) $this->currencyFactory->create()->load($baseCurrency)->getRate(Amounts::MAD);
            if ($rate <= 0 || abs($rate - 1.0) < 0.0000001) {
                $warnings[] = (string) __('CMI charges in MAD, and your base currency is %1: add MAD to the allowed currencies and set its rate in Stores > Currency Rates. Until then CMI is only offered for carts in MAD.', $baseCurrency);
            }
        }
        $secure = (string) $this->_scopeConfig->getValue('web/secure/base_url', ScopeInterface::SCOPE_STORE, $storeId);
        if (stripos($secure, 'https://') !== 0 || !$this->_scopeConfig->isSetFlag('web/secure/use_in_frontend', ScopeInterface::SCOPE_STORE, $storeId)) {
            $warnings[] = (string) __('The storefront does not use HTTPS: CMI requires it to send the payment result to the shop.');
        }
        if ($this->settings->isApiEnabled($storeId) && !$this->cronRuns()) {
            $warnings[] = (string) __('Magento\'s cron does not seem to run: the automatic checks of orders awaiting payment need it.');
        }

        return $warnings;
    }

    /**
     * Whether Magento's cron ran the automatic checks in the last hour (or never had the chance).
     *
     * @return bool
     */
    private function cronRuns()
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('cron_schedule');
        if (!$db->isTableExists($table)) {
            return true;
        }
        $any = (int) $db->fetchOne($db->select()->from($table, ['COUNT(*)']));
        if ($any === 0) {
            return false;
        }
        $recent = (int) $db->fetchOne(
            $db->select()->from($table, ['COUNT(*)'])
                ->where('job_code = ?', 'cmi_payment_pending_checks')
                ->where('status = ?', 'success')
                ->where('finished_at >= ?', gmdate('Y-m-d H:i:s', time() - 3600))
        );

        return $recent > 0;
    }

    /**
     * @return int|null
     */
    private function scopeStoreId()
    {
        $request = $this->getRequest();
        try {
            if ($request->getParam('store')) {
                return (int) $this->stores->getStore($request->getParam('store'))->getId();
            }
            if ($request->getParam('website')) {
                $store = $this->stores->getWebsite($request->getParam('website'))->getDefaultStore();

                return $store ? (int) $store->getId() : null;
            }
        } catch (\Exception $e) {
            return null;
        }

        return null;
    }

    /**
     * @return int
     */
    private function defaultStoreId()
    {
        $store = $this->stores->getDefaultStoreView();

        return $store ? (int) $store->getId() : 1;
    }
}
