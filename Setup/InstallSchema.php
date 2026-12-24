<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

/**
 * The module's tables (Magento 2.0 to 2.2 have no declarative schema). Same tables, columns,
 * indexes and keys as etc/db_schema.xml of the Magento 2.3 and 2.4 packages, so a shop updated
 * to Magento 2.3 or later keeps them when it installs the package for its new version.
 */
class InstallSchema implements InstallSchemaInterface
{
    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $setup
     * @param \Magento\Framework\Setup\ModuleContextInterface $context
     */
    public function install(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        $db = $setup->getConnection();

        // One CMI payment per order: the OrderId sent to CMI and everything recorded about it.
        $transactions = $setup->getTable('cmi_transaction');
        if (!$db->isTableExists($transactions)) {
            $unsigned = ['unsigned' => true, 'nullable' => false];
            $amount = ['nullable' => false, 'default' => '0.0000'];
            $rate = ['nullable' => false, 'default' => '0.0000000000'];
            $table = $db->newTable($transactions)
                ->addColumn('entity_id', Table::TYPE_INTEGER, null, ['identity' => true, 'unsigned' => true, 'nullable' => false, 'primary' => true], 'ID')
                ->addColumn('store_id', Table::TYPE_SMALLINT, null, $unsigned + ['default' => 0], 'Store view')
                ->addColumn('order_id', Table::TYPE_INTEGER, null, $unsigned, 'Order entity ID')
                ->addColumn('increment_id', Table::TYPE_TEXT, 50, ['nullable' => false, 'default' => ''], 'Order number')
                ->addColumn('oid', Table::TYPE_TEXT, 64, ['nullable' => false], 'OrderId sent to CMI')
                ->addColumn('payment_state', Table::TYPE_TEXT, 32, ['nullable' => false, 'default' => ''], 'CMI payment state')
                ->addColumn('client_id', Table::TYPE_TEXT, 32, ['nullable' => false, 'default' => ''], 'CMI client ID used')
                ->addColumn('environment', Table::TYPE_TEXT, 16, ['nullable' => false, 'default' => ''], 'CMI platform used: test or production')
                ->addColumn('currency_iso', Table::TYPE_TEXT, 3, ['nullable' => false, 'default' => 'MAD'], 'Charged currency')
                ->addColumn('currency_num', Table::TYPE_TEXT, 3, ['nullable' => false, 'default' => '504'], 'Charged currency, ISO 4217 numeric')
                ->addColumn('amount_charged', Table::TYPE_DECIMAL, [20, 4], $amount, 'Amount charged by CMI')
                ->addColumn('order_currency', Table::TYPE_TEXT, 3, ['nullable' => false, 'default' => ''], 'Order currency')
                ->addColumn('amount_order', Table::TYPE_DECIMAL, [20, 4], $amount, 'Order total, order currency')
                ->addColumn('base_currency', Table::TYPE_TEXT, 3, ['nullable' => false, 'default' => ''], 'Base currency')
                ->addColumn('amount_base', Table::TYPE_DECIMAL, [20, 4], $amount, 'Order total, base currency')
                ->addColumn('rate', Table::TYPE_DECIMAL, [24, 10], $rate, 'Charged currency per order currency unit')
                ->addColumn('rate_base', Table::TYPE_DECIMAL, [24, 10], $rate, 'Charged currency per base currency unit')
                ->addColumn('refunded', Table::TYPE_DECIMAL, [20, 4], $amount, 'Refunded on CMI, charged currency')
                ->addColumn('refunded_base', Table::TYPE_DECIMAL, [20, 4], $amount, 'Refunded on CMI, base currency')
                ->addColumn('own_ids', Table::TYPE_TEXT, '64k', ['nullable' => true], 'TransId and HostRefNum values of this payment (JSON)')
                ->addColumn('last_response', Table::TYPE_TEXT, '64k', ['nullable' => true], 'Last CMI answer, selected fields (JSON)')
                ->addColumn('trans_stat', Table::TYPE_TEXT, 8, ['nullable' => false, 'default' => ''], 'Last TRANS_STAT reported by CMI')
                ->addColumn('legacy', Table::TYPE_SMALLINT, null, $unsigned + ['default' => 0], 'Order paid with version 1.x')
                ->addColumn('sent_at', Table::TYPE_INTEGER, null, $unsigned + ['default' => 0], 'First sent to CMI (Unix time)')
                ->addColumn('preauth_at', Table::TYPE_INTEGER, null, $unsigned + ['default' => 0], 'Pre-authorized (Unix time)')
                ->addColumn('pending_checks', Table::TYPE_SMALLINT, null, $unsigned + ['default' => 0], 'Automatic checks done')
                ->addColumn('next_check_at', Table::TYPE_INTEGER, null, $unsigned + ['default' => 0], 'Next automatic check (Unix time)')
                ->addColumn('lock_until', Table::TYPE_INTEGER, null, $unsigned + ['default' => 0], 'Held by an operation until (Unix time)')
                ->addColumn('created_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT], 'Created at')
                ->addColumn('updated_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT_UPDATE], 'Updated at')
                ->addIndex(
                    $setup->getIdxName('cmi_transaction', ['order_id'], AdapterInterface::INDEX_TYPE_UNIQUE),
                    ['order_id'],
                    ['type' => AdapterInterface::INDEX_TYPE_UNIQUE]
                )
                ->addIndex($setup->getIdxName('cmi_transaction', ['oid']), ['oid'])
                ->addIndex($setup->getIdxName('cmi_transaction', ['next_check_at']), ['next_check_at'])
                ->setComment('CMI payments');
            $db->createTable($table);
        }

        // History of each CMI payment: callbacks, actions, checks.
        $logs = $setup->getTable('cmi_transaction_log');
        if (!$db->isTableExists($logs)) {
            $table = $db->newTable($logs)
                ->addColumn('log_id', Table::TYPE_INTEGER, null, ['identity' => true, 'unsigned' => true, 'nullable' => false, 'primary' => true], 'ID')
                ->addColumn('transaction_id', Table::TYPE_INTEGER, null, ['unsigned' => true, 'nullable' => false], 'CMI payment')
                ->addColumn('level', Table::TYPE_TEXT, 16, ['nullable' => false, 'default' => 'info'], 'info, warning or error')
                ->addColumn('message', Table::TYPE_TEXT, '64k', ['nullable' => false], 'Message')
                ->addColumn('created_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT], 'Created at')
                ->addIndex($setup->getIdxName('cmi_transaction_log', ['transaction_id']), ['transaction_id'])
                ->addForeignKey(
                    $setup->getFkName('cmi_transaction_log', 'transaction_id', 'cmi_transaction', 'entity_id'),
                    'transaction_id',
                    $transactions,
                    'entity_id',
                    Table::ACTION_CASCADE
                )
                ->setComment('CMI payment history');
            $db->createTable($table);
        }

        // CMI columns of the orders grid.
        $grid = $setup->getTable('sales_order_grid');
        $columns = [
            'cmi_oid' => ['type' => Table::TYPE_TEXT, 'length' => 64, 'nullable' => true, 'comment' => 'CMI OrderId'],
            'cmi_state' => ['type' => Table::TYPE_TEXT, 'length' => 32, 'nullable' => true, 'comment' => 'CMI payment state'],
        ];
        foreach ($columns as $name => $definition) {
            if (!$db->tableColumnExists($grid, $name)) {
                $db->addColumn($grid, $name, $definition);
            }
        }
        $index = $setup->getIdxName('sales_order_grid', ['cmi_oid']);
        if (!isset($db->getIndexList($grid)[strtoupper($index)])) {
            $db->addIndex($grid, $index, ['cmi_oid']);
        }

        $setup->endSetup();
    }
}
