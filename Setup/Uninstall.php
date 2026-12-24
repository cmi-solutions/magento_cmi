<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * bin/magento module:uninstall CMI_Payment --remove-data (Composer installations only): deletes
 * the payment history and every CMI setting. The order statuses stay, as orders use them, and
 * orders themselves always stay. Without --remove-data nothing is deleted.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $setup
     * @param \Magento\Framework\Setup\ModuleContextInterface $context
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        $db = $setup->getConnection();
        foreach (['cmi_payment_attempt', 'cmi_transaction_log', 'cmi_transaction'] as $table) {
            if ($db->isTableExists($setup->getTable($table))) {
                $db->dropTable($setup->getTable($table));
            }
        }
        $grid = $setup->getTable('sales_order_grid');
        foreach (['cmi_oid', 'cmi_state'] as $column) {
            if ($db->tableColumnExists($grid, $column)) {
                $db->dropColumn($grid, $column);
            }
        }
        $db->delete($setup->getTable('core_config_data'), ['path LIKE ?' => Settings::PATH . '%']);
        $setup->endSetup();
    }
}
