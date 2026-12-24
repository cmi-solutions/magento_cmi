<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Pricing\PriceCurrencyInterface;

/**
 * Orders grid, "Grand Total (Base)" and "Grand Total (Purchased)": for a CMI order with refunds,
 * the total is struck through and followed by what remains after the refunds (~~170.00~~ 120.00).
 * These two columns are drawn as HTML (view/adminhtml/ui_component/sales_order_grid.xml), so every
 * other value is escaped here.
 */
class RefundedGridTotals
{
    /** Column => [order total, refunded total, currency field]. */
    const COLUMNS = [
        'base_grand_total' => ['base_grand_total', 'base_total_refunded', 'base_currency_code'],
        'grand_total' => ['grand_total', 'total_refunded', 'order_currency_code'],
    ];

    /** @var ResourceConnection */
    private $resource;
    /** @var PriceCurrencyInterface */
    private $prices;

    public function __construct(ResourceConnection $resource, PriceCurrencyInterface $prices)
    {
        $this->resource = $resource;
        $this->prices = $prices;
    }

    /**
     * @param \Magento\Ui\Component\Listing\Columns\Column $subject Magento's Price or PurchasedPrice column
     * @param array $result
     * @return array
     */
    public function afterPrepareDataSource($subject, $result)
    {
        $name = (string) $subject->getData('name');
        $columns = self::COLUMNS;
        if (!isset($columns[$name], $result['data']['items']) || $subject->getContext()->getNamespace() !== 'sales_order_grid') {
            return $result;
        }
        list($totalField, $refundedField, $currencyField) = $columns[$name];
        $orders = $this->refundedCmiOrders($result['data']['items']);
        foreach ($result['data']['items'] as &$item) {
            $shown = htmlspecialchars((string) (isset($item[$name]) ? $item[$name] : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $id = (int) (isset($item['entity_id']) ? $item['entity_id'] : 0);
            $order = isset($orders[$id]) ? $orders[$id] : null;
            if ($order !== null && (float) $order[$refundedField] > 0.0001) {
                $remaining = max(0.0, (float) $order[$totalField] - (float) $order[$refundedField]);
                $after = $this->prices->format($remaining, false, 2, null, (string) $order[$currencyField]);
                $shown = '<span style="text-decoration: line-through; color: #8a8a8a;">' . $shown . '</span><br>'
                    . '<span style="font-weight: 600;">' . htmlspecialchars((string) $after, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
            }
            $item[$name] = $shown;
        }
        unset($item);

        return $result;
    }

    /**
     * Totals of the CMI orders of this page that have refunds.
     *
     * @return array<int, array<string, string>> by order ID
     */
    private function refundedCmiOrders(array $items)
    {
        $ids = [];
        foreach ($items as $item) {
            $method = isset($item['payment_method']) ? $item['payment_method'] : '';
            $refunded = isset($item['total_refunded']) ? (float) $item['total_refunded'] : 0.0;
            if ($method === Settings::METHOD_CODE && $refunded > 0) {
                $ids[] = (int) $item['entity_id'];
            }
        }
        if (!$ids) {
            return [];
        }
        $db = $this->resource->getConnection('sales');
        $rows = $db->fetchAll($db->select()
            ->from($this->resource->getTableName('sales_order', 'sales'), ['entity_id', 'base_grand_total', 'grand_total', 'base_total_refunded', 'total_refunded', 'base_currency_code', 'order_currency_code'])
            ->where('entity_id IN (?)', $ids));
        $orders = [];
        foreach ($rows as $row) {
            $orders[(int) $row['entity_id']] = $row;
        }

        return $orders;
    }
}
