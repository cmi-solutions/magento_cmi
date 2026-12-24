<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config\Backend;

use CMI\Payment\Model\Config\UrlPolicy;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * A CMI address: empty (the platform's own address) or an https:// address of CMI
 * (cmi.co.ma). The API credentials are sent to the API address and customers type their card
 * on the payment page, so another host is only accepted when the deployment allows it in
 * app/etc/env.php (see UrlPolicy). The same rule is applied again whenever an address is used.
 */
class HttpsUrl extends Value
{
    const ALLOW_CUSTOM_HOSTS = 'payment/cmiecom/allow_custom_hosts';

    /** @var UrlPolicy */
    private $urlPolicy;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param UrlPolicy $urlPolicy
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param mixed[] $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        UrlPolicy $urlPolicy,
        AbstractResource $resource = null,
        AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
        $this->urlPolicy = $urlPolicy;
    }

    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '') {
            $problem = $this->urlPolicy->problem($value);
            if (in_array($problem, ['invalid', 'not_https', 'credentials_or_fragment'], true)) {
                throw new ValidatorException(__('The CMI addresses must start with https:// (%1).', $value));
            }
            if ($problem !== '') {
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
        return UrlPolicy::isCmiHost($host);
    }
}
