<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config\Backend;

use CMI\Payment\Model\Payment\TransactionGuard;
use Magento\Framework\App\Config\Value;

/** The Order ID prefix: only the characters CMI accepts, 20 at most; a new one when emptied. */
class OidPrefix extends Value
{
    public function beforeSave()
    {
        $prefix = TransactionGuard::sanitizeOidPrefix((string) $this->getValue());
        $this->setValue($prefix !== '' ? $prefix : TransactionGuard::generateOidPrefix());

        return parent::beforeSave();
    }
}
