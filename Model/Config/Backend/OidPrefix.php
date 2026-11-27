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

/**
 * The optional Order ID prefix: only the characters CMI accepts, 20 at most. Empty (the default):
 * the OrderId sent to CMI is the Magento order number itself.
 */
class OidPrefix extends Value
{
    public function beforeSave()
    {
        $this->setValue(TransactionGuard::sanitizeOidPrefix((string) $this->getValue()));

        return parent::beforeSave();
    }
}
