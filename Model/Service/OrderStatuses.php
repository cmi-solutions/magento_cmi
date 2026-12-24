<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;

/**
 * The order statuses offered for captured payments ("Paid", "Delivered", "Waiting CMI validation"
 * and the merchant's own), created when chosen in the settings. All belong to Magento's
 * Processing state, so invoices, shipments and credit memos work as usual.
 */
class OrderStatuses
{
    /** @var ResourceConnection */
    private $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * The label of a status, or null when it does not exist.
     *
     * @param string $status
     * @return string|null
     */
    public function label($status)
    {
        $db = $this->resource->getConnection('sales');
        $label = $db->fetchOne(
            $db->select()->from($this->resource->getTableName('sales_order_status', 'sales'), ['label'])->where('status = ?', $status)
        );

        return $label === false ? null : (string) $label;
    }

    /**
     * Create the status (or rename it when $rename), assigned to the Processing state (or the
     * states given).
     *
     * @param string $status
     * @param string $label
     * @param bool $rename
     * @param string[] $states
     * @return void
     */
    public function ensure($status, $label, $rename = false, array $states = [Order::STATE_PROCESSING])
    {
        $db = $this->resource->getConnection('sales');
        $table = $this->resource->getTableName('sales_order_status', 'sales');
        if ($this->label($status) === null) {
            $db->insert($table, ['status' => $status, 'label' => $label]);
        } elseif ($rename) {
            $db->update($table, ['label' => $label], ['status = ?' => $status]);
        }
        foreach ($states as $state) {
            $db->insertOnDuplicate($this->resource->getTableName('sales_order_status_state', 'sales'), [
                'status' => $status,
                'state' => $state,
                'is_default' => 0,
                'visible_on_front' => 1,
            ], ['state']);
        }
    }

    /**
     * "Partially refunded": a CMI order of which a part was refunded (Processing or Complete).
     *
     * @return void
     */
    public function ensurePartiallyRefunded()
    {
        if ($this->label(Settings::STATUS_PARTIALLY_REFUNDED) === null) {
            $this->ensure(Settings::STATUS_PARTIALLY_REFUNDED, 'Partially refunded', false, [Order::STATE_PROCESSING, Order::STATE_COMPLETE]);
        }
    }

    /**
     * The fixed statuses for captured payments, with their default labels.
     *
     * @return mixed[]
     */
    public static function fixed()
    {
        return Settings::CAPTURED_STATUS_LABELS;
    }
}
