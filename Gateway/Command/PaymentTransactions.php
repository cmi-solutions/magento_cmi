<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Gateway\Command;

use CMI\Payment\Model\Service\LegacyTransactions;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

/** Finds the CMI payment of the order a payment command runs for. */
class PaymentTransactions
{
    /** @var TransactionRepository */
    private $repository;
    /** @var LegacyTransactions */
    private $legacy;

    public function __construct(TransactionRepository $repository, LegacyTransactions $legacy)
    {
        $this->repository = $repository;
        $this->legacy = $legacy;
    }

    /** @throws LocalizedException */
    public function forOrder(Order $order): Transaction
    {
        $transaction = $this->repository->findByOrderId((int) $order->getId()) ?? $this->legacy->forOrder($order);
        if (!$transaction) {
            throw new LocalizedException(__('No CMI payment was found for this order.'));
        }

        return $transaction;
    }

    /** Magento transaction ID of a CMI operation: CMI's TransId, unique per order. */
    public static function transactionId(Transaction $transaction, array $answer, string $type): string
    {
        $transId = trim((string) ($answer['TransId'] ?? ''));

        return ($transId !== '' ? $transId : $transaction->getOid()) . '-' . $type;
    }
}
