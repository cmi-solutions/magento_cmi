<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/** Language of CMI's payment page. */
class PaymentLanguage implements OptionSourceInterface
{
    /**
     * @return mixed[]
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'auto', 'label' => __('Language of the store')],
            ['value' => 'fr', 'label' => __('French')],
            ['value' => 'en', 'label' => __('English')],
            ['value' => 'ar', 'label' => __('Arabic')],
        ];
    }
}
