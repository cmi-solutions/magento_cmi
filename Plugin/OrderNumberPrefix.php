<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Sequence\PrefixedSequence;
use Magento\Framework\DB\Sequence\SequenceInterface;
use Magento\SalesSequence\Model\Manager;

/**
 * The "Order ID prefix" of the CMI settings is put in front of the numbers of new orders (all
 * payment methods), so that an order has one number everywhere: in Magento, in its e-mails and
 * in the CMI back office. Invoices, shipments and credit memos keep their own numbers.
 */
class OrderNumberPrefix
{
    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param string $entityType
     * @param int|string $storeId
     */
    public function afterGetSequence(Manager $subject, SequenceInterface $result, $entityType, $storeId): SequenceInterface
    {
        if ($entityType !== 'order') {
            return $result;
        }
        $prefix = $this->settings->oidPrefix((int) $storeId);

        return $prefix !== '' ? new PrefixedSequence($result, $prefix) : $result;
    }
}
