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
use CMI\Payment\Model\Service\OrderStatuses;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;

/**
 * "Order status after capture": Processing, Paid, Delivered, Waiting CMI validation, the other
 * statuses assigned to the Processing state, and Custom (the merchant's own status, named in
 * the settings).
 */
class CapturedStatus implements OptionSourceInterface
{
    /** @var OrderStatuses */
    private $statuses;
    /** @var CollectionFactory */
    private $collectionFactory;

    public function __construct(OrderStatuses $statuses, CollectionFactory $collectionFactory)
    {
        $this->statuses = $statuses;
        $this->collectionFactory = $collectionFactory;
    }

    public function toOptionArray()
    {
        $options = [['value' => 'processing', 'label' => __('Processing')]];
        foreach (OrderStatuses::fixed() as $status => $label) {
            $options[] = ['value' => $status, 'label' => __($label)];
        }
        // Magento's "Suspected Fraud" also belongs to the Processing state: never for a captured payment.
        $listed = array_merge(['processing', 'fraud', Settings::STATUS_PREAUTHORIZED, Settings::STATUS_CUSTOM], array_keys(OrderStatuses::fixed()));
        $collection = $this->collectionFactory->create()->addStateFilter('processing');
        foreach ($collection as $status) {
            if (!in_array((string) $status->getStatus(), $listed, true)) {
                $options[] = ['value' => (string) $status->getStatus(), 'label' => (string) $status->getLabel()];
            }
        }
        $custom = $this->statuses->label(Settings::STATUS_CUSTOM);
        $options[] = [
            'value' => Settings::STATUS_CUSTOM,
            'label' => $custom !== null ? __('Custom: %1', $custom) : __('Custom: create my own status...'),
        ];

        return $options;
    }
}
