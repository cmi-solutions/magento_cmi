<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Protocol;

/** A CMI API call that could not be made or answered something unreadable. */
class ApiException extends \RuntimeException
{
    /** @var string */
    private $reason;

    /**
     * @param string $reason
     * @param string $message
     */
    public function __construct($reason, $message)
    {
        $reason = (string) $reason;
        $message = (string) $message;
        parent::__construct($message);
        $this->reason = $reason;
    }

    /**
     * Short machine-readable reason, e.g. "not_configured", "http_error", "html_response".
     *
     * @return string
     */
    public function getReason()
    {
        return $this->reason;
    }
}
