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

    /** @var array<int, array{token: string, depth: int}> locks held by this request */
    private $held = [];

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
     * callback, a customer's return, a merchant action and the cron never act on it together.
     *
     * The holder is identified by a random token: only that holder can release the lock, and
     * once its lock has expired and another operation took the payment, its writes are refused
     * (save()). Within one request the lock is re-entrant (an admin Confirm holds it while
     * Magento's capture asks for it again).
     */
    public function acquireLock(Transaction $transaction): bool
    {
        $id = (int) $transaction->getId();
        if ($id <= 0) {
            return false;
        }
        if (isset($this->held[$id])) {
            if ($this->renew($id)) {
                ++$this->held[$id]['depth'];

                return true;
            }
            unset($this->held[$id]);
        }
        $now = time();
        $token = bin2hex(random_bytes(16));
        $updated = $this->connection->getConnection('sales')->update(
            $this->table(),
            ['lock_until' => $now + self::LOCK_SECONDS, 'lock_token' => $token],
            ['entity_id = ?' => $id, 'lock_until < ?' => $now]
        );
        if ($updated !== 1) {
            return false;
        }
        $this->held[$id] = ['token' => $token, 'depth' => 1];

        return true;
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

    /** Release a lock this request holds; never another request's. */
    public function releaseLock(Transaction $transaction): void
    {
        $id = (int) $transaction->getId();
        if (!isset($this->held[$id])) {
            return;
        }
        if (--$this->held[$id]['depth'] > 0) {
            return;
        }
        $token = $this->held[$id]['token'];
        unset($this->held[$id]);
        $this->connection->getConnection('sales')->update(
            $this->table(),
            ['lock_until' => 0, 'lock_token' => ''],
            ['entity_id = ?' => $id, 'lock_token = ?' => $token]
        );
    }

    /** Whether this request holds the payment's lock. */
    public function holdsLock(Transaction $transaction): bool
    {
        return isset($this->held[(int) $transaction->getId()]);
    }

    /** Extend a lock this request holds; false when it expired and another operation took it. */
    private function renew(int $id): bool
    {
        $now = time();
        $updated = $this->connection->getConnection('sales')->update(
            $this->table(),
            ['lock_until' => $now + self::LOCK_SECONDS],
            ['entity_id = ?' => $id, 'lock_token = ?' => $this->held[$id]['token']]
        );
        if ($updated === 1) {
            return true;
        }
        // Same second, same values: MySQL counts no changed row. Read it back.
        $db = $this->connection->getConnection('sales');

        return (string) $db->fetchOne($db->select()->from($this->table(), ['lock_token'])->where('entity_id = ?', $id)) === $this->held[$id]['token'];
    }

    /** Reload a payment's values written by another request. */
    public function refresh(Transaction $transaction): Transaction
    {
        return $this->load((int) $transaction->getId()) ?? $transaction;
    }

    public function save(Transaction $transaction): void
    {
        $id = (int) $transaction->getId();
        if ($id > 0 && isset($this->held[$id]) && !$this->renew($id)) {
            // This operation's lock expired and another one holds the payment now: its view of
            // the payment may be stale, so nothing it decided is written.
            unset($this->held[$id]);
            throw new \RuntimeException('CMI: the payment ' . $transaction->getOid() . ' is now held by another operation; nothing was saved.');
        }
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

    /**
     * The random secret of a payment's customer links, created at first use. Written with an
     * atomic query, so two requests never create two different secrets.
     */
    public function linkSecret(Transaction $transaction): string
    {
        $secret = $transaction->text('link_secret');
        if ($secret !== '') {
            return $secret;
        }
        $db = $this->connection->getConnection('sales');
        $id = (int) $transaction->getId();
        $db->update($this->table(), ['link_secret' => bin2hex(random_bytes(32))], ['entity_id = ?' => $id, 'link_secret = ?' => '']);
        $secret = (string) $db->fetchOne($db->select()->from($this->table(), ['link_secret'])->where('entity_id = ?', $id));
        if ($secret === '') {
            throw new \RuntimeException('CMI: the payment of the link was not found.');
        }
        $transaction->setData('link_secret', $secret);

        return $secret;
    }

    // ── Payment forms issued ─────────────────────────────────────────────────

    /**
     * Record a payment form sent to CMI: its nonce, its signature, and the values CMI's result
     * must carry back (CmiProtocol::BOUND_FIELDS).
     *
     * @param array<string, string> $fields the signed form
     */
    public function recordForm(Transaction $transaction, string $nonce, array $fields): void
    {
        $expected = [];
        foreach (\CMI\Payment\Model\Protocol\CmiProtocol::BOUND_FIELDS as $name) {
            $expected[$name] = (string) ($fields[$name] ?? '');
        }
        $this->connection->getConnection('sales')->insert($this->attemptTable(), [
            'transaction_id' => (int) $transaction->getId(),
            'attempt_no' => $transaction->integer('attempt_no'),
            'nonce' => $nonce,
            'request_hash' => (string) ($fields['hash'] ?? ''),
            'expected' => (string) json_encode($expected),
        ]);
    }

    /**
     * The form of this payment whose nonce a result carries, or null.
     *
     * @return array{attempt_id: int, attempt_no: int, expected: array<string, string>, trans_id: string}|null
     */
    public function findForm(Transaction $transaction, string $nonce): ?array
    {
        if ($nonce === '' || !preg_match('/^[a-f0-9]{32}$/', $nonce)) {
            return null;
        }
        $db = $this->connection->getConnection('sales');
        $row = $db->fetchRow($db->select()->from($this->attemptTable())
            ->where('transaction_id = ?', (int) $transaction->getId())->where('nonce = ?', $nonce));
        if (!$row) {
            return null;
        }
        $expected = json_decode((string) $row['expected'], true);

        return [
            'attempt_id' => (int) $row['attempt_id'],
            'attempt_no' => (int) $row['attempt_no'],
            'expected' => is_array($expected) ? array_map('strval', $expected) : [],
            'trans_id' => (string) $row['trans_id'],
        ];
    }

    /** Whether forms were recorded for this payment (none: started before this version). */
    public function hasForms(Transaction $transaction): bool
    {
        $db = $this->connection->getConnection('sales');

        return (bool) $db->fetchOne($db->select()->from($this->attemptTable(), ['attempt_id'])
            ->where('transaction_id = ?', (int) $transaction->getId())->limit(1));
    }

    /** Whether a received signature is the signature of one of the forms the shop issued. */
    public function isIssuedRequestHash(string $hash): bool
    {
        if ($hash === '') {
            return false;
        }
        $db = $this->connection->getConnection('sales');

        return (bool) $db->fetchOne($db->select()->from($this->attemptTable(), ['attempt_id'])->where('request_hash = ?', $hash)->limit(1));
    }

    /** Whether CMI's TransId was already accepted for the form of another payment. */
    public function isTransIdUsedElsewhere(string $transId, Transaction $transaction): bool
    {
        if (trim($transId) === '') {
            return false;
        }
        $db = $this->connection->getConnection('sales');

        return (bool) $db->fetchOne($db->select()->from($this->attemptTable(), ['attempt_id'])
            ->where('trans_id = ?', trim($transId))->where('transaction_id <> ?', (int) $transaction->getId())->limit(1));
    }

    /** Remember the TransId CMI approved a form with. */
    public function markFormApproved(int $attemptId, string $transId): void
    {
        $this->connection->getConnection('sales')->update($this->attemptTable(), ['trans_id' => substr(trim($transId), 0, 64)], ['attempt_id = ?' => $attemptId]);
    }

    private function attemptTable(): string
    {
        return $this->connection->getTableName('cmi_payment_attempt', 'sales');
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
