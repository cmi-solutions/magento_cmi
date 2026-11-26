<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

/** Outcome of an operation on a CMI payment (Confirm, Void, Refund, Check CMI). */
final class ActionResult
{
    /** @var bool */
    public $success;
    /** @var string */
    public $message;
    /** @var string short code, e.g. "foreign", "in_progress", "PRE_AUTHORIZED" */
    public $code;
    /** @var array<string, mixed> CMI's answer to the operation, when one was sent */
    public $answer;

    public function __construct(bool $success, string $message, string $code = '', array $answer = [])
    {
        $this->success = $success;
        $this->message = $message;
        $this->code = $code;
        $this->answer = $answer;
    }

    public static function ok(string $message, string $code = '', array $answer = []): self
    {
        return new self(true, $message, $code, $answer);
    }

    public static function error(string $message, string $code = ''): self
    {
        return new self(false, $message, $code);
    }
}
