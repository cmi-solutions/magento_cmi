<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup\Patch\Data;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Sales\Model\Order;

/**
 * The module's order statuses: "Awaiting CMI payment" and "CMI payment declined" (Pending
 * Payment state), "CMI payment authorized (to confirm)" (Processing state). Kept on uninstall:
 * orders use them.
 */
class InstallOrderStatuses implements DataPatchInterface
{
    private const STATUSES = [
        Settings::STATUS_AWAITING => ['Awaiting CMI payment', [Order::STATE_PENDING_PAYMENT]],
        Settings::STATUS_DECLINED => ['CMI payment declined', [Order::STATE_PENDING_PAYMENT]],
        Settings::STATUS_PREAUTHORIZED => ['CMI payment authorized (to confirm)', [Order::STATE_PROCESSING]],
        Settings::STATUS_PARTIALLY_REFUNDED => ['Partially refunded', [Order::STATE_PROCESSING, Order::STATE_COMPLETE]],
    ];

    /** @var ModuleDataSetupInterface */
    private $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $db = $this->setup->getConnection();
        $statusTable = $this->setup->getTable('sales_order_status');
        $stateTable = $this->setup->getTable('sales_order_status_state');
        foreach (self::STATUSES as $status => [$label, $states]) {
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

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
