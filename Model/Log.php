<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model;

use Psr\Log\LoggerInterface;

/**
 * Technical log of the module (var/log/cmi_payment.log). The payment history of each order is
 * kept separately, in the CMI payment tab of the order.
 */
class Log
{
    /** @var LoggerInterface */
    private $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param string $message
     * @param mixed[] $context
     * @return void
     */
    public function info($message, array $context = [])
    {
        $this->logger->info($message, $context);
    }

    /**
     * @param string $message
     * @param mixed[] $context
     * @return void
     */
    public function warning($message, array $context = [])
    {
        $this->logger->warning($message, $context);
    }

    /**
     * @param string $message
     * @param mixed[] $context
     * @return void
     */
    public function error($message, array $context = [])
    {
        $this->logger->error($message, $context);
    }
}
