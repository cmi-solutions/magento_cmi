<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model;

use CMI\Payment\Model\ResourceModel\Transaction as TransactionResource;
use Magento\Framework\App\ResourceConnection;

/**
 * Reads and writes CMI payments and their history.
 */
class TransactionRepository
{
    public const LOG_INFO = 'info';
    public const LOG_WARNING = 'warning';
    public const LOG_ERROR = 'error';

    /** How long an operation may hold a payment before the lock is considered stale. */
    private const LOCK_SECONDS = 120;

    /** @var TransactionFactory */
    private $factory;
    /** @var TransactionResource */
    private $resource;
    /** @var ResourceConnection */
    private $connection;

    public function __construct(TransactionFactory $factory, TransactionResource $resource, ResourceConnection $connection)
    {
        $this->factory = $factory;
        $this->resource = $resource;
        $this->connection = $connection;
    }

    public function create(): Transaction
    {
        return $this->factory->create();
    }

    public function findByOid(string $oid): ?Transaction
    {
        if ($oid === '') {
            return null;
        }
        $db = $this->connection->getConnection('sales');
        $id = (int) $db->fetchOne(
            $db->select()->from($this->table(), ['entity_id'])->where('oid = ?', $oid)->order('entity_id DESC')->limit(1)
        );

        return $this->load($id);
    }

    public function findByOrderId(int $orderId): ?Transaction
    {
        if ($orderId <= 0) {
            return null;
        }
        $db = $this->connection->getConnection('sales');
        $id = (int) $db->fetchOne($db->select()->from($this->table(), ['entity_id'])->where('order_id = ?', $orderId));

        return $this->load($id);
    }

    /** @return Transaction[] payments whose automatic status check is due */
    public function findDueChecks(int $now, int $limit): array
    {
        $db = $this->connection->getConnection('sales');
        $ids = $db->fetchCol(
            $db->select()->from($this->table(), ['entity_id'])
                ->where('next_check_at > 0')->where('next_check_at <= ?', $now)
                ->order('next_check_at ASC')->limit(max(1, $limit))
        );
        $transactions = [];
        foreach ($ids as $id) {
            $transaction = $this->load((int) $id);
            if ($transaction) {
                $transactions[] = $transaction;
            }
        }

        return $transactions;
    }

    /**
     * Hold a payment for one operation. Atomic: only one request holds it at a time, so a
     * callback, a customer's return and a merchant action never act on it together.
     */
    public function acquireLock(Transaction $transaction): bool
    {
        $now = time();
        $db = $this->connection->getConnection('sales');
        $updated = $db->update(
            $this->table(),
            ['lock_until' => $now + self::LOCK_SECONDS],
            ['entity_id = ?' => (int) $transaction->getId(), 'lock_until < ?' => $now]
        );

        return $updated === 1;
    }

    /** Wait (up to $seconds) for a payment held by another request. */
    public function acquireLockWaiting(Transaction $transaction, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            if ($this->acquireLock($transaction)) {
                return true;
            }
            usleep(250000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function releaseLock(Transaction $transaction): void
    {
        $this->connection->getConnection('sales')->update($this->table(), ['lock_until' => 0], ['entity_id = ?' => (int) $transaction->getId()]);
    }

    /** Reload a payment's values written by another request. */
    public function refresh(Transaction $transaction): Transaction
    {
        return $this->load((int) $transaction->getId()) ?? $transaction;
    }

    public function save(Transaction $transaction): void
    {
        $this->resource->save($transaction);
        // The orders grid shows the CMI OrderId and state (also kept in line by the grid's join).
        $this->connection->getConnection('sales')->update(
            $this->connection->getTableName('sales_order_grid', 'sales'),
            ['cmi_oid' => $transaction->getOid(), 'cmi_state' => \CMI\Payment\Model\Source\PaymentStateOptions::displayState($transaction)],
            ['entity_id = ?' => $transaction->getOrderId()]
        );
    }

    public function log(Transaction $transaction, string $level, string $message): void
    {
        if (!$transaction->getId()) {
            return;
        }
        $this->connection->getConnection('sales')->insert($this->connection->getTableName(TransactionResource::LOG_TABLE, 'sales'), [
            'transaction_id' => (int) $transaction->getId(),
            'level' => in_array($level, [self::LOG_INFO, self::LOG_WARNING, self::LOG_ERROR], true) ? $level : self::LOG_INFO,
            'message' => mb_substr($message, 0, 2000),
        ]);
    }

    /** @return array<int, array{level: string, message: string, created_at: string}> newest first */
    public function logs(Transaction $transaction, int $limit = 50): array
    {
        $db = $this->connection->getConnection('sales');

        return $db->fetchAll(
            $db->select()->from($this->connection->getTableName(TransactionResource::LOG_TABLE, 'sales'), ['level', 'message', 'created_at'])
                ->where('transaction_id = ?', (int) $transaction->getId())
                ->order('log_id DESC')->limit(max(1, $limit))
        );
    }

    private function load(int $id): ?Transaction
    {
        if ($id <= 0) {
            return null;
        }
        $transaction = $this->factory->create();
        $this->resource->load($transaction, $id);

        return $transaction->getId() ? $transaction : null;
    }

    private function table(): string
    {
        return $this->connection->getTableName(TransactionResource::TABLE, 'sales');
    }
}
