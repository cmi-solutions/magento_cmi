<?php

declare(strict_types=1);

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
    private const KEPT_FIELDS = [
        'Response', 'ProcReturnCode', 'ErrMsg', 'TransId', 'HostRefNum', 'AuthCode', 'mdStatus',
        'TRANS_STAT', 'CHARGE_TYPE_CD', 'CAPTURE_AMT', 'MaskedPan', 'EXTRA_CARDBRAND',
    ];

    /** @var string */
    protected $_eventPrefix = 'cmi_transaction';

    protected function _construct()
    {
        $this->_init(ResourceModel\Transaction::class);
    }

    public function text(string $field): string
    {
        $value = $this->getData($field);

        return is_scalar($value) ? (string) $value : '';
    }

    public function number(string $field): float
    {
        return (float) $this->getData($field);
    }

    public function integer(string $field): int
    {
        return (int) $this->getData($field);
    }

    public function getOid(): string
    {
        return $this->text('oid');
    }

    public function getOrderId(): int
    {
        return $this->integer('order_id');
    }

    public function getStoreId(): int
    {
        return $this->integer('store_id');
    }

    public function getPaymentState(): string
    {
        return $this->text('payment_state');
    }

    public function setPaymentState(string $state): self
    {
        return $this->setData('payment_state', $state);
    }

    public function isLegacy(): bool
    {
        return (bool) $this->getData('legacy');
    }

    /** @return string[] */
    public function getOwnIds(): array
    {
        $ids = json_decode($this->text('own_ids') ?: '[]', true);

        return is_array($ids) ? array_values(array_filter(array_map('strval', $ids))) : [];
    }

    /** Remember the TransId / HostRefNum of an answer that belongs to this payment. */
    public function addOwnIds(array $answer): bool
    {
        $known = $this->getOwnIds();
        $ids = array_values(array_unique(array_filter(array_merge($known, [
            trim((string) ($answer['TransId'] ?? '')),
            trim((string) ($answer['HostRefNum'] ?? '')),
        ]))));
        if (array_diff($ids, $known)) {
            $this->setData('own_ids', (string) json_encode($ids));

            return true;
        }

        return false;
    }

    /** @return array<string, string> */
    public function getLastResponse(): array
    {
        $data = json_decode($this->text('last_response') ?: '{}', true);

        return is_array($data) ? $data : [];
    }

    public function setLastResponse(array $answer): void
    {
        // The card is only reported by the payment callback: keep it across later API answers.
        $data = array_intersect_key($this->getLastResponse(), ['MaskedPan' => true, 'EXTRA_CARDBRAND' => true]);
        foreach (self::KEPT_FIELDS as $field) {
            if (isset($answer[$field]) && is_scalar($answer[$field]) && trim((string) $answer[$field]) !== '') {
                $data[$field] = substr(strip_tags(trim((string) $answer[$field])), 0, 255);
            }
        }
        $this->setData('last_response', (string) json_encode($data));
    }

    /** Last four digits of the card, from the payment callback ('' when unknown). */
    public function cardLastDigits(): string
    {
        return substr((string) preg_replace('/\D/', '', (string) ($this->getLastResponse()['MaskedPan'] ?? '')), -4);
    }

    public function cardBrand(): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9 _-]/', '', (string) ($this->getLastResponse()['EXTRA_CARDBRAND'] ?? '')));
    }

    /** Whether the amount CMI charged is known (it is not for some orders paid before 2.0.0). */
    public function hasKnownAmount(): bool
    {
        return $this->number('amount_charged') > 0 && $this->number('rate_base') > 0;
    }

    /** @return array{total: float, refunded: float, remaining: float} in the charged currency */
    public function balance(): array
    {
        return Amounts::balance($this->number('amount_charged'), $this->number('refunded'));
    }

    /** Remaining refundable amount in the base currency. */
    public function remainingBase(): float
    {
        return round(max(0.0, $this->number('amount_base') - $this->number('refunded_base')), 2);
    }

    /** Values the ownership guard compares with CMI's records. */
    public function ownershipData(): array
    {
        return [
            'ids' => $this->getOwnIds(),
            'amount_minor' => $this->number('amount_charged') > 0 ? TransactionGuard::toMinorUnits($this->number('amount_charged')) : null,
            'sent_at' => $this->integer('sent_at') > 0 ? $this->integer('sent_at') : null,
        ];
    }

    /** Whether the order was converted to MAD. */
    public function isConverted(): bool
    {
        return strtoupper($this->text('order_currency')) !== strtoupper($this->text('currency_iso'));
    }
}
