<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

/**
 * Why the refund command refused a refund, for Plugin\CreditmemoRefundMessage: Magento 2.0's
 * credit memo service loses that message (it passes it as a string to LocalizedException, which
 * fails). One instance per request.
 */
class RefundFailure
{
    /** @var string|null */
    private $message;

    /**
     * @param string $message
     * @return void
     */
    public function remember($message)
    {
        $this->message = (string) $message;
    }

    /**
     * The message remembered since the last call, if any.
     *
     * @return string|null
     */
    public function take()
    {
        $message = $this->message;
        $this->message = null;

        return $message;
    }
}
