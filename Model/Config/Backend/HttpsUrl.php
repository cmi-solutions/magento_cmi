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

/** A CMI address: empty (the platform's own address) or an https:// URL. */
class HttpsUrl extends Value
{
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '' && (!preg_match('#^https://[^\s/?#]+#i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false)) {
            throw new ValidatorException(__('The CMI addresses must start with https:// (%1).', $value));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }
}
