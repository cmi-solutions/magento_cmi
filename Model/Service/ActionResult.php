<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

/** Outcome of an operation on a CMI payment (Confirm, Void, Refund, Check CMI). */
class ActionResult
{
    /** @var bool */
    public $success;
    /** @var string */
    public $message;
    /** @var string short code, e.g. "foreign", "in_progress", "PRE_AUTHORIZED" */
    public $code;
    /** @var array<string, mixed> CMI's answer to the operation, when one was sent */
    public $answer;

    /**
     * @param bool $success
     * @param string $message
     * @param string $code
     */
    public function __construct($success, $message, $code = '', array $answer = [])
    {
        $success = (bool) $success;
        $message = (string) $message;
        $code = (string) $code;
        $this->success = $success;
        $this->message = $message;
        $this->code = $code;
        $this->answer = $answer;
    }

    /**
     * @param string $message
     * @param string $code
     * @param mixed[] $answer
     * @return $this
     */
    public static function ok($message, $code = '', array $answer = [])
    {
        return new self(true, $message, $code, $answer);
    }

    /**
     * @param string $message
     * @param string $code
     * @return $this
     */
    public static function error($message, $code = '')
    {
        return new self(false, $message, $code);
    }
}
