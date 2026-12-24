<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/** Payment confirmation: captured at once, or pre-authorized and confirmed later. */
class ConfirmationMode implements OptionSourceInterface
{
    /**
     * @return mixed[]
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'automatic', 'label' => __('Automatic')],
            ['value' => 'manual', 'label' => __('Manual (pre-authorization)')],
        ];
    }
}
