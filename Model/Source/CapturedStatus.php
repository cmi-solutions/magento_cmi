<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use CMI\Payment\Model\Config\Settings;
use Magento\Sales\Model\Config\Source\Order\Status;
use Magento\Sales\Model\Order;

/**
 * "Order status after capture": the statuses of Magento's Processing state, except the
 * module's "CMI payment authorized (to confirm)".
 */
class CapturedStatus extends Status
{
    /** @var string[] */
    protected $_stateStatuses = [Order::STATE_PROCESSING];

    public function toOptionArray()
    {
        return array_values(array_filter(parent::toOptionArray(), static function (array $option): bool {
            return $option['value'] !== '' && $option['value'] !== Settings::STATUS_PREAUTHORIZED;
        }));
    }
}
