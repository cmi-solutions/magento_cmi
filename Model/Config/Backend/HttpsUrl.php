<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\ValidatorException;

/**
 * A CMI address: empty (the platform's own address) or an https:// address of CMI
 * (cmi.co.ma). The API credentials are sent to the API address and customers type their card
 * on the payment page, so another host is only accepted when the deployment allows it in
 * app/etc/env.php (payment/cmiecom/allow_custom_hosts = 1, e.g. with
 * bin/magento config:set --lock-env payment/cmiecom/allow_custom_hosts 1).
 */
class HttpsUrl extends Value
{
    const ALLOW_CUSTOM_HOSTS = 'payment/cmiecom/allow_custom_hosts';

    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '') {
            if (!preg_match('~^https://[^\s/?#]+~i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                throw new ValidatorException(__('The CMI addresses must start with https:// (%1).', $value));
            }
            if (!self::isCmiHost((string) parse_url($value, PHP_URL_HOST)) && !$this->_config->isSetFlag(self::ALLOW_CUSTOM_HOSTS)) {
                throw new ValidatorException(__('Only addresses of CMI (cmi.co.ma) can be entered here (%1). Leave the field empty to use the chosen platform\'s address.', $value));
            }
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * @param string $host
     * @return bool
     */
    public static function isCmiHost($host)
    {
        return (bool) preg_match('/(^|\.)cmi\.co\.ma$/', strtolower($host));
    }
}
