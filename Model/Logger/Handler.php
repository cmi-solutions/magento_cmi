<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Logger;

use Magento\Framework\Logger\Handler\Base;

/**
 * The module's technical log, var/log/cmi_payment.log. Magento 2.0's log handler takes no file
 * name argument: the file is set here, which every version reads.
 */
class Handler extends Base
{
    /** @var string */
    protected $fileName = '/var/log/cmi_payment.log';
}
