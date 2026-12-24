<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Sequence\PrefixedSequence;
use Magento\SalesSequence\Model\Manager;

/**
 * The "Order ID prefix" of the CMI settings is put in front of the numbers of new orders (all
 * payment methods), so that an order has one number everywhere: in Magento, in its e-mails and
 * in the CMI back office. Invoices, shipments and credit memos keep their own numbers.
 * (An around plugin: Magento 2.0 and 2.1 give "after" plugins no access to the arguments.)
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
     * @return \Magento\Framework\DB\Sequence\SequenceInterface
     */
    public function aroundGetSequence(Manager $subject, \Closure $proceed, $entityType, $storeId)
    {
        $sequence = $proceed($entityType, $storeId);
        if ($entityType !== 'order') {
            return $sequence;
        }
        $prefix = $this->settings->oidPrefix((int) $storeId);

        return $prefix !== '' ? new PrefixedSequence($sequence, $prefix) : $sequence;
    }
}
