<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup;

use CMI\Payment\Setup\Data\GenerateOidPrefix;
use CMI\Payment\Setup\Data\InstallOrderStatuses;
use CMI\Payment\Setup\Data\MigrateLegacySettings;
use Magento\Framework\Setup\InstallDataInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;

/**
 * The module's data (Magento 2.0 to 2.2 have no data patches), in the order of the 2.3 and 2.4
 * packages' patches: order statuses, settings of version 1.x, Order ID prefix. Each step can run
 * again without changing anything, as those patches do when a shop moves to Magento 2.3 or later.
 */
class InstallData implements InstallDataInterface
{
    /** @var InstallOrderStatuses */
    private $orderStatuses;
    /** @var MigrateLegacySettings */
    private $legacySettings;
    /** @var GenerateOidPrefix */
    private $oidPrefix;

    public function __construct(InstallOrderStatuses $orderStatuses, MigrateLegacySettings $legacySettings, GenerateOidPrefix $oidPrefix)
    {
        $this->orderStatuses = $orderStatuses;
        $this->legacySettings = $legacySettings;
        $this->oidPrefix = $oidPrefix;
    }

    /**
     * @param \Magento\Framework\Setup\ModuleDataSetupInterface $setup
     * @param \Magento\Framework\Setup\ModuleContextInterface $context
     */
    public function install(ModuleDataSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        $this->orderStatuses->apply($setup);
        $this->legacySettings->apply($setup);
        $this->oidPrefix->apply($setup);
        $setup->endSetup();
    }
}
