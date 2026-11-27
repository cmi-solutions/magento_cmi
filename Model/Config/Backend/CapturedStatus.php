<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Config\Backend;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\OrderStatuses;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * "Order status after capture": creates the chosen status ("Paid", "Delivered", "Waiting CMI
 * validation") when it does not exist yet, and for "Custom" creates or renames the merchant's own
 * status with the name entered below the list. All are statuses of the Processing state.
 */
class CapturedStatus extends Value
{
    const CUSTOM_NAME_MAX_LENGTH = 64;

    /** @var OrderStatuses */
    private $statuses;

    /**
     * @param \Magento\Framework\Model\ResourceModel\AbstractResource|null $resource
     * @param \Magento\Framework\Data\Collection\AbstractDb|null $resourceCollection
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        OrderStatuses $statuses,
        AbstractResource $resource = null,
        AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->statuses = $statuses;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $status = (string) $this->getValue();
        $fixed = Settings::CAPTURED_STATUS_LABELS;
        if (isset($fixed[$status])) {
            $this->statuses->ensure($status, (string) __($fixed[$status]));
        } elseif ($status === Settings::STATUS_CUSTOM) {
            $name = trim(strip_tags((string) $this->getFieldsetDataValue('custom_status_label')));
            if ($name === '' && $this->statuses->label(Settings::STATUS_CUSTOM) === null) {
                throw new LocalizedException(__('Enter the name of your custom order status.'));
            }
            if (mb_strlen($name) > self::CUSTOM_NAME_MAX_LENGTH) {
                throw new LocalizedException(__('The name of the custom order status must have %1 characters at most.', self::CUSTOM_NAME_MAX_LENGTH));
            }
            $this->statuses->ensure(Settings::STATUS_CUSTOM, $name !== '' ? $name : (string) $this->statuses->label(Settings::STATUS_CUSTOM), $name !== '');
        }

        return parent::beforeSave();
    }
}
