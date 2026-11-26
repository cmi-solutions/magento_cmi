<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Protocol\CmiProtocol;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository as Repo;
use Magento\Sales\Model\Order;

/**
 * Processes the payment result CMI sends: server to server (callbackUrl) and through the
 * customer's browser (okUrl / failUrl). Both are signed with the store key; only the server
 * callback updates the payment, the browser return only shows the result.
 */
class CallbackHandler
{
    /** Answers CMI understands. */
    public const ANSWER_POSTAUTH = 'ACTION=POSTAUTH';
    public const ANSWER_APPROVED = 'APPROVED';
    public const ANSWER_FAILURE = 'FAILURE';

    /** @var Settings */
    private $settings;
    /** @var Repo */
    private $repository;
    /** @var OrderUpdater */
    private $orders;
    /** @var LegacyTransactions */
    private $legacy;
    /** @var Log */
    private $log;

    public function __construct(Settings $settings, Repo $repository, OrderUpdater $orders, LegacyTransactions $legacy, Log $log)
    {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->legacy = $legacy;
        $this->log = $log;
    }

    /**
     * @param array<string, mixed> $fields the POST fields CMI sent
     * @param bool $isServer server callback (true) or browser return (false)
     *
     * @return array{transaction: Transaction|null, order: Order|null, answer: string, valid: bool}
     */
    public function handle(array $fields, bool $isServer): array
    {
        $fields = array_filter($fields, 'is_scalar');
        $oid = CmiProtocol::sanitizeOid((string) ($fields['oid'] ?? $fields['ReturnOid'] ?? ''));
        $transaction = $this->repository->findByOid($oid);
        $order = $transaction ? $this->orders->orderOf($transaction) : $this->legacy->findOrder($oid);
        $storeId = $transaction ? $transaction->getStoreId() : ($order ? (int) $order->getStoreId() : null);
        $refused = ['transaction' => null, 'order' => null, 'answer' => self::ANSWER_FAILURE, 'valid' => false];

        // The signature is checked with the store key of the order's own website.
        if ($order === null || !CmiProtocol::isValidCallback($fields, $this->settings->storeKey($storeId))) {
            $this->log->warning(sprintf('CMI %s rejected: %s (OrderId %s).', $isServer ? 'callback' : 'browser return', $order === null ? 'unknown OrderId' : 'invalid signature', $oid));

            return $refused;
        }
        if (!$isServer) {
            return ['transaction' => $transaction, 'order' => $order, 'answer' => self::ANSWER_APPROVED, 'valid' => true];
        }
        if (!$transaction) {
            // A payment started with version 1.x just before the update.
            $transaction = $this->legacy->forOrder($order, true);
            if (!$transaction || $transaction->getOid() !== $oid) {
                // The order was sent again since, under its new OrderId: this old one is not its payment.
                return $refused;
            }
        }

        // A repeated callback or a merchant action may be running: process them one at a time.
        $locked = $this->repository->acquireLockWaiting($transaction, 15);
        if (!$locked) {
            $this->log->warning('CMI callback processed while the payment was held by another request: OrderId ' . $oid);
        }
        try {
            $transaction = $this->repository->refresh($transaction);
            $order = $this->orders->orderOf($transaction) ?? $order;
            $answer = $this->process($transaction, $order, $fields);
        } finally {
            if ($locked) {
                $this->repository->releaseLock($transaction);
            }
        }

        return ['transaction' => $transaction, 'order' => $order, 'answer' => $answer, 'valid' => true];
    }

    private function process(Transaction $transaction, Order $order, array $fields): string
    {
        $approved = (string) ($fields['ProcReturnCode'] ?? '') === '00';
        $current = $transaction->getPaymentState();
        $code = (string) ($fields['ProcReturnCode'] ?? '');
        $transId = (string) ($fields['TransId'] ?? '');

        if ($current === PaymentState::CONFIRMED || ($this->orders->isPaid($order) && $current !== PaymentState::PRE_CONFIRMATION_REQUIRED)) {
            return self::ANSWER_APPROVED;
        }
        if (!PaymentState::acceptsCallback($current, $approved)) {
            // Late or repeated message (e.g. an earlier declined attempt): never downgrade the payment.
            $this->repository->log($transaction, Repo::LOG_INFO, $this->t('CMI callback ignored: it reports %1 (ProcReturnCode %2) but the payment is already %3.', $approved ? $this->t('an approval') : $this->t('a failure'), $code, $current));

            return self::ANSWER_APPROVED;
        }

        if (!$approved) {
            $message = $this->t('CMI callback: payment declined (%1, ProcReturnCode %2).', trim((string) ($fields['ErrMsg'] ?? '')) !== '' ? (string) $fields['ErrMsg'] : $this->t('declined'), $code);
            $this->orders->markDeclined($order, $message);
            $this->setState($transaction, PaymentState::FAILED, $fields);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);

            return self::ANSWER_APPROVED;
        }

        $currency = trim((string) ($fields['currency'] ?? ''));
        if ($currency !== $transaction->text('currency_num')) {
            // Signed by CMI, so this should never happen: don't let CMI capture it.
            $this->repository->log($transaction, Repo::LOG_ERROR, $this->t('CMI callback: CMI approved the payment in currency %1, not in the currency sent (%2). The payment was not accepted; check it in the CMI back office.', $currency !== '' ? $currency : '?', $transaction->text('currency_num')));

            return self::ANSWER_FAILURE;
        }
        $amount = round((float) str_replace(',', '.', (string) ($fields['amount'] ?? '0')), 2);
        if (!CmiProtocol::amountMatches($amount, $transaction->number('amount_charged'), $transaction->isLegacy())) {
            // Signed by CMI, so this should never happen: don't let CMI capture it.
            $this->repository->log($transaction, Repo::LOG_ERROR, $this->t('CMI callback: the amount approved by CMI (%1) is not the amount sent (%2). The payment was not accepted; check it in the CMI back office.', CmiProtocol::formatAmount($amount), CmiProtocol::formatAmount($transaction->number('amount_charged'))));

            return self::ANSWER_FAILURE;
        }
        $transaction->addOwnIds($fields);

        if ($this->orders->isClosed($order)) {
            // The order was cancelled meanwhile (by the customer's Cancel, the merchant or
            // Magento's clean-up of unpaid orders): the payment is kept pre-authorized, never
            // captured, so the merchant can void it.
            $transaction->setData('preauth_at', time());
            $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
            $message = $this->t('CMI approved a payment for this order after it was cancelled. It was not captured: void it with the Void at CMI button of the CMI payment tab, or in the CMI back office (TransId: %1).', $transId);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);
            $this->orders->addComment($order, $message);
            $this->log->warning('CMI: payment approved for the cancelled order ' . $order->getIncrementId());

            return self::ANSWER_APPROVED;
        }

        // Automatic confirmation: CMI captures the payment itself on the answer ACTION=POSTAUTH.
        if ($this->settings->confirmationMode($transaction->getStoreId()) === Settings::MODE_AUTOMATIC) {
            $message = $this->t('CMI callback: payment approved and captured (TransId: %1).', $transId);
            $this->orders->markCaptured($order, $transaction, $fields, $message);
            $this->setState($transaction, PaymentState::CONFIRMED, $fields);
            $this->repository->log($transaction, Repo::LOG_INFO, $message);

            return self::ANSWER_POSTAUTH;
        }

        // Manual confirmation: the payment stays pre-authorized until the merchant confirms it.
        $message = $this->t('CMI callback: payment pre-authorized (TransId: %1). Confirm it (Invoice > Capture Online) to capture the funds.', $transId);
        $this->orders->markPreauthorized($order, $transaction, $fields, $message);
        $transaction->setData('preauth_at', time());
        $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
        $this->repository->log($transaction, Repo::LOG_INFO, $message);

        return self::ANSWER_APPROVED;
    }

    private function setState(Transaction $transaction, string $state, array $fields): void
    {
        $transaction->setPaymentState($state);
        $transaction->setLastResponse($fields);
        $transaction->setData('next_check_at', 0);
        $this->repository->save($transaction);
    }

    /** @param mixed ...$arguments */
    private function t(string $text, ...$arguments): string
    {
        return (string) __($text, ...$arguments);
    }
}
