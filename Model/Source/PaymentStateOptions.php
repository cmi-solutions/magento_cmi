<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Source;

use CMI\Payment\Model\Payment\PaymentState;
use Magento\Framework\Data\OptionSourceInterface;

/** Labels of the CMI payment states (orders grid, order page). */
class PaymentStateOptions implements OptionSourceInterface
{
    /** @return array<string, string> */
    public function labels()
    {
        return [
            PaymentState::INITIATED => (string) __('Awaiting payment'),
            PaymentState::FAILED => (string) __('Declined'),
            PaymentState::CLIENT_CANCELLED => (string) __('Cancelled by the customer'),
            PaymentState::PRE_CONFIRMATION_REQUIRED => (string) __('Authorized, to confirm'),
            PaymentState::CONFIRMED => (string) __('Captured'),
            PaymentState::VOIDED => (string) __('Voided'),
            PaymentState::REFUNDED => (string) __('Refunded'),
        ];
    }

    /**
     * @param string $state
     * @return string
     */
    public function label($state)
    {
        return isset($this->labels()[$state]) ? $this->labels()[$state] : (string) __('Not checked yet');
    }

    /**
     * @return mixed[]
     */
    public function toOptionArray()
    {
        $options = [];
        foreach ($this->labels() as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }
}
