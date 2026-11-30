<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Sequence;

use Magento\Framework\DB\Sequence\SequenceInterface;

/**
 * Magento's order number sequence with the "Order ID prefix" of the CMI settings in front of each
 * new number (SHOP1-000000012), so that the order number and the CMI OrderId are the same.
 */
class PrefixedSequence implements SequenceInterface
{
    /** @var SequenceInterface */
    private $sequence;
    /** @var string */
    private $prefix;

    /**
     * @param string $prefix
     */
    public function __construct(SequenceInterface $sequence, $prefix)
    {
        $this->sequence = $sequence;
        $this->prefix = (string) $prefix;
    }

    public function getCurrentValue()
    {
        return $this->withPrefix($this->sequence->getCurrentValue());
    }

    public function getNextValue()
    {
        return $this->withPrefix($this->sequence->getNextValue());
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function withPrefix($value)
    {
        if ($value === null || $value === false || (string) $value === '' || strpos((string) $value, $this->prefix) === 0) {
            return $value;
        }

        return $this->prefix . $value;
    }
}
