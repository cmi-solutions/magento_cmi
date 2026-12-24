<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

/**
 * Brings a Magento order in line with what already happened on CMI (for example a capture made
 * in the CMI back office): Magento's own capture, void and cancel run, but the payment
 * commands send nothing to CMI meanwhile.
 */
class SyncContext
{
    /** @var int */
    private $depth = 0;
    /** @var array<string, mixed> CMI's answer describing what happened */
    private $answer = [];

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function offline(array $answer, callable $operation)
    {
        ++$this->depth;
        $previous = $this->answer;
        $this->answer = $answer;
        try {
            return $operation();
        } finally {
            --$this->depth;
            $this->answer = $previous;
        }
    }

    public function isOffline(): bool
    {
        return $this->depth > 0;
    }

    /** @return array<string, mixed> */
    public function answer(): array
    {
        return $this->answer;
    }
}
