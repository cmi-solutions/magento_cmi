<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model;

use CMI\Payment\Model\Payment\Amounts;
use CMI\Payment\Model\Payment\TransactionGuard;
use Magento\Framework\Model\AbstractModel;

/**
 * One CMI payment: the OrderId sent to CMI and everything recorded about it (one per order).
 */
class Transaction extends AbstractModel
{
    /** Fields of a CMI answer worth keeping (never card data beyond the masked number). */
    const KEPT_FIELDS = [
        'Response', 'ProcReturnCode', 'ErrMsg', 'TransId', 'HostRefNum', 'AuthCode', 'mdStatus',
        'TRANS_STAT', 'CHARGE_TYPE_CD', 'CAPTURE_AMT', 'MaskedPan', 'EXTRA_CARDBRAND',
    ];

    /** @var string */
    protected $_eventPrefix = 'cmi_transaction';

    protected function _construct()
    {
        $this->_init(ResourceModel\Transaction::class);
    }

    /**
     * @param string $field
     * @return string
     */
    public function text($field)
    {
        $value = $this->getData($field);

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param string $field
     * @return float
     */
    public function number($field)
    {
        return (float) $this->getData($field);
    }

    /**
     * @param string $field
     * @return int
     */
    public function integer($field)
    {
        return (int) $this->getData($field);
    }

    /**
     * @return string
     */
    public function getOid()
    {
        return $this->text('oid');
    }

    /**
     * @return int
     */
    public function getOrderId()
    {
        return $this->integer('order_id');
    }

    /**
     * @return int
     */
    public function getStoreId()
    {
        return $this->integer('store_id');
    }

    /**
     * @return string
     */
    public function getPaymentState()
    {
        return $this->text('payment_state');
    }

    /**
     * @param string $state
     * @return $this
     */
    public function setPaymentState($state)
    {
        return $this->setData('payment_state', $state);
    }

    /**
     * @return bool
     */
    public function isLegacy()
    {
        return (bool) $this->getData('legacy');
    }

    /** @return string[] */
    public function getOwnIds()
    {
        $ids = json_decode($this->text('own_ids') ?: '[]', true);

        return is_array($ids) ? array_values(array_filter(array_map('strval', $ids))) : [];
    }

    /**
     * Remember the TransId / HostRefNum of an answer that belongs to this payment.
     *
     * @param mixed[] $answer
     * @return bool
     */
    public function addOwnIds(array $answer)
    {
        $known = $this->getOwnIds();
        $ids = array_values(array_unique(array_filter(array_merge($known, [
            trim((string) (isset($answer['TransId']) ? $answer['TransId'] : '')),
            trim((string) (isset($answer['HostRefNum']) ? $answer['HostRefNum'] : '')),
        ]))));
        if (array_diff($ids, $known)) {
            $this->setData('own_ids', (string) json_encode($ids));

            return true;
        }

        return false;
    }

    /** @return array<string, string> */
    public function getLastResponse()
    {
        $data = json_decode($this->text('last_response') ?: '{}', true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param mixed[] $answer
     * @return void
     */
    public function setLastResponse(array $answer)
    {
        // The card is only reported by the payment callback: keep it across later API answers.
        $data = array_intersect_key($this->getLastResponse(), ['MaskedPan' => true, 'EXTRA_CARDBRAND' => true]);
        foreach (self::KEPT_FIELDS as $field) {
            if (isset($answer[$field]) && is_scalar($answer[$field]) && trim((string) $answer[$field]) !== '') {
                $data[$field] = (string) substr(strip_tags(trim((string) $answer[$field])), 0, 255);
            }
        }
        $this->setData('last_response', (string) json_encode($data));
    }

    /**
     * Last four digits of the card, from the payment callback ('' when unknown).
     *
     * @return string
     */
    public function cardLastDigits()
    {
        return (string) substr((string) preg_replace('/\D/', '', (string) (isset($this->getLastResponse()['MaskedPan']) ? $this->getLastResponse()['MaskedPan'] : '')), -4);
    }

    /**
     * @return string
     */
    public function cardBrand()
    {
        return trim((string) preg_replace('/[^A-Za-z0-9 _-]/', '', (string) (isset($this->getLastResponse()['EXTRA_CARDBRAND']) ? $this->getLastResponse()['EXTRA_CARDBRAND'] : '')));
    }

    /**
     * Whether the amount CMI charged is known (it is not for some orders paid before 2.0.0).
     *
     * @return bool
     */
    public function hasKnownAmount()
    {
        return $this->number('amount_charged') > 0 && $this->number('rate_base') > 0;
    }

    /** @return array{total: float, refunded: float, remaining: float} in the charged currency */
    public function balance()
    {
        return Amounts::balance($this->number('amount_charged'), $this->number('refunded'));
    }

    /**
     * Remaining refundable amount in the base currency.
     *
     * @return float
     */
    public function remainingBase()
    {
        return round(max(0.0, $this->number('amount_base') - $this->number('refunded_base')), 2);
    }

    /**
     * Values the ownership guard compares with CMI's records.
     *
     * @return mixed[]
     */
    public function ownershipData()
    {
        return [
            'ids' => $this->getOwnIds(),
            'amount_minor' => $this->number('amount_charged') > 0 ? TransactionGuard::toMinorUnits($this->number('amount_charged')) : null,
            'sent_at' => $this->integer('sent_at') > 0 ? $this->integer('sent_at') : null,
        ];
    }

    /**
     * Whether the order was converted to MAD.
     *
     * @return bool
     */
    public function isConverted()
    {
        return strtoupper($this->text('order_currency')) !== strtoupper($this->text('currency_iso'));
    }
}
