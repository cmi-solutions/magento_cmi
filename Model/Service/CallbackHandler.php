<?php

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
 * customer's browser (okUrl / failUrl). Both are signed with the store key, so both update the
 * payment: CMI's server callback normally arrives first, and the customer's return records the
 * result when it did not reach the shop (a shop CMI cannot call, a network failure).
 *
 * CMI only captures a payment when its callback is answered ACTION=POSTAUTH. An approval that
 * comes only through the customer's return is therefore still a pre-authorization at CMI: in
 * automatic confirmation it is captured through the CMI API (Complete Kit), otherwise it is
 * recorded as pre-authorized, to confirm.
 */
class CallbackHandler
{
    /** Answers CMI understands. */
    const ANSWER_POSTAUTH = 'ACTION=POSTAUTH';
    const ANSWER_APPROVED = 'APPROVED';
    const ANSWER_FAILURE = 'FAILURE';

    /** @var Settings */
    private $settings;
    /** @var Repo */
    private $repository;
    /** @var OrderUpdater */
    private $orders;
    /** @var LegacyTransactions */
    private $legacy;
    /** @var TransactionManager */
    private $manager;
    /** @var Log */
    private $log;

    public function __construct(Settings $settings, Repo $repository, OrderUpdater $orders, LegacyTransactions $legacy, TransactionManager $manager, Log $log)
    {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->legacy = $legacy;
        $this->manager = $manager;
        $this->log = $log;
    }

    /**
     * @param array<string, mixed> $fields the POST fields CMI sent
     * @param bool $isServer server callback (true) or browser return (false)
     *
     * @return array{transaction: Transaction|null, order: Order|null, answer: string, valid: bool}
     */
    public function handle(array $fields, $isServer)
    {
        $fields = array_filter($fields, 'is_scalar');
        $refused = ['transaction' => null, 'order' => null, 'answer' => self::ANSWER_FAILURE, 'valid' => false];
        // Only the values the signature covers are used (HTML-decoded): a value rewritten with
        // entities keeps its signature, so its raw form must never select or change anything.
        $signed = CmiProtocol::signedValues($fields);
        $oid = (string) (isset($signed['oid']) ? $signed['oid'] : (isset($signed['ReturnOid']) ? $signed['ReturnOid'] : ''));
        if (!CmiProtocol::isWellFormedOid($oid)) {
            $this->log->warning(sprintf('CMI %s rejected: malformed OrderId.', $isServer ? 'callback' : 'browser return'));

            return $refused;
        }
        $transaction = $this->repository->findByOid($oid);
        $order = $transaction ? $this->orders->orderOf($transaction) : $this->legacy->findOrder($oid);
        $storeId = $transaction ? $transaction->getStoreId() : ($order ? (int) $order->getStoreId() : null);

        // The signature is checked with the store key of the order's own website.
        if ($order === null || !CmiProtocol::isValidCallback($fields, $this->settings->storeKey($storeId))) {
            $this->log->warning(sprintf('CMI %s rejected: %s (OrderId %s).', $isServer ? 'callback' : 'browser return', $order === null ? 'unknown OrderId' : 'invalid signature', $oid));

            return $refused;
        }
        if (!$isServer && !$transaction) {
            // A payment started with version 1.x: its result is recorded by CMI's callback only.
            return ['transaction' => null, 'order' => $order, 'answer' => self::ANSWER_APPROVED, 'valid' => true];
        }
        if (!$transaction) {
            // A payment started with version 1.x just before the update.
            $transaction = $this->legacy->forOrder($order, true);
            if (!$transaction || $transaction->getOid() !== $oid) {
                // The order was sent again since, under its new OrderId: this old one is not its payment.
                return $refused;
            }
        }

        // A repeated callback, the customer's return or a merchant action may be running: process
        // them one at a time.
        $locked = $this->repository->acquireLockWaiting($transaction, 15);
        if (!$locked) {
            $this->log->warning(sprintf('CMI %s processed while the payment was held by another request: OrderId %s', $isServer ? 'callback' : 'browser return', $oid));
        }
        try {
            $transaction = $this->repository->refresh($transaction);
            $order = $this->orders->orderOf($transaction) !== null ? $this->orders->orderOf($transaction) : $order;
            $answer = $isServer ? $this->process($transaction, $order, $signed) : $this->processReturn($transaction, $order, $signed);
        } finally {
            if ($locked) {
                $this->repository->releaseLock($transaction);
            }
        }

        return ['transaction' => $transaction, 'order' => $order, 'answer' => $answer, 'valid' => true];
    }

    /**
     * The customer's return (okUrl / failUrl): records the result when CMI's callback has not
     * done it. Never changes a payment already recorded.
     *
     * @return string
     */
    private function processReturn(Transaction $transaction, Order $order, array $fields)
    {
        $approved = (string) (isset($fields['ProcReturnCode']) ? $fields['ProcReturnCode'] : '') === '00';
        $current = $transaction->getPaymentState();
        if (!PaymentState::isAwaitingPayment($current) || (!$approved && $current === PaymentState::FAILED)) {
            return self::ANSWER_APPROVED;
        }
        if (!$approved) {
            $code = (string) (isset($fields['ProcReturnCode']) ? $fields['ProcReturnCode'] : '');
            $message = $this->t('Payment declined on CMI\'s page (%1, ProcReturnCode %2).', trim((string) (isset($fields['ErrMsg']) ? $fields['ErrMsg'] : '')) !== '' ? (string) $fields['ErrMsg'] : $this->t('declined'), $code !== '' ? $code : '-');
            $this->orders->markDeclined($order, $message);
            $this->setState($transaction, PaymentState::FAILED, $fields);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);

            return self::ANSWER_APPROVED;
        }
        $refusal = $this->amountRefusal($transaction, $fields);
        if ($refusal !== '') {
            $this->repository->log($transaction, Repo::LOG_ERROR, $refusal);

            return self::ANSWER_FAILURE;
        }
        $transaction->addOwnIds($fields);
        $this->repository->save($transaction);
        $transId = (string) (isset($fields['TransId']) ? $fields['TransId'] : '');
        $storeId = $transaction->getStoreId();
        if ($this->orders->isClosed($order)) {
            $transaction->setData('preauth_at', time());
            $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
            $message = $this->t('CMI approved a payment for this order after it was cancelled. It was not captured: void it with Void in the CMI actions of the order, or in the CMI back office (TransId: %1).', $transId);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);
            $this->orders->addComment($order, $message);

            return self::ANSWER_APPROVED;
        }

        if ($this->settings->confirmationMode($storeId) === Settings::MODE_AUTOMATIC && $this->settings->isApiEnabled($storeId)) {
            // CMI did not receive ACTION=POSTAUTH: capture through the API (after checking, read-only,
            // that the payment is this order's and still only pre-authorized).
            $capture = $this->manager->verifyCapture($transaction, true);
            $transaction = $this->repository->refresh($transaction);
            if (in_array($capture, ['captured', 'captured_now'], true)) {
                $message = $this->t('Payment approved on CMI (TransId: %1). CMI\'s server callback did not reach the shop, so the result came with the customer\'s return; the payment was captured through the CMI API.', $transId);
                $this->orders->markCaptured($order, $transaction, $fields, $message);
                $this->setState($transaction, PaymentState::CONFIRMED, $fields);
                $this->repository->log($transaction, Repo::LOG_INFO, $message);

                return self::ANSWER_APPROVED;
            }
            $message = $this->t('Payment approved on CMI (TransId: %1), but CMI\'s server callback did not reach the shop and the capture through the CMI API failed: the payment is only pre-authorized. Confirm it (Confirm in the CMI actions) to capture the funds.', $transId);
        } elseif ($this->settings->confirmationMode($storeId) === Settings::MODE_AUTOMATIC) {
            $message = $this->t('Payment approved on CMI (TransId: %1), but CMI\'s server callback did not reach the shop, so CMI did not capture it: it is only pre-authorized. Capture it in the CMI back office, then invoice the order with Capture Offline.', $transId);
        } else {
            $message = $this->t('Payment pre-authorized on CMI (TransId: %1). Confirm it (Confirm in the CMI actions) to capture the funds.', $transId);
        }
        $this->orders->markPreauthorized($order, $transaction, $fields, $message);
        $transaction->setData('preauth_at', time());
        $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
        $this->repository->log($transaction, Repo::LOG_INFO, $message);

        return self::ANSWER_APPROVED;
    }

    /**
     * Why an approval does not match the payment sent ('' when it does). Signed by CMI, so it should never happen.
     *
     * @return string
     */
    private function amountRefusal(Transaction $transaction, array $fields)
    {
        $currency = trim((string) (isset($fields['currency']) ? $fields['currency'] : ''));
        if ($currency !== $transaction->text('currency_num')) {
            return $this->t('CMI callback: CMI approved the payment in currency %1, not in the currency sent (%2). The payment was not accepted; check it in the CMI back office.', $currency !== '' ? $currency : '?', $transaction->text('currency_num'));
        }
        $amount = round((float) str_replace(',', '.', (string) (isset($fields['amount']) ? $fields['amount'] : '0')), 2);
        if (!CmiProtocol::amountMatches($amount, $transaction->number('amount_charged'), $transaction->isLegacy())) {
            return $this->t('CMI callback: the amount approved by CMI (%1) is not the amount sent (%2). The payment was not accepted; check it in the CMI back office.', CmiProtocol::formatAmount($amount), CmiProtocol::formatAmount($transaction->number('amount_charged')));
        }

        return '';
    }

    /**
     * @return string
     */
    private function process(Transaction $transaction, Order $order, array $fields)
    {
        $approved = (string) (isset($fields['ProcReturnCode']) ? $fields['ProcReturnCode'] : '') === '00';
        $current = $transaction->getPaymentState();
        $code = (string) (isset($fields['ProcReturnCode']) ? $fields['ProcReturnCode'] : '');
        $transId = (string) (isset($fields['TransId']) ? $fields['TransId'] : '');

        $automatic = $this->settings->confirmationMode($transaction->getStoreId()) === Settings::MODE_AUTOMATIC;
        if ($current === PaymentState::CONFIRMED || ($this->orders->isPaid($order) && $current !== PaymentState::PRE_CONFIRMATION_REQUIRED)) {
            // Already recorded as captured, possibly from another copy of CMI's result (the
            // customer's browser receives the same signed fields). CMI only captures when CMI
            // itself receives ACTION=POSTAUTH: repeat it until CMI is known to have captured.
            return $approved && $automatic && $current === PaymentState::CONFIRMED && !$this->captureVerified($transaction)
                ? self::ANSWER_POSTAUTH
                : self::ANSWER_APPROVED;
        }
        if (!PaymentState::acceptsCallback($current, $approved)) {
            // Late or repeated message (e.g. an earlier declined attempt): never downgrade the payment.
            $this->repository->log($transaction, Repo::LOG_INFO, $this->t('CMI callback ignored: it reports %1 (ProcReturnCode %2) but the payment is already %3.', $approved ? $this->t('an approval') : $this->t('a failure'), $code, $current));

            return self::ANSWER_APPROVED;
        }

        if (!$approved) {
            $message = $this->t('CMI callback: payment declined (%1, ProcReturnCode %2).', trim((string) (isset($fields['ErrMsg']) ? $fields['ErrMsg'] : '')) !== '' ? (string) $fields['ErrMsg'] : $this->t('declined'), $code);
            $this->orders->markDeclined($order, $message);
            $this->setState($transaction, PaymentState::FAILED, $fields);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);

            return self::ANSWER_APPROVED;
        }

        // Signed by CMI, so this should never happen: don't let CMI capture it.
        $refusal = $this->amountRefusal($transaction, $fields);
        if ($refusal !== '') {
            $this->repository->log($transaction, Repo::LOG_ERROR, $refusal);

            return self::ANSWER_FAILURE;
        }
        $transaction->addOwnIds($fields);

        if ($this->orders->isClosed($order)) {
            // The order was cancelled meanwhile (by the customer's Cancel, the merchant or
            // Magento's clean-up of unpaid orders): the payment is kept pre-authorized, never
            // captured, so the merchant can void it.
            $transaction->setData('preauth_at', time());
            $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
            $message = $this->t('CMI approved a payment for this order after it was cancelled. It was not captured: void it with Void in the CMI actions of the order, or in the CMI back office (TransId: %1).', $transId);
            $this->repository->log($transaction, Repo::LOG_WARNING, $message);
            $this->orders->addComment($order, $message);
            $this->log->warning('CMI: payment approved for the cancelled order ' . $order->getIncrementId());

            return self::ANSWER_APPROVED;
        }

        // Automatic confirmation: CMI captures the payment itself on the answer ACTION=POSTAUTH.
        if ($automatic) {
            $message = $this->t('CMI callback: payment approved and captured (TransId: %1).', $transId);
            $this->orders->markCaptured($order, $transaction, $fields, $message);
            $this->setState($transaction, PaymentState::CONFIRMED, $fields);
            if ($this->settings->isApiEnabled($transaction->getStoreId())) {
                // Complete Kit: check in a few minutes that CMI really captured it (the answer
                // may not have reached CMI, or may have gone to a copy of the result).
                $transaction->setData('trans_stat', '');
                $transaction->setData('pending_checks', 0);
                $transaction->setData('next_check_at', time() + PaymentState::CAPTURE_CHECK_DELAY);
                $this->repository->save($transaction);
            }
            $this->repository->log($transaction, Repo::LOG_INFO, $message);

            return self::ANSWER_POSTAUTH;
        }

        // Manual confirmation: the payment stays pre-authorized until the merchant confirms it.
        $message = $this->t('CMI callback: payment pre-authorized (TransId: %1). Confirm it (Confirm in the CMI actions) to capture the funds.', $transId);
        $this->orders->markPreauthorized($order, $transaction, $fields, $message);
        $transaction->setData('preauth_at', time());
        $this->setState($transaction, PaymentState::PRE_CONFIRMATION_REQUIRED, $fields);
        $this->repository->log($transaction, Repo::LOG_INFO, $message);

        return self::ANSWER_APPROVED;
    }

    /**
     * Whether CMI's own records show the payment captured (Check CMI or the capture check).
     *
     * @return bool
     */
    private function captureVerified(Transaction $transaction)
    {
        return PaymentState::isCapturedTransStat($transaction->text('trans_stat'));
    }

    /**
     * @return void
     * @param string $state
     */
    private function setState(Transaction $transaction, $state, array $fields)
    {
        $state = (string) $state;
        $transaction->setPaymentState($state);
        $transaction->setLastResponse($fields);
        $transaction->setData('next_check_at', 0);
        $this->repository->save($transaction);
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
