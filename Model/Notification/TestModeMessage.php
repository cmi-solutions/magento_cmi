<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Notification;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * System message at the top of every admin page while CMI is offered on CMI's test platform,
 * so a shop opened with test mode still on is noticed.
 */
class TestModeMessage implements MessageInterface
{
    /** @var Settings */
    private $settings;
    /** @var StoreManagerInterface */
    private $storeManager;
    /** @var UrlInterface */
    private $url;
    /** @var string[]|null */
    private $testStores;

    public function __construct(Settings $settings, StoreManagerInterface $storeManager, UrlInterface $url)
    {
        $this->settings = $settings;
        $this->storeManager = $storeManager;
        $this->url = $url;
    }

    public function getIdentity()
    {
        return 'cmi_payment_test_mode';
    }

    public function isDisplayed()
    {
        return $this->testStores() !== [];
    }

    public function getText()
    {
        return (string) __(
            'CMI is offered on its test platform for %1: no real payment is made. Before taking real orders, choose CMI platform: Production in <a href="%2">the CMI settings</a>.',
            htmlspecialchars(implode(', ', $this->testStores()), ENT_QUOTES, 'UTF-8'),
            $this->url->getUrl('adminhtml/system_config/edit', ['section' => 'payment'])
        );
    }

    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    /** @return string[] names of the store views offering CMI in test mode */
    private function testStores(): array
    {
        if ($this->testStores === null) {
            $this->testStores = [];
            foreach ($this->storeManager->getStores() as $store) {
                $storeId = (int) $store->getId();
                if ($this->settings->isActive($storeId) && $this->settings->isTestMode($storeId)) {
                    $this->testStores[] = (string) $store->getName();
                }
            }
        }

        return $this->testStores;
    }
}
