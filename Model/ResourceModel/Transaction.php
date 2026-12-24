<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\ResourceModel;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Transaction extends AbstractDb
{
    const TABLE = 'cmi_transaction';
    const LOG_TABLE = 'cmi_transaction_log';

    protected function _construct()
    {
        $this->_init(self::TABLE, 'entity_id');
    }

    /**
     * lock_until and lock_token are left out on purpose: only TransactionRepository's atomic
     * queries write them, so saving a transaction never takes or releases another request's lock.
     * @param \Magento\Framework\Model\AbstractModel $object
     */
    protected function _prepareDataForSave(AbstractModel $object)
    {
        $data = parent::_prepareDataForSave($object);
        unset($data['lock_until'], $data['lock_token'], $data['created_at'], $data['updated_at']);

        return $data;
    }
}
