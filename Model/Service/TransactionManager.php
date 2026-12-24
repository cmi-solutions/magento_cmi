<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Api\ApiClient;
use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Payment\Amounts;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Payment\TransactionGuard;
use CMI\Payment\Model\Protocol\ApiException;
use CMI\Payment\Model\Protocol\CmiProtocol;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository as Repo;

/**
 * Operations on a CMI payment (Complete Kit): Confirm (PostAuth), Void, Refund (Credit) and
 * Check CMI, and bringing an order in line with CMI's records.
 *
 * Every operation first checks, read-only, that the CMI transaction behind the OrderId is this
 * order's own payment, and that CMI's current state allows it.
 *
 * confirm(), void() and refund() only talk to CMI and update the payment record: they are
 * called by the payment commands, inside Magento's own invoice, void and credit memo
 * operations, which update the order. check() and sync() update the order themselves.
 */
class TransactionManager
{
    /** @var Settings */
    private $settings;
    /** @var Repo */
    private $repository;
    /** @var OrderUpdater */
    private $orders;
    /** @var ApiClient */
    private $api;
    /** @var Log */
    private $log;

    public function __construct(Settings $settings, Repo $repository, OrderUpdater $orders, ApiClient $api, Log $log)
    {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->api = $api;
        $this->log = $log;
    }

    // ── Operations sent to CMI ───────────────────────────────────────────────
    /**
     * Capture a pre-authorization (PostAuth).
     *
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    public function confirm(Transaction $transaction)
    {
        if ($transaction->getPaymentState() === PaymentState::CONFIRMED) {
            return ActionResult::ok($this->t('This payment is already confirmed.'), 'already_confirmed', $transaction->getLastResponse());
        }
        if (!PaymentState::canConfirm($transaction->getPaymentState())) {
            return ActionResult::error($this->t('Only a pre-authorized CMI payment can be confirmed.'), 'not_preauthorized');
        }

        return $this->locked($transaction, function () use ($transaction) {
            if (!PaymentState::canConfirm($transaction->getPaymentState())) {
                return ActionResult::error($this->t('Only a pre-authorized CMI payment can be confirmed.'), 'not_preauthorized');
            }
            $guard = $this->guard($transaction, 'confirm');
            if ($guard !== null) {
                return $guard;
            }
            $answer = $this->call('PostAuth', $transaction);
            if ($answer instanceof ActionResult) {
                return $answer;
            }
            if ((isset($answer['Response']) ? $answer['Response'] : '') !== 'Approved') {
                return $this->rejected($transaction, $answer, $this->t('CMI refused to confirm the payment.'));
            }
            $transaction->addOwnIds($answer);
            $this->setPaymentState($transaction, PaymentState::CONFIRMED, $answer);
            $message = $this->t('Pre-authorization confirmed and captured on CMI (TransId: %1).', $this->na(isset($answer['TransId']) ? $answer['TransId'] : ''));
            $this->repository->log($transaction, Repo::LOG_INFO, $message);

            return ActionResult::ok($message, '', $answer);
        });
    }

    /**
     * Cancel a pre-authorization (Void).
     *
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    public function void(Transaction $transaction)
    {
        if (in_array($transaction->getPaymentState(), [PaymentState::VOIDED, PaymentState::CLIENT_CANCELLED], true)) {
            return ActionResult::ok($this->t('This payment is already cancelled.'), 'already_cancelled');
        }
        if (!PaymentState::canConfirm($transaction->getPaymentState())) {
            return ActionResult::error($this->t('Only a pre-authorized CMI payment can be voided. A captured payment must be refunded.'), 'not_preauthorized');
        }

        return $this->locked($transaction, function () use ($transaction) {
            if (!PaymentState::canConfirm($transaction->getPaymentState())) {
                return ActionResult::error($this->t('Only a pre-authorized CMI payment can be voided. A captured payment must be refunded.'), 'not_preauthorized');
            }
            $guard = $this->guard($transaction, 'void');
            if ($guard !== null) {
                return $guard;
            }
            $answer = $this->call('Void', $transaction);
            if ($answer instanceof ActionResult) {
                return $answer;
            }
            if ((isset($answer['Response']) ? $answer['Response'] : '') !== 'Approved') {
                return $this->rejected($transaction, $answer, $this->t('CMI refused to void the payment.'));
            }
            $transaction->addOwnIds($answer);
            $this->setPaymentState($transaction, PaymentState::VOIDED, $answer);
            $message = $this->t('Pre-authorization voided on CMI (TransId: %1).', $this->na(isset($answer['TransId']) ? $answer['TransId'] : ''));
            $this->repository->log($transaction, Repo::LOG_INFO, $message);

            return ActionResult::ok($message, '', $answer);
        });
    }

    /**
     * Refund a captured payment (Credit), fully or partly.
     *
     * @param float|null $baseAmount amount in the base currency (a credit memo); null: the whole remaining balance
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param string $reason
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    public function refund(Transaction $transaction, $baseAmount, $reason = '')
    {
        if (!PaymentState::canRefund($transaction->getPaymentState())) {
            return ActionResult::error($this->t('Only a captured CMI payment can be refunded. A pre-authorization must be voided.'), 'not_captured');
        }
        if (!$transaction->hasKnownAmount()) {
            return ActionResult::error($this->t('The amount charged by CMI was not recorded for this older order, so the refund cannot be calculated. Refund it in the CMI back office, then use Refund Offline.'), 'amount_unknown');
        }

        return $this->locked($transaction, function () use ($transaction, $baseAmount, $reason) {
            if (!PaymentState::canRefund($transaction->getPaymentState())) {
                return ActionResult::error($this->t('Only a captured CMI payment can be refunded. A pre-authorization must be voided.'), 'not_captured');
            }
            $balance = $transaction->balance();
            $remainingBase = $transaction->remainingBase();
            $refundBase = isset($baseAmount) ? $baseAmount : $remainingBase;
            if ($refundBase <= 0) {
                return ActionResult::error($this->t('Invalid refund amount.'), 'invalid_amount');
            }
            if ($refundBase > $remainingBase + 0.001) {
                return ActionResult::error($this->t('The refund (%1 %2) is more than the remaining balance (%3 %2).', CmiProtocol::formatAmount($refundBase), $transaction->text('base_currency'), CmiProtocol::formatAmount($remainingBase)), 'amount_exceeded');
            }
            $guard = $this->guard($transaction, 'refund');
            if ($guard !== null) {
                return $guard;
            }
            // A refund made in the CMI back office is not recorded here yet: the balance would be wrong.
            $cmiRefunded = $this->refundedOnCmi($transaction);
            if ($cmiRefunded !== null && $cmiRefunded > $balance['refunded'] + 0.009) {
                return ActionResult::error($this->t('CMI shows %1 %3 already refunded, but only %2 %3 is recorded here: a refund was probably made in the CMI back office. Click Check CMI to update the order, then refund the remaining balance (or use Refund Offline for what was already refunded on CMI).', CmiProtocol::formatAmount($cmiRefunded), CmiProtocol::formatAmount($balance['refunded']), $transaction->text('currency_iso')), 'out_of_sync');
            }
            $split = Amounts::refundFromBase($refundBase, $remainingBase, $balance['remaining'], $transaction->number('rate_base'));

            $answer = $this->call('Credit', $transaction, CmiProtocol::formatAmount($split['charged']));
            if ($answer instanceof ActionResult) {
                return $answer;
            }
            if ((isset($answer['Response']) ? $answer['Response'] : '') !== 'Approved') {
                return $this->rejected($transaction, $answer, $this->t('CMI refused the refund.'));
            }
            $transaction->addOwnIds($answer);
            $transaction->setData('refunded', round($transaction->number('refunded') + $split['charged'], 2));
            $transaction->setData('refunded_base', round($transaction->number('refunded_base') + $split['base'], 2));
            $after = $transaction->balance();
            $full = $split['full'] || $after['remaining'] <= 0.001;
            $this->setPaymentState($transaction, $full ? PaymentState::REFUNDED : PaymentState::CONFIRMED, $answer);
            $message = $this->t('Refund of %1 %2%3 made on CMI (TransId: %4). Refunded in total: %5 of %6 %2.', CmiProtocol::formatAmount($split['charged']), $transaction->text('currency_iso'), $transaction->text('base_currency') !== $transaction->text('currency_iso') ? sprintf(' (%s %s)', CmiProtocol::formatAmount($split['base']), $transaction->text('base_currency')) : '', $this->na(isset($answer['TransId']) ? $answer['TransId'] : ''), CmiProtocol::formatAmount($after['refunded']), CmiProtocol::formatAmount($after['total']));
            if ($reason !== '') {
                $message .= ' ' . $this->t('Reason: %1', $reason);
            }
            $this->repository->log($transaction, Repo::LOG_INFO, $message);

            return ActionResult::ok($message, $full ? 'full' : 'partial', $answer);
        });
    }

    /**
     * Check CMI: read the payment's state at CMI and bring the order in line.
     *
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    public function check(Transaction $transaction)
    {
        return $this->locked($transaction, function () use ($transaction) {
            $result = $this->sync($transaction);

            return new ActionResult(!in_array($result['status'], ['ERROR', 'AMOUNT_MISMATCH'], true), $result['message'], $result['status']);
        });
    }

    /**
     * Days since the pre-authorization, according to CMI, when the merchant should inform the
     * customer before confirming (0 otherwise). Advisory only.
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param bool $askCmi
     * @return int
     */
    public function preauthWarningDays(Transaction $transaction, $askCmi = true)
    {
        $preauthAt = $transaction->integer('preauth_at');
        if ($askCmi && $this->settings->isApiEnabled($transaction->getStoreId())) {
            try {
                $status = $this->api->request('ORDERSTATUS', $transaction);
                if ($status['TRANS_STAT'] === 'A') {
                    $preauthAt = (int) TransactionGuard::parseCmiDatetime((string) $status['AUTH_DTTM']) ?: $preauthAt;
                }
            } catch (ApiException $e) {
                // Advisory only (confirm() runs its own checks): the recorded date is used.
                $this->log->info('CMI: pre-authorization date not read from CMI: ' . $e->getMessage());
            }
        }

        return PaymentState::preauthWarningDays($preauthAt, time());
    }

    /**
     * Capture check (Complete Kit, automatic confirmation): the callback was answered
     * ACTION=POSTAUTH and the order invoiced, but CMI only captures when CMI itself received that
     * answer (it may have timed out, or gone to a copy of the result). Reads CMI's state; a
     * payment still only pre-authorized is captured through the API. The caller holds the lock.
     *
     * @return string captured | captured_now | retry | not_captured
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param bool $lastCheck
     */
    public function verifyCapture(Transaction $transaction, $lastCheck)
    {
        try {
            $status = $this->api->request('ORDERSTATUS', $transaction);
        } catch (ApiException $e) {
            $this->repository->log($transaction, Repo::LOG_WARNING, $this->t('Capture check: CMI could not be reached (%1).', $e->getMessage()));

            return $lastCheck ? 'not_captured' : 'retry';
        }
        $verified = $this->verify($transaction, $status);
        if ($verified instanceof ActionResult) {
            return $verified->code === 'verification_failed' && !$lastCheck ? 'retry' : 'not_captured';
        }
        $transStat = (string) $status['TRANS_STAT'];
        $transaction->setData('trans_stat', (string) substr($transStat, 0, 8));
        $this->repository->save($transaction);
        if (PaymentState::isCapturedTransStat($transStat) || $transStat === 'A') {
            // The right TransId does not mean the right amount: CMI must show exactly the
            // amount sent, authorized and (once captured) captured.
            $captured = PaymentState::isCapturedTransStat($transStat);
            $problem = $this->amountProblem($transaction, $status, $verified, $captured);
            if ($problem !== '') {
                $this->repository->log($transaction, Repo::LOG_ERROR, $this->t('Capture check:') . ' ' . $problem);

                return 'amount_mismatch';
            }
        }
        if (PaymentState::isCapturedTransStat($transStat)) {
            $this->repository->log($transaction, Repo::LOG_INFO, $this->t('Capture check: CMI confirms the payment is captured.'));

            return 'captured';
        }
        if ($transStat === 'A') {
            $answer = $this->call('PostAuth', $transaction);
            if (is_array($answer) && (isset($answer['Response']) ? $answer['Response'] : '') === 'Approved') {
                $transaction->addOwnIds($answer);
                $transaction->setData('trans_stat', 'C');
                $this->repository->save($transaction);
                $this->repository->log($transaction, Repo::LOG_WARNING, $this->t('Capture check: CMI had only pre-authorized the payment (the answer ACTION=POSTAUTH had not reached CMI). It was captured through the CMI API (TransId: %1).', $this->na((string) (isset($answer['TransId']) ? $answer['TransId'] : ''))));

                return 'captured_now';
            }
            if (is_array($answer)) {
                $this->rejected($transaction, $answer, $this->t('Capture check: CMI refused to capture the payment.'));
            }

            return $lastCheck ? 'not_captured' : 'retry';
        }
        if (in_array($transStat, ['', 'PN', 'NW'], true)) {
            return $lastCheck ? 'not_captured' : 'retry';
        }

        return 'not_captured';
    }

    /**
     * @throws ApiException
     * @param \CMI\Payment\Model\Transaction $transaction
     * @return mixed[]
     */
    public function queryStatus(Transaction $transaction)
    {
        return $this->api->request('ORDERSTATUS', $transaction);
    }

    // ── Bringing the order in line with CMI ──────────────────────────────────
    /**
     * Bring the order in line with CMI's state of the payment (the caller holds the lock).
     *
     * @param array|null $known ORDERSTATUS answer already fetched
     *
     * @return array{status: string, message: string}
     *                                                status: VOIDED, REFUNDED, PARTIALLY_REFUNDED, PRE_AUTHORIZED, APPROVED, DECLINED,
     *                                                PENDING_BANK, FIRST_COMMIT, REVERSAL, NOT_FOUND, FOREIGN, UNKNOWN or ERROR
     * @param \CMI\Payment\Model\Transaction $transaction
     */
    public function sync(Transaction $transaction, array $known = null)
    {
        if (!$this->settings->isApiEnabled($transaction->getStoreId())) {
            return ['status' => 'ERROR', 'message' => $this->t('The CMI API is not configured (Complete Kit with API URL, username and password).')];
        }
        try {
            $status = isset($known) ? $known : $this->api->request('ORDERSTATUS', $transaction);
        } catch (ApiException $e) {
            return ['status' => 'ERROR', 'message' => $this->t('Could not check the payment with CMI: %1', $e->getMessage())];
        }

        $verified = $this->verify($transaction, $status);
        if ($verified instanceof ActionResult) {
            if ($verified->code === 'not_found') {
                $this->repository->log($transaction, Repo::LOG_INFO, $this->t('Check CMI: no transaction found on CMI for this order (the customer did not pay).'));

                return ['status' => 'NOT_FOUND', 'message' => $this->t('No transaction found on CMI: the customer did not pay.')];
            }

            return ['status' => $verified->code === 'verification_failed' ? 'ERROR' : 'FOREIGN', 'message' => $verified->message];
        }
        $history = $verified;
        $order = $this->orders->orderOf($transaction);

        $transStat = (string) $status['TRANS_STAT'];
        $chargeType = (string) $status['CHARGE_TYPE_CD'];
        $procCode = trim((string) $status['ProcReturnCode']);
        $transId = $this->na((string) $status['TransId']);
        $authCode = $this->na((string) $status['AuthCode']);
        $transaction->setData('trans_stat', (string) substr($transStat, 0, 8));

        // Voided on CMI.
        if ($transStat === 'V') {
            $this->setPaymentState($transaction, PaymentState::VOIDED, $status);
            $message = $this->t('Check CMI: the payment is voided on CMI (TransId: %1).', $transId);
            if ($order && !$this->orders->isPaid($order) && !$this->orders->isClosed($order)) {
                $this->orders->cancel($order, $message);
            }

            return $this->synced($transaction, 'VOIDED', $message);
        }

        // Refunded (the last transaction is a Credit).
        if ($chargeType === 'C' && PaymentState::isCapturedTransStat($transStat)) {
            if (!$history) {
                $history = $this->history($transaction);
            }
            $totals = TransactionGuard::historyTotals($history);
            $recorded = $this->recordBackOfficeRefunds($transaction, $totals);
            $partial = $totals['captured'] > 0
                ? $totals['refunded'] < $totals['captured']
                : $transaction->balance()['remaining'] > 0.001;
            if ($order && !$this->orders->isPaid($order) && !$this->orders->isClosed($order)) {
                // Captured, then refunded on CMI while Magento still waited for the payment.
                $problem = $this->amountProblem($transaction, $status, $history, true);
                if ($problem !== '') {
                    return $this->amountHold($transaction, $order, $problem);
                }
                $this->orders->markCaptured($order, $transaction, $status, $this->t('Check CMI: the payment was captured on CMI (TransId: %1).', $transId));
            }
            $balance = $transaction->balance();
            if ($partial) {
                $this->setPaymentState($transaction, PaymentState::CONFIRMED, $status);
                $message = $this->t('Check CMI: the payment is partly refunded on CMI (%1 of %2 %3).', CmiProtocol::formatAmount($balance['refunded']), CmiProtocol::formatAmount($balance['total']), $transaction->text('currency_iso'));
            } else {
                $this->setPaymentState($transaction, PaymentState::REFUNDED, $status);
                $message = $this->t('Check CMI: the payment is fully refunded on CMI (TransId: %1).', $transId);
            }
            if ($order && $recorded > 0) {
                $this->orders->addComment($order, $message . ' ' . $this->t('Refunds made in the CMI back office are not refunded again from Magento: create a credit memo with Refund Offline for them.'));
            }

            return $this->synced($transaction, $partial ? 'PARTIALLY_REFUNDED' : 'REFUNDED', $message);
        }

        // Pre-authorized, waiting for confirmation.
        if ($transStat === 'A') {
            $problem = $this->amountProblem($transaction, $status, $history, false);
            if ($problem !== '') {
                return $this->amountHold($transaction, $order, $problem);
            }
            $this->setPaymentState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $status);
            $authTime = TransactionGuard::parseCmiDatetime((string) $status['AUTH_DTTM']);
            if ($authTime) {
                $transaction->setData('preauth_at', $authTime);
                $this->repository->save($transaction);
            }
            $message = $this->t('Check CMI: the payment is pre-authorized on CMI (AuthCode: %1, TransId: %2). Confirm it (Confirm in the CMI actions) to capture the funds; do not ship before.', $authCode, $transId);
            if ($order && $this->orders->isAwaiting($order)) {
                $this->orders->markPreauthorized($order, $transaction, $status, $message);
            }

            return $this->synced($transaction, 'PRE_AUTHORIZED', $message);
        }

        // Captured or settled.
        if (PaymentState::isCapturedTransStat($transStat)) {
            if (!$history) {
                $history = $this->history($transaction);
            }
            // A capture of less than the order (a partial capture in the CMI back office, a
            // payment made for another amount) never makes the order paid.
            $problem = $this->amountProblem($transaction, $status, $history, true);
            if ($problem !== '') {
                return $this->amountHold($transaction, $order, $problem);
            }
            $this->setPaymentState($transaction, PaymentState::CONFIRMED, $status);
            $this->recordBackOfficeRefunds($transaction, TransactionGuard::historyTotals($history));
            $label = $transStat === 'S' ? $this->t('settled') : $this->t('captured');
            $message = $this->t('Check CMI: the payment is %1 on CMI (AuthCode: %2, TransId: %3). The order can be shipped.', $label, $authCode, $transId);
            if ($order) {
                $this->orders->markCaptured($order, $transaction, $status, $message);
            }

            return $this->synced($transaction, 'APPROVED', $message);
        }

        // The query worked but CMI did not report the state: change nothing.
        if ($transStat === '' && ($procCode === '00' || strtolower((string) $status['Response']) === 'approved')) {
            return $this->synced($transaction, 'UNKNOWN', $this->t('Check CMI: CMI did not report the payment state. Nothing was changed; please check the CMI back office.'));
        }

        // Declined.
        if ($transStat === 'D' || ($procCode !== '' && $procCode !== '00')) {
            $message = $this->t('Check CMI: the payment was declined (ProcReturnCode: %1, %2).', $procCode, (string) $status['ErrMsg'] !== '' ? (string) $status['ErrMsg'] : $this->t('declined'));
            if (PaymentState::isAwaitingPayment($transaction->getPaymentState())) {
                $this->setPaymentState($transaction, PaymentState::FAILED, $status);
                if ($order) {
                    $this->orders->markDeclined($order, $message);
                }
            }

            return $this->synced($transaction, 'DECLINED', $message);
        }

        $transient = [
            'PN' => ['PENDING_BANK', $this->t('Check CMI: the payment waits for the bank\'s confirmation (PN).')],
            'NW' => ['FIRST_COMMIT', $this->t('Check CMI: the payment is in progress on CMI (NW).')],
            'R' => ['REVERSAL', $this->t('Check CMI: CMI reports a reversal is required (R).')],
        ];
        if (isset($transient[$transStat])) {
            return $this->synced($transaction, $transient[$transStat][0], $transient[$transStat][1]);
        }

        return $this->synced($transaction, 'UNKNOWN', $this->t('Check CMI: unexpected answer from CMI (%1).', (string) $status['Response']));
    }

    // ── Ownership and state guard ────────────────────────────────────────────

    /**
     * Read-only check that the CMI transaction behind the OrderId exists and is this order's
     * own payment, run before any PostAuth, Void, Credit and before any status sync.
     *
     * @return string[]|ActionResult the ORDERHISTORY lines read (possibly none), or why not
     */
    private function verify(Transaction $transaction, array $status)
    {
        if (TransactionGuard::isNotFound($status)) {
            return ActionResult::error($this->t('OrderId %1 was not found in the CMI back office. Nothing was sent to CMI.', $transaction->getOid()), 'not_found');
        }
        $ours = $transaction->ownershipData();
        // ORDERSTATUS only shows the last transaction (e.g. the PostAuth or a refund): our
        // identifiers may only appear in the full history.
        $history = [];
        $verdict = TransactionGuard::ownership($status, $history, $ours);
        if ($verdict === TransactionGuard::FOREIGN) {
            try {
                $history = $this->api->request('ORDERHISTORY', $transaction)['HISTORY'];
            } catch (ApiException $e) {
                return ActionResult::error($this->t('Could not verify the payment with CMI, so nothing was sent: %1', $e->getMessage()), 'verification_failed');
            }
            $verdict = TransactionGuard::ownership($status, $history, $ours);
        }
        if ($verdict !== TransactionGuard::OWNED) {
            $message = $verdict === TransactionGuard::UNVERIFIED
                ? $this->t('The CMI transaction of OrderId %1 cannot be matched to this order (no payment confirmation or amount was recorded). Nothing was sent to CMI; please manage it from the CMI back office.', $transaction->getOid())
                : $this->t('OrderId %1 exists in the CMI back office but belongs to another payment, not to this order. Nothing was sent to CMI.', $transaction->getOid());
            $this->log->warning('CMI ownership check failed for OrderId ' . $transaction->getOid());
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);

            return ActionResult::error($message, $verdict === TransactionGuard::UNVERIFIED ? 'unverified' : 'foreign');
        }
        if ($transaction->addOwnIds($status)) {
            $this->repository->save($transaction);
        }

        return $history;
    }

    /**
     * Why CMI's amounts do not show this order's payment in full ('' when they do).
     *
     * @param string[] $history ORDERHISTORY lines already read (fetched here when needed)
     * @param Transaction $transaction
     * @param mixed[] $status
     * @param bool $captured
     * @return string
     */
    private function amountProblem(Transaction $transaction, array $status, array $history, $captured)
    {
        $expected = $transaction->ownershipData()['amount_minor'];
        $verdict = TransactionGuard::amountCheck($status, $history, $expected, $captured);
        if ($verdict === TransactionGuard::AMOUNT_UNKNOWN && !$history && $expected !== null) {
            $history = $this->history($transaction);
            $verdict = TransactionGuard::amountCheck($status, $history, $expected, $captured);
        }
        if ($verdict === TransactionGuard::AMOUNT_MATCH) {
            return '';
        }
        $sent = $expected !== null ? CmiProtocol::formatAmount($expected / 100) : '?';
        $authorized = trim((string) (isset($status['ORIG_TRANS_AMT']) ? $status['ORIG_TRANS_AMT'] : ''));
        $capturedAmount = trim((string) (isset($status['CAPTURE_AMT']) ? $status['CAPTURE_AMT'] : ''));
        $show = static function ($minor) {
            return ctype_digit($minor) ? CmiProtocol::formatAmount((int) $minor / 100) : '?';
        };
        if ($verdict === TransactionGuard::AMOUNT_UNKNOWN) {
            return $this->t('CMI did not report the amount of the payment, so it cannot be checked against the order (%1 %2). Nothing was recorded or sent: check the payment in the CMI back office.', $sent, $transaction->text('currency_iso'));
        }

        return $this->t('CMI shows a payment of a different amount than the order\'s (sent: %1 %2; authorized at CMI: %3; captured: %4). The order was not recorded as paid: check the payment in the CMI back office.', $sent, $transaction->text('currency_iso'), $show($authorized), $captured ? $show($capturedAmount) : '-');
    }

    /**
     * An amount CMI shows differs from the order's: nothing changes, the order is held for the merchant.
     *
     * @param Transaction $transaction
     * @param \Magento\Sales\Model\Order|null $order
     * @param string $message
     * @return mixed[]
     */
    private function amountHold(Transaction $transaction, $order, $message)
    {
        $this->repository->log($transaction, Repo::LOG_ERROR, $message);
        if ($order) {
            $this->orders->hold($order, $message);
        }

        return ['status' => 'AMOUNT_MISMATCH', 'message' => $message];
    }

    /**
     * Verify ownership and CMI's state before an action; null when it may be sent.
     * When CMI's state differs (e.g. confirmed in the CMI back office), the payment record is
     * brought in line first, then the refusal is explained.
     * @return \CMI\Payment\Model\Service\ActionResult|null
     * @param string $action
     */
    private function guard(Transaction $transaction, $action)
    {
        $action = (string) $action;
        try {
            $status = $this->api->request('ORDERSTATUS', $transaction);
        } catch (ApiException $e) {
            return ActionResult::error($this->t('Could not verify the payment with CMI, so nothing was sent: %1', $e->getMessage()), 'verification_failed');
        }
        $verified = $this->verify($transaction, $status);
        if ($verified instanceof ActionResult) {
            return $verified;
        }
        $reason = TransactionGuard::actionBlockReason($action, (string) $status['TRANS_STAT'], (string) $status['CHARGE_TYPE_CD']);
        if ($reason === '' && $action === 'confirm') {
            // PostAuth captures what CMI authorized, and Magento then records the whole order as
            // paid: only an authorization of exactly the amount sent is confirmed.
            $problem = $this->amountProblem($transaction, $status, $verified, false);
            if ($problem !== '') {
                $this->repository->log($transaction, Repo::LOG_ERROR, $problem);

                return ActionResult::error($problem, 'amount_mismatch');
            }
        }
        if ($reason === '') {
            return null;
        }
        $messages = [
            'not_preauthorized' => $this->t('CMI shows no active pre-authorization for this order, so it cannot be confirmed or voided.'),
            'already_captured' => $this->t('This payment is already captured on CMI. Refund it instead.'),
            'not_captured' => $this->t('This payment is not captured on CMI, so it cannot be refunded. Void the pre-authorization instead.'),
            'voided' => $this->t('This payment is already voided on CMI.'),
            'unknown_state' => $this->t('CMI did not report the payment state, so nothing was sent. Please check the order in the CMI back office.'),
        ];
        $message = isset($messages[$reason]) ? $messages[$reason] : $reason;
        if ($reason !== 'unknown_state') {
            $message .= ' ' . $this->t('Click Check CMI to update the order.');
        }
        $this->repository->log($transaction, Repo::LOG_WARNING, $message);

        return ActionResult::error($message, $reason);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return string[] ORDERHISTORY lines, or none when CMI's history can't be read */
    private function history(Transaction $transaction)
    {
        try {
            return $this->api->request('ORDERHISTORY', $transaction)['HISTORY'];
        } catch (ApiException $e) {
            return [];
        }
    }

    /**
     * Total refunded on CMI (charged currency), or null when CMI's history can't be read.
     *
     * @return float|null
     */
    private function refundedOnCmi(Transaction $transaction)
    {
        $totals = TransactionGuard::historyTotals($this->history($transaction));

        return $totals['captured'] > 0 ? round($totals['refunded'] / 100, 2) : null;
    }

    /**
     * Record refunds made directly in the CMI back office, so the balance here matches CMI.
     *
     * @return float amount recorded now (charged currency)
     */
    private function recordBackOfficeRefunds(Transaction $transaction, array $totals)
    {
        if ($totals['captured'] <= 0 || !$transaction->hasKnownAmount()) {
            return 0.0;
        }
        $cmiRefunded = round(min($totals['refunded'] / 100, $transaction->number('amount_charged')), 2);
        $missing = round($cmiRefunded - $transaction->number('refunded'), 2);
        if ($missing <= 0.009) {
            return 0.0;
        }
        $transaction->setData('refunded', $cmiRefunded);
        $refundedBase = $cmiRefunded >= $transaction->number('amount_charged') - 0.009
            ? $transaction->number('amount_base')
            : round($transaction->number('refunded_base') + $missing / $transaction->number('rate_base'), 2);
        $transaction->setData('refunded_base', min($refundedBase, $transaction->number('amount_base')));
        $this->repository->save($transaction);
        $this->repository->log($transaction, Repo::LOG_INFO, $this->t('Check CMI: a refund of %1 %2 made in the CMI back office was recorded.', CmiProtocol::formatAmount($missing), $transaction->text('currency_iso')));

        return $missing;
    }

    /**
     * @return array<string, mixed>|ActionResult
     * @param string|null $total
     * @param string $type
     */
    private function call($type, Transaction $transaction, $total = null)
    {
        $type = (string) $type;
        try {
            return $this->api->request($type, $transaction, $total);
        } catch (ApiException $e) {
            $message = $this->t('The CMI API could not be reached, nothing was changed: %1', $e->getMessage());
            $this->repository->log($transaction, Repo::LOG_ERROR, $message);

            return ActionResult::error($message, 'api_error');
        }
    }

    /**
     * @param string $fallback
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    private function rejected(Transaction $transaction, array $answer, $fallback)
    {
        $fallback = (string) $fallback;
        $message = trim((string) (isset($answer['ErrMsg']) ? $answer['ErrMsg'] : '')) !== '' ? $fallback . ' ' . $answer['ErrMsg'] : $fallback;
        $this->repository->log($transaction, Repo::LOG_ERROR, $message);

        return ActionResult::error($message, 'rejected');
    }

    /**
     * @return void
     * @param string $state
     */
    private function setPaymentState(Transaction $transaction, $state, array $answer)
    {
        $state = (string) $state;
        $transaction->setPaymentState($state);
        $transaction->setLastResponse($answer);
        if ($state !== PaymentState::INITIATED) {
            $transaction->setData('next_check_at', 0);
        }
        $this->repository->save($transaction);
    }

    /**
     * @return array{status: string, message: string}
     * @param string $status
     * @param string $message
     */
    private function synced(Transaction $transaction, $status, $message)
    {
        $status = (string) $status;
        $message = (string) $message;
        $this->repository->save($transaction);
        $this->repository->log($transaction, Repo::LOG_INFO, $message);

        return ['status' => $status, 'message' => $message];
    }

    /**
     * @return \CMI\Payment\Model\Service\ActionResult
     */
    private function locked(Transaction $transaction, callable $operation)
    {
        if (!$this->settings->isApiEnabled($transaction->getStoreId())) {
            return ActionResult::error($this->t('The CMI API is not configured (Complete Kit with API URL, username and password).'), 'not_configured');
        }
        if (!$this->repository->acquireLock($transaction)) {
            return ActionResult::error($this->t('Another operation is in progress on this payment. Please try again in a moment.'), 'in_progress');
        }
        try {
            $fresh = $this->repository->refresh($transaction);
            $transaction->setData($fresh->getData());

            return $operation();
        } finally {
            $this->repository->releaseLock($transaction);
        }
    }

    /**
     * @param string $value
     * @return string
     */
    private function na($value)
    {
        $value = (string) $value;
        $value = trim($value);

        return $value !== '' ? $value : $this->t('n/a');
    }

    /**
     * @param mixed ...$arguments
     * @param string $text
     * @return string
     */
    private function t($text, ...$arguments)
    {
        $text = (string) $text;
        return (string) call_user_func_array('__', array_merge([$text], $arguments));
    }
}
