<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Cron;

use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\PendingChecker;

/** Every 5 minutes: the automatic checks that are due (Complete Kit). */
class PendingChecks
{
    /** @var PendingChecker */
    private $checker;
    /** @var Log */
    private $log;

    public function __construct(PendingChecker $checker, Log $log)
    {
        $this->checker = $checker;
        $this->log = $log;
    }

    /**
     * @return void
     */
    public function execute()
    {
        try {
            $checked = $this->checker->runDue();
            if ($checked > 0) {
                $this->log->info(sprintf('CMI automatic checks: %d order(s) checked.', $checked));
            }
        } catch (\Throwable $e) {
            $this->log->error('CMI automatic checks failed: ' . $e->getMessage());
        } catch (\Exception $e) {
            $this->log->error('CMI automatic checks failed: ' . $e->getMessage());
        }
    }
}
