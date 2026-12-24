<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup\Data;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Sales\Model\Order;

/**
 * The module's order statuses: "Awaiting CMI payment" and "CMI payment declined" (Pending
 * Payment state), "CMI payment authorized (to confirm)" (Processing state), "Partially refunded"
 * (Processing and Complete states). Kept on uninstall: orders use them.
 */
class InstallOrderStatuses
{
    const STATUSES = [
        Settings::STATUS_AWAITING => ['Awaiting CMI payment', [Order::STATE_PENDING_PAYMENT]],
        Settings::STATUS_DECLINED => ['CMI payment declined', [Order::STATE_PENDING_PAYMENT]],
        Settings::STATUS_PREAUTHORIZED => ['CMI payment authorized (to confirm)', [Order::STATE_PROCESSING]],
        Settings::STATUS_PARTIALLY_REFUNDED => ['Partially refunded', [Order::STATE_PROCESSING, Order::STATE_COMPLETE]],
    ];

    /**
     * @param \Magento\Framework\Setup\ModuleDataSetupInterface $setup
     * @return void
     */
    public function apply(ModuleDataSetupInterface $setup)
    {
        $db = $setup->getConnection();
        $statusTable = $setup->getTable('sales_order_status');
        $stateTable = $setup->getTable('sales_order_status_state');
        foreach (self::STATUSES as $status => list($label, $states)) {
            $db->insertOnDuplicate($statusTable, ['status' => $status, 'label' => $label], ['label']);
            foreach ($states as $state) {
                $db->insertOnDuplicate($stateTable, [
                    'status' => $status,
                    'state' => $state,
                    'is_default' => 0,
                    'visible_on_front' => 1,
                ], ['visible_on_front']);
            }
        }
    }
}
