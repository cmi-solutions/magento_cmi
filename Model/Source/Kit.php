<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/** CMI kit: Standard (CMI back office) or Complete (also from Magento, with the API). */
class Kit implements OptionSourceInterface
{
    /**
     * @return mixed[]
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'standard', 'label' => __('Standard Kit')],
            ['value' => 'complete', 'label' => __('Complete Kit')],
        ];
    }
}
