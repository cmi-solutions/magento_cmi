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
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UpgradeSchemaInterface;

/**
 * Schema changes after 2.0.0 (Magento also runs this right after InstallSchema on a new
 * installation). Same columns, table, indexes and keys as etc/db_schema.xml of the Magento 2.3 and
 * 2.4 packages.
 */
class UpgradeSchema implements UpgradeSchemaInterface
{
    /**
     * @param \Magento\Framework\Setup\SchemaSetupInterface $setup
     * @param \Magento\Framework\Setup\ModuleContextInterface $context
     */
    public function upgrade(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        if (version_compare((string) $context->getVersion(), '2.0.1', '<')) {
            $this->addPaymentForms($setup);
        }
        $setup->endSetup();
    }

    /**
     * 2.0.1: the lock's holder, the customer links' secret, and the payment forms sent to CMI.
     *
     * @param \Magento\Framework\Setup\SchemaSetupInterface $setup
     * @return void
     */
    private function addPaymentForms(SchemaSetupInterface $setup)
    {
        $db = $setup->getConnection();
        $transactions = $setup->getTable('cmi_transaction');
        $columns = [
            'lock_token' => ['type' => Table::TYPE_TEXT, 'length' => 64, 'nullable' => false, 'default' => '', 'comment' => 'Random token of the operation holding the payment'],
            'link_secret' => ['type' => Table::TYPE_TEXT, 'length' => 64, 'nullable' => false, 'default' => '', 'comment' => 'Random key of the customer\'s links (result, cancel, pay again)'],
            'attempt_no' => ['type' => Table::TYPE_SMALLINT, 'unsigned' => true, 'nullable' => false, 'default' => 0, 'comment' => 'Payment forms issued for this order'],
        ];
        foreach ($columns as $name => $definition) {
            if (!$db->tableColumnExists($transactions, $name)) {
                $db->addColumn($transactions, $name, $definition);
            }
        }

        // Each payment form sent to CMI: what CMI's signed result must carry to be accepted for it.
        $attempts = $setup->getTable('cmi_payment_attempt');
        if (!$db->isTableExists($attempts)) {
            $table = $db->newTable($attempts)
                ->addColumn('attempt_id', Table::TYPE_INTEGER, null, ['identity' => true, 'unsigned' => true, 'nullable' => false, 'primary' => true], 'ID')
                ->addColumn('transaction_id', Table::TYPE_INTEGER, null, ['unsigned' => true, 'nullable' => false], 'CMI payment')
                ->addColumn('attempt_no', Table::TYPE_SMALLINT, null, ['unsigned' => true, 'nullable' => false, 'default' => 0], 'Number of the attempt for this payment')
                ->addColumn('nonce', Table::TYPE_TEXT, 64, ['nullable' => false], 'Random value of this form, in its shopurl')
                ->addColumn('request_hash', Table::TYPE_TEXT, 128, ['nullable' => false, 'default' => ''], 'Signature of the form (never accepted as a result)')
                ->addColumn('expected', Table::TYPE_TEXT, '64k', ['nullable' => true], 'Values CMI\'s result must carry (JSON)')
                ->addColumn('trans_id', Table::TYPE_TEXT, 64, ['nullable' => false, 'default' => ''], 'CMI TransId of the approval accepted for this form')
                ->addColumn('created_at', Table::TYPE_TIMESTAMP, null, ['nullable' => false, 'default' => Table::TIMESTAMP_INIT], 'Issued at')
                ->addIndex(
                    $setup->getIdxName('cmi_payment_attempt', ['nonce'], AdapterInterface::INDEX_TYPE_UNIQUE),
                    ['nonce'],
                    ['type' => AdapterInterface::INDEX_TYPE_UNIQUE]
                )
                ->addIndex($setup->getIdxName('cmi_payment_attempt', ['transaction_id']), ['transaction_id'])
                ->addIndex($setup->getIdxName('cmi_payment_attempt', ['trans_id']), ['trans_id'])
                ->addForeignKey(
                    $setup->getFkName('cmi_payment_attempt', 'transaction_id', 'cmi_transaction', 'entity_id'),
                    'transaction_id',
                    $transactions,
                    'entity_id',
                    Table::ACTION_CASCADE
                )
                ->setComment('CMI payment forms issued');
            $db->createTable($table);
        }
    }
}
