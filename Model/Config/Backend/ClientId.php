<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\ValidatorException;

/** The CMI client ID: letters and digits only. */
class ClientId extends Value
{
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '' && !preg_match('/^[A-Za-z0-9]{1,32}$/', $value)) {
            throw new ValidatorException(__('The CMI Client ID may only contain letters and digits.'));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }
}
