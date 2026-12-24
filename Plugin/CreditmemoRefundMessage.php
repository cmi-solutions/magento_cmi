<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Service\RefundFailure;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Service\CreditmemoService;

/**
 * Shows why CMI refused a refund. Magento 2.0's credit memo service rethrows a refund's error as
 * "new LocalizedException($e->getMessage())", a string where a Phrase is expected: PHP stops with
 * an error that says nothing about the refund. The refund command's message is shown instead (in
 * every version, so the admin sees the same message everywhere).
 */
class CreditmemoRefundMessage
{
    /** @var RefundFailure */
    private $failure;

    public function __construct(RefundFailure $failure)
    {
        $this->failure = $failure;
    }

    /**
     * @param CreditmemoService $subject
     * @param \Closure $proceed
     * @return mixed
     * @throws LocalizedException
     */
    public function aroundRefund(CreditmemoService $subject, \Closure $proceed)
    {
        $this->failure->take();
        try {
            return call_user_func_array($proceed, array_slice(func_get_args(), 2));
        } catch (\Exception $e) {
            throw $this->explained($e);
        } catch (\Throwable $e) {
            // PHP 7: the string passed to LocalizedException is a TypeError.
            throw $this->explained($e);
        }
    }

    /**
     * @param \Exception|\Throwable $error
     * @return \Exception|\Throwable
     */
    private function explained($error)
    {
        $message = $this->failure->take();

        return $message !== null ? new LocalizedException(__('%1', $message)) : $error;
    }
}
