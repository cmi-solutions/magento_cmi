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
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\ValidatorException;

/** The store key, saved encrypted. CMI refuses keys containing the word "SKS". */
class StoreKey extends Encrypted
{
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        // "******" keeps the saved key (the field never shows it).
        if ($value !== '' && !preg_match('/^\*+$/', $value)) {
            if (!TransactionGuard::isValidStoreKey($value)) {
                throw new ValidatorException(__('The CMI store key must not contain the word "SKS". Set another key in your CMI merchant center.'));
            }
            $this->setValue($value);
        }

        return parent::beforeSave();
    }
}
