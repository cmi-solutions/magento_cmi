<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Ui;

use CMI\Payment\Model\Config\Settings;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Url;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Store\Model\StoreManagerInterface;

/** What the checkout shows for CMI: description, card logos, the page opened after Place Order. */
class ConfigProvider implements ConfigProviderInterface
{
    /** @var Settings */
    private $settings;
    /** @var StoreManagerInterface */
    private $storeManager;
    /** @var AssetRepository */
    private $assets;
    /** @var Url */
    private $url;

    public function __construct(Settings $settings, StoreManagerInterface $storeManager, AssetRepository $assets, Url $url)
    {
        $this->settings = $settings;
        $this->storeManager = $storeManager;
        $this->assets = $assets;
        $this->url = $url;
    }

    /**
     * @return mixed[]
     */
    public function getConfig()
    {
        $storeId = (int) $this->storeManager->getStore()->getId();

        return [
            'payment' => [
                Settings::METHOD_CODE => [
                    'description' => $this->settings->description($storeId),
                    'cardsUrl' => $this->assets->getUrlWithParams('CMI_Payment::images/cards.png', ['_secure' => true]),
                    'redirectUrl' => $this->url->getUrl('cmi/payment/redirect', ['_secure' => true]),
                    // Shown to customers too, so a shop opened by mistake in test mode is noticed.
                    'testMode' => $this->settings->isTestMode($storeId),
                ],
            ],
        ];
    }
}
