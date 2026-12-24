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
 * customer's browser (okUrl / failUrl). CMI's server callback normally arrives first, and the
 * customer's return records the result when it did not reach the shop (a shop CMI cannot call,
 * a network failure).
 *
 * CMI's signature ("ver3") covers the values of the fields in the order of their names, not the
 * names, with the same key as the shop's own payment form. A valid signature therefore does not
 * prove that a message is CMI's result, nor what its fields mean: the shop's form, or another
 * CMI result, can be renamed field by field and keep its signature. So a result is accepted only
 * when it is CMI's answer to a payment form the shop issued (CmiProtocol::bindingError()): the
 * form's random nonce (in shopurl), OrderId, amount, currency, merchant id and return addresses
 * all come back, each once and under its own name, and its signature is not the form's own.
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
    /** Not one of CMI's answers: the result was not processed (payment busy), CMI may send it again. */
    const ANSWER_RETRY = 'RETRY';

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
     * @param bool $isServer received on the server callback address (true) or the browser return (false)
     *
     * @return array{transaction: Transaction|null, order: Order|null, answer: string, valid: bool, status: int, outcome: string}
     *         outcome: 'approved' / 'declined' when CMI's authenticated result says so, else ''
     */
    public function handle(array $fields, $isServer)
    {
        $fields = array_filter($fields, 'is_scalar');
        $refused = ['transaction' => null, 'order' => null, 'answer' => self::ANSWER_FAILURE, 'valid' => false, 'status' => 400, 'outcome' => ''];
        $source = $isServer ? 'callback' : 'browser return';
        // Only the values the signature covers are used (HTML-decoded): a value rewritten with
        // entities keeps its signature, so its raw form must never select or change anything.
        $signed = CmiProtocol::signedValues($fields);
        $oid = CmiProtocol::single($signed, 'oid');
        if ($oid === null) {
            $oid = CmiProtocol::single($signed, 'ReturnOid');
        }
        $oid = (string) $oid;
        if (!CmiProtocol::isWellFormedOid($oid)) {
            $this->log->warning(sprintf('CMI %s rejected: malformed or repeated OrderId.', $source));

            return $refused;
        }
        $transaction = $this->repository->findByOid($oid);
        $order = $transaction ? $this->orders->orderOf($transaction) : $this->legacy->findOrder($oid);
        $storeId = $transaction ? $transaction->getStoreId() : ($order ? (int) $order->getStoreId() : null);

        // The signature is checked with the store key of the order's own website.
        if ($order === null || !CmiProtocol::isValidCallback($fields, $this->settings->storeKey($storeId))) {
            $this->log->warning(sprintf('CMI %s rejected: %s (OrderId %s).', $source, $order === null ? 'unknown OrderId' : 'invalid signature', $oid));

            return $refused;
        }
        // The shop's own payment form, sent back (renamed or not): same values, same signature.
        if ($this->repository->isIssuedRequestHash(trim((string) CmiProtocol::single($fields, 'hash')))) {
            $this->log->warning(sprintf('CMI %s rejected: it is the shop\'s own payment form, not CMI\'s result (OrderId %s).', $source, $oid));

            return $refused;
        }
        if (!$transaction) {
            // A payment started with version 1.x just before the update.
            $transaction = $this->legacy->forOrder($order, true);
            if (!$transaction || $transaction->getOid() !== $oid) {
                // The order was sent again since, under its new OrderId: this old one is not its payment.
                return $refused;
            }
        }

        // Which form of this payment the result answers (the nonce CMI sends back in shopurl).
        $form = $this->repository->findForm($transaction, self::nonceOf((string) CmiProtocol::single($signed, 'shopurl')));
        if ($form === null && $this->repository->hasForms($transaction)) {
            $this->log->warning(sprintf('CMI %s rejected: it answers none of the payment forms of OrderId %s.', $source, $oid));

            return $refused;
        }
        if ($form !== null) {
            $error = CmiProtocol::bindingError($signed, $form['expected']);
            if ($error !== '') {
                $this->log->warning(sprintf('CMI %s rejected: not CMI\'s answer to the payment form of OrderId %s (%s).', $source, $oid, $error));

                return $refused;
            }
        }
        // CMI's own server callback says so (callbackCall, under the signature). The copy the
        // customer's browser brings back does not: posted to the callback address, it is
        // handled as a browser return, and never makes the shop answer ACTION=POSTAUTH (that
        // answer would go to whoever posted it, not to CMI, and CMI would not capture).
        $fromCmi = $isServer && strcasecmp(trim((string) CmiProtocol::single($signed, 'callbackCall')), 'true') === 0;
        $approval = $form !== null && CmiProtocol::isApproval($signed);
        $outcome = $form === null ? '' : ($approval ? 'approved' : (self::isDecline($signed) ? 'declined' : ''));

        // A repeated callback, the customer's return, a merchant action or the cron may be running:
        // process them one at a time. When the payment stays busy nothing is decided: CMI's
        // callback gets no answer it acts on (and the result still comes with the customer's
        // return, the automatic checks or Check CMI).
        if (!$this->repository->acquireLockWaiting($transaction, $isServer ? 15 : 5)) {
            $this->log->warning(sprintf('CMI %s not processed: the payment of OrderId %s is held by another operation.', $source, $oid));

            return ['transaction' => $transaction, 'order' => $order, 'answer' => self::ANSWER_RETRY, 'valid' => true, 'status' => 503, 'outcome' => $outcome];
        }
        try {
            $transaction = $this->repository->refresh($transaction);
            $order = $this->orders->orderOf($transaction) ?: $order;
            if ($form === null) {
                $answer = $this->processUnbound($transaction, $order, $isServer);
            } else {
                $answer = $this->processBound($transaction, $order, $signed, $form, $approval, $fromCmi);
            }
        } finally {
            $this->repository->releaseLock($transaction);
        }

        return ['transaction' => $transaction, 'order' => $order, 'answer' => $answer, 'valid' => true, 'status' => 200, 'outcome' => $outcome];
    }

    /**
     * The nonce of the payment form, from the shopurl CMI sends back.
     *
     * @param string $shopUrl
     * @return string
     */
    public static function nonceOf($shopUrl)
    {
        $query = (string) parse_url(trim($shopUrl), PHP_URL_QUERY);
        parse_str($query, $parameters);

        return isset($parameters['n']) && is_string($parameters['n']) ? $parameters['n'] : '';
    }

    /**
     * A decline as CMI writes it: a ProcReturnCode other than 00 and a Response, each once.
     *
     * @param mixed[] $signed
     * @return bool
     */
    private static function isDecline(array $signed)
    {
        $code = trim((string) CmiProtocol::single($signed, 'ProcReturnCode'));

        return $code !== '' && $code !== '00' && trim((string) CmiProtocol::single($signed, 'Response')) !== '';
    }

    /**
     * A result bound to one of the payment's forms: CMI's own answer to it.
     *
     * @param array{attempt_id: int, attempt_no: int, expected: array<string, string>, trans_id: string} $form
     * @param Transaction $transaction
     * @param Order $order
     * @param mixed[] $signed
     * @param mixed[] $form
     * @param bool $approval
     * @param bool $fromCmi
     * @return string
     */
    private function processBound(Transaction $transaction, Order $order, array $signed, array $form, $approval, $fromCmi)
    {
        $transId = trim((string) CmiProtocol::single($signed, 'TransId'));
        if (!$approval && !self::isDecline($signed)) {
            $this->repository->log($transaction, Repo::LOG_ERROR, $this->t('CMI result ignored: it is neither an approval (ProcReturnCode 00, Response Approved and TransId) nor a decline. Check the payment in the CMI back office.'));

            return self::ANSWER_FAILURE;
        }
        if (!$approval && $form['attempt_no'] < $transaction->integer('attempt_no')) {
            // The decline of an earlier attempt: the customer is paying again, it changes nothing.
            $this->repository->log($transaction, Repo::LOG_INFO, $this->t('CMI result of an earlier payment attempt ignored: it reports a decline, and a new attempt was started since.'));

            return self::ANSWER_APPROVED;
        }
        if ($approval) {
            if (($form['trans_id'] !== '' && $form['trans_id'] !== $transId) || $this->repository->isTransIdUsedElsewhere($transId, $transaction)) {
                $this->repository->log($transaction, Repo::LOG_ERROR, $this->t('CMI result refused: its TransId (%1) was already accepted for another payment.', $transId));

                return self::ANSWER_FAILURE;
            }
            // The form's own amount came back (bindingError()); it must also be what this order
            // charges now (an earlier attempt may have charged another converted amount).
            $refusal = $this->amountRefusal($transaction, $signed);
            if ($refusal !== '') {
                $this->repository->log($transaction, Repo::LOG_ERROR, $refusal);

                return self::ANSWER_FAILURE;
            }
            $this->repository->markFormApproved($form['attempt_id'], $transId);
        }

        return $fromCmi ? $this->process($transaction, $order, $signed, $approval) : $this->processReturn($transaction, $order, $signed, $approval);
    }

    /**
     * A signed result of a payment started before this version: it cannot be bound to a form, so
     * nothing it says is taken as proof. The Complete Kit reads the payment's state at CMI
     * instead; the Standard Kit leaves the order to the merchant.
     *
     * @param Transaction $transaction
     * @param Order $order
     * @param bool $isServer
     * @return string
     */
    private function processUnbound(Transaction $transaction, Order $order, $isServer)
    {
        if (!PaymentState::isAwaitingPayment($transaction->getPaymentState())) {
            return self::ANSWER_APPROVED;
        }
        if ($this->settings->isApiEnabled($transaction->getStoreId())) {
            $result = $this->manager->sync($transaction);
            $this->repository->log($transaction, Repo::LOG_INFO, $this->t('CMI result of a payment started before the module update: the payment was read from CMI instead (%1).', (string) $result['status']));

            return self::ANSWER_APPROVED;
        }
        $message = $this->t('A CMI result arrived for a payment started before the module update. It cannot be authenticated, so the order was not changed: check the payment in the CMI back office, then update the order (invoice it with Capture Offline once captured, or cancel it).');
        $this->repository->log($transaction, Repo::LOG_WARNING, $message);
        if ($isServer) {
            $this->orders->addComment($order, $message);
        }

        return self::ANSWER_APPROVED;
    }

    /**
     * The customer's return (okUrl / failUrl): records the result when CMI's callback has not
     * done it. Never changes a payment already recorded.
     *
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param \Magento\Sales\Model\Order $order
     * @param mixed[] $fields
     * @param bool $approved
     * @return string
     */
    private function processReturn(Transaction $transaction, Order $order, array $fields, $approved)
    {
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
            if ($capture === 'amount_mismatch') {
                // CMI's records show another amount than the result: nothing is recorded.
                $message = $this->t('Payment approved on CMI (TransId: %1), but CMI\'s records show a different amount than the order\'s: the order was not updated. Check the payment in the CMI back office.', $transId);
                $this->repository->log($transaction, Repo::LOG_ERROR, $message);
                $this->orders->addComment($order, $message);

                return self::ANSWER_FAILURE;
            }
            if (in_array($capture, ['captured', 'captured_now'], true)) {
                $message = $this->t('Payment approved on CMI (TransId: %1). The result came with the customer\'s return, before CMI\'s server callback; the payment was captured through the CMI API.', $transId);
                $this->orders->markCaptured($order, $transaction, $fields, $message);
                $this->setState($transaction, PaymentState::CONFIRMED, $fields);
                $this->repository->log($transaction, Repo::LOG_INFO, $message);

                return self::ANSWER_APPROVED;
            }
            $message = $this->t('Payment approved on CMI (TransId: %1), but CMI\'s server callback has not reached the shop yet and the capture through the CMI API failed: the payment is only pre-authorized for now. If CMI\'s callback arrives, the order is updated by itself; otherwise confirm it (Confirm in the CMI actions) to capture the funds.', $transId);
        } elseif ($this->settings->confirmationMode($storeId) === Settings::MODE_AUTOMATIC) {
            $message = $this->t('Payment approved on CMI (TransId: %1). CMI\'s server callback has not reached the shop yet, so CMI has not captured the payment: it is only pre-authorized for now. If CMI\'s callback arrives, the order is invoiced by itself; otherwise capture the payment in the CMI back office (or retry CMI\'s callback from there), then invoice the order with Capture Offline.', $transId);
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
        $amount = trim((string) (isset($fields['amount']) ? $fields['amount'] : ''));
        if (!CmiProtocol::sameAmount($amount, CmiProtocol::formatAmount($transaction->number('amount_charged')))) {
            return $this->t('CMI callback: the amount approved by CMI (%1) is not the amount sent (%2). The payment was not accepted; check it in the CMI back office.', $amount !== '' ? $amount : '?', CmiProtocol::formatAmount($transaction->number('amount_charged')));
        }

        return '';
    }

    /**
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param \Magento\Sales\Model\Order $order
     * @param mixed[] $fields
     * @param bool $approved
     * @return string
     */
    private function process(Transaction $transaction, Order $order, array $fields, $approved)
    {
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
