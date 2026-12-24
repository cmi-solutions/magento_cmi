<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/** CMI platform: test or production. */
class Environment implements OptionSourceInterface
{
    /**
     * @return mixed[]
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'test', 'label' => __('Test (no real payment)')],
            ['value' => 'production', 'label' => __('Production (real payments)')],
        ];
    }
}
