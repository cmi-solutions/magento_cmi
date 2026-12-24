<?php

/**
 * Security regression scenarios: each one builds what a customer of the shop can obtain (their
 * own signed payment form, their own signed CMI results) and tries to make an order look paid
 * with it. Against this bench only: real orders of a local Magento, the mock CMI.
 *
 * Every check states the SAFE behaviour: on a vulnerable module it fails, and its detail shows
 * what happened instead. Run inside a shop container, as www-data:
 *   php /cmi-tests/security.php [scenario ...]
 */
$source = (string) file_get_contents(__DIR__ . '/harness.php');
$library = sys_get_temp_dir() . '/cmi-harness-lib.php';
file_put_contents($library, str_replace("__DIR__ . '/", "'" . __DIR__ . "/", substr($source, 0, (int) strpos($source, '// ── Scenarios'))));
require $library;
require_once __DIR__ . '/mock/signature.php';

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\PaymentRequest;
use CMI\Payment\Model\Service\PendingChecker;
use CMI\Payment\Model\TransactionRepository;
use Magento\Sales\Model\Order;

/**
 * Field names as PHP receives them in $_POST: "." and " " become "_".
 *
 * @param mixed[] $fields
 * @return mixed[]
 */
function asReceived(array $fields)
{
    $received = [];
    foreach ($fields as $name => $value) {
        $received[strtr((string) $name, ['.' => '_', ' ' => '_'])] = (string) $value;
    }

    return $received;
}

/**
 * Rename the fields of a signed CMI message without touching its signature. CMI's "ver3"
 * signature covers the values in the order of the names, never the names themselves, so any
 * renaming that keeps that order keeps the signature valid.
 *
 * @param array<string, string> $wanted name => value: each wanted name takes the first field
 *                                      with that value after the previous wanted one
 *
 * @return array<string, string> the renamed message, [] when the values are not in that order
 * @param mixed[] $fields
 * @param mixed[] $wanted
 */
function relabel(array $fields, array $wanted)
{
    $fields = asReceived($fields);
    $kept = [];
    foreach ($fields as $name => $value) {
        if (in_array(strtolower($name), ['hash', 'encoding'], true)) {
            $kept[$name] = $value;
            unset($fields[$name]);
        }
    }
    $names = array_keys($fields);
    usort($names, 'strnatcasecmp');
    $targets = array_keys($wanted);
    usort($targets, 'strnatcasecmp');
    $anchors = [];
    $from = 0;
    foreach ($targets as $target) {
        $found = null;
        for ($i = $from, $count = count($names); $i < $count; ++$i) {
            if ($fields[$names[$i]] === (string) $wanted[$target]) {
                $found = $i;
                break;
            }
        }
        if ($found === null) {
            return [];
        }
        $anchors[$found] = $target;
        $from = $found + 1;
    }
    ksort($anchors);
    $taken = array_map('strtolower', $targets);
    $renamed = [];
    $last = '';
    $counter = 0;
    foreach ($names as $i => $name) {
        if (isset($anchors[$i])) {
            $new = $anchors[$i];
        } else {
            $next = null;
            foreach ($anchors as $j => $target) {
                if ($j > $i) {
                    $next = $target;
                    break;
                }
            }
            $new = $name;
            $fits = static function ($candidate) use ($last, $next, &$taken) {
                return !in_array(strtolower($candidate), $taken, true)
                    && ($last === '' || strnatcasecmp($last, $candidate) < 0)
                    && ($next === null || strnatcasecmp($candidate, $next) < 0);
            };
            while (!$fits($new)) {
                $new = $last . '0' . sprintf('%06d', ++$counter);
            }
        }
        $taken[] = strtolower($new);
        $renamed[$new] = $fields[$name];
        $last = $new;
    }

    return $renamed + $kept;
}

/**
 * Whether a renamed message still carries a valid ver3 signature (the spec's own code, not the module's).
 *
 * @param mixed[] $fields
 * @return bool
 */
function stillSigned(array $fields)
{
    $hash = '';
    foreach ($fields as $name => $value) {
        if (strtolower((string) $name) === 'hash') {
            $hash = (string) $value;
        }
    }

    return $hash !== '' && hash_equals(cmi_ver3_hash($fields, STORE_KEY), $hash);
}

/**
 * The order as a customer and the merchant would see it.
 *
 * @param Order $order
 * @return string
 */
function describeOrder(Order $order)
{
    $t = transaction($order);

    return sprintf(
        'state %s, status %s, paid %.2f, invoices %d, payment %s, e-mail %s',
        $order->getState(),
        $order->getStatus(),
        (float) $order->getTotalPaid(),
        $order->getInvoiceCollection()->count(),
        $t ? $t->getPaymentState() : '-',
        $order->getSendEmail() !== null ? 'sent' : 'not sent'
    );
}

/**
 * Whether the order still waits for its payment, untouched by a forged message.
 *
 * @param Order $order
 * @return bool
 */
function untouched(Order $order)
{
    $t = transaction($order);

    return $order->getState() === Order::STATE_PENDING_PAYMENT
        && (float) $order->getTotalPaid() === 0.0
        && $order->getInvoiceCollection()->count() === 0
        && $t !== null && PaymentState::isAwaitingPayment($t->getPaymentState())
        && $order->getSendEmail() === null;
}

/**
 * A known gap: a check that can only pass once CMI changes its gateway. Reported as GAP while the
 * gap reproduces (the run still passes); counted as a failure if it stops reproducing, so that
 * the reports are updated.
 *
 * @param string $label
 * @param bool $gapShown
 * @param string $detail
 * @return void
 */
function knownGap($label, $gapShown, $detail = '')
{
    global $results;
    if ($gapShown) {
        $results['known'][] = $label;
        echo "  GAP  $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
    } else {
        $results['failed'][] = $label;
        echo "  FAIL $label -- the known gap no longer reproduces: update the reports" . ($detail !== '' ? " -- $detail" : '') . "\n";
    }
}

/**
 * Post a message to one of the module's result addresses.
 *
 * @param string $endpoint
 * @param mixed[] $fields
 * @return mixed[]
 */
function postResult($endpoint, array $fields)
{
    $paths = ['callback' => '/cmi/payment/callback', 'return' => '/cmi/payment/return', 'notify' => '/cmiecom/index/notify'];

    return shop('POST', baseUrl() . $paths[$endpoint], $fields);
}

/**
 * The form key printed in a page of the shop.
 *
 * @param string $html
 * @return string
 */
function formKeyOf($html)
{
    return preg_match('/name="form_key" (?:type="hidden" )?value="([^"]+)"/', $html, $key) ? html_entity_decode($key[1], ENT_QUOTES) : '';
}

/**
 * Run with these settings, then put the bench's defaults back.
 *
 * @param string $kit
 * @param string $mode
 * @param callable $run
 * @return void
 */
function withSettings($kit, $mode, callable $run)
{
    setting('kit', $kit);
    setting('confirmation_mode', $mode);
    try {
        $run();
    } finally {
        setting('kit', 'complete');
        setting('confirmation_mode', 'automatic');
    }
}

const CONFIGURATIONS = [['standard', 'automatic'], ['standard', 'manual'], ['complete', 'automatic'], ['complete', 'manual']];

// ── Scenarios ───────────────────────────────────────────────────────────────

$scenarios = [];

/*
 * The signed payment form the shop gives the customer's browser, renamed into an approved CMI
 * result, never sent to CMI. The customer's phone number "00" becomes ProcReturnCode.
 */
$scenarios['forged-form'] = static function () {
    foreach (CONFIGURATIONS as list($kit, $mode)) {
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            foreach (['callback', 'return', 'notify'] as $endpoint) {
                $order = placeOrder(['telephone' => '00']);
                $form = get(PaymentRequest::class)->formFields(transaction($order), $order);
                $forged = relabel($form, ['amount' => $form['amount'], 'currency' => $form['currency'], 'oid' => $form['oid'], 'ProcReturnCode' => '00']);
                check("forged-form: the form renamed keeps a valid signature ($kit/$mode/$endpoint)", $forged !== [] && stillSigned($forged));
                $answer = postResult($endpoint, $forged);
                $order = order((int) $order->getId());
                check("forged-form: approval forged from the payment form refused at /$endpoint ($kit/$mode)", untouched($order), $answer['status'] . ' ' . substr($answer['body'], 0, 40) . ' -> ' . describeOrder($order));
            }
        });
    }
};

/*
 * The testing team's variant (2026-12-24): no phone needed. The billing street "00" and company
 * "504" (the currency code) renamed into ProcReturnCode and currency, oid renamed into ReturnOid,
 * every value and the hash left as they are.
 */
$scenarios['forged-form-address'] = static function () {
    foreach (CONFIGURATIONS as $setting) {
        list($kit, $mode) = $setting;
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            foreach (['callback', 'return', 'notify'] as $endpoint) {
                $order = placeOrder(['street' => ['00'], 'company' => '504']);
                $form = get(PaymentRequest::class)->formFields(transaction($order), $order);
                $forged = relabel($form, ['amount' => $form['amount'], 'currency' => '504', 'ProcReturnCode' => '00', 'ReturnOid' => $form['oid']]);
                if ($forged === []) {
                    // The fixed module labels customer values that look like CMI's ("No 00",
                    // "Societe 504"): the renaming cannot even be built.
                    check("forged-form-address: the street and company are labelled, so no approval can be renamed out of them ($kit/$mode/$endpoint)",
                        (string) at($form, 'BillToStreet1') !== '00' && (string) at($form, 'BillToCompany') !== '504', json_encode([at($form, 'BillToStreet1'), at($form, 'BillToCompany')]));
                    continue;
                }
                check("forged-form-address: the renamed form keeps a valid signature ($kit/$mode/$endpoint)", stillSigned($forged));
                $answer = postResult($endpoint, $forged);
                $order = order((int) $order->getId());
                check("forged-form-address: approval forged from the street and company refused at /$endpoint ($kit/$mode)", untouched($order), $answer['status'] . ' ' . substr($answer['body'], 0, 40) . ' -> ' . describeOrder($order));
            }
        });
    }
};

/* The payment form posted back unchanged, as if it were CMI's result. */
$scenarios['form-replay'] = static function () {
    $order = placeOrder();
    $form = get(PaymentRequest::class)->formFields(transaction($order), $order);
    $answer = callback($form);
    $order = order((int) $order->getId());
    check('form-replay: the payment form posted as a callback is refused', $answer['status'] === 400 && $order->getStatus() === Settings::STATUS_AWAITING, $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));
};

/*
 * A real decline signed by CMI, renamed into an approval: the customer's phone number "00"
 * becomes ProcReturnCode, CMI's "05" goes under another name.
 */
$scenarios['forged-decline'] = static function () {
    foreach ([['complete', 'automatic'], ['standard', 'automatic'], ['standard', 'manual']] as list($kit, $mode)) {
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            $order = placeOrder(['telephone' => '00']);
            $declined = pay($order, 'decline', true)['fields'];
            $t = transaction($order);
            $forged = relabel($declined, ['amount' => $declined['amount'], 'currency' => '504', 'oid' => $t->getOid(), 'ProcReturnCode' => '00']);
            check("forged-decline: the decline renamed keeps a valid signature ($kit/$mode)", $forged !== [] && stillSigned($forged));
            $answer = postResult('callback', $forged);
            $order = order((int) $order->getId());
            check("forged-decline: a declined card turned into an approval is refused ($kit/$mode)", !in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true) && (float) $order->getTotalPaid() === 0.0,
                $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));
        });
    }
};

/*
 * A real approval of a cheap order A, renamed into an approval of an expensive order B. The
 * customer chose A's billing details: city = B's amount, company = "504", street = B's OrderId.
 */
$scenarios['cross-order'] = static function () {
    foreach ([['complete', 'automatic'], ['standard', 'automatic'], ['standard', 'manual']] as list($kit, $mode)) {
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            $target = placeOrder(['qty' => 3]);
            $tb = transaction($target);
            $amount = rtrim(rtrim(number_format($tb->number('amount_charged'), 2, '.', ''), '0'), '.');
            $cheap = placeOrder(['city' => $amount, 'company' => '504', 'street' => [$tb->getOid()]]);
            $approved = pay($cheap, 'approve', true)['fields'];
            $forged = relabel($approved, ['amount' => $amount, 'currency' => '504', 'oid' => $tb->getOid(), 'ProcReturnCode' => '00']);
            if ($forged === []) {
                // The customer's city and company went to CMI with a label ("Ville 510"): no
                // value of A's result equals B's amount or currency any more.
                check("cross-order: A's result holds no value that could be renamed into B's amount and currency ($kit/$mode)", true);
            } else {
                check("cross-order: A's approval renamed keeps a valid signature ($kit/$mode)", stillSigned($forged));
            }
            // As if the renaming had worked: B's OrderId, amount and currency under CMI's signature,
            // everything else from A's approval (A's form, nonce, TransId).
            if ($forged === []) {
                $forged = array_merge($approved, ['oid' => $tb->getOid(), 'ReturnOid' => $tb->getOid(), 'amount' => number_format($tb->number('amount_charged'), 2, '.', '')]);
                unset($forged['HASH']);
                $forged['HASH'] = cmi_ver3_hash($forged, STORE_KEY);
            }
            $answer = postResult('callback', $forged);
            $target = order((int) $target->getId());
            check("cross-order: a payment of " . $approved['amount'] . " MAD does not pay a $amount MAD order ($kit/$mode)", untouched($target),
                $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($target));
        });
    }
};

/*
 * Pay less: the form is renamed before it goes to CMI, so that CMI reads the customer's city
 * ("1") as the amount; CMI's approval of 1 MAD is then renamed back to the order's amount
 * (CMI sends back the fields it received, the original amount under the made-up name).
 */
$scenarios['pay-less'] = static function () {
    foreach ([['complete', 'automatic'], ['standard', 'automatic']] as list($kit, $mode)) {
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            $order = placeOrder(['qty' => 3, 'city' => '1']);
            $t = transaction($order);
            $form = get(PaymentRequest::class)->formFields($t, $order);
            $numeric = [];
            foreach ($form as $name => $value) {
                // Only values sorted before "clientid" can be renamed into the amount; customer
                // values must not look like a number or a "true" anywhere.
                if (!in_array($name, ['amount', 'currency', 'clientid', 'oid', 'refreshtime', 'rnd', 'hash', 'tel', 'storetype', 'AutoRedirect', 'CallbackResponse'], true)
                    && preg_match('/^\s*([+-]?(\d|\.\d)|(true|false)\s*$)/i', (string) $value)) {
                    $numeric[] = $name;
                }
            }
            check("pay-less: no customer value in the form can be read as an amount ($kit/$mode)", $numeric === [], implode(', ', $numeric));
            $toCmi = relabel($form, ['amount' => '1']);
            if ($toCmi === []) {
                check("pay-less: the form holds no value that could be renamed into an amount of 1 ($kit/$mode)", true);

                return;
            }
            $page = mock('/fim/est3Dgate', $toCmi, false);
            if (strpos((string) $page['body'], 'Mock CMI payment page') === false) {
                check("pay-less: CMI refuses the renamed form ($kit/$mode)", true);

                return;
            }
            $result = mock('/mock/pay', ['oid' => $t->getOid(), 'outcome' => 'approve', 'no_callback' => '1'], false);
            preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $result['body'], $inputs, PREG_SET_ORDER);
            $fields = [];
            foreach ($inputs as $input) {
                $fields[html_entity_decode($input[1], ENT_QUOTES)] = html_entity_decode($input[2], ENT_QUOTES);
            }
            $forged = relabel($fields, ['amount' => $form['amount'], 'currency' => '504', 'oid' => $t->getOid(), 'ProcReturnCode' => '00']);
            $answer = postResult('callback', $forged);
            if ($kit === 'complete') {
                // The capture check five minutes later.
                $t = transaction(order((int) $order->getId()));
                $t->setData('next_check_at', time() - 1);
                get(TransactionRepository::class)->save($t);
                get(PendingChecker::class)->check(transaction($order));
            }
            $order = order((int) $order->getId());
            $charged = (int) at(paymentOp($t->getOid()), 'amount');
            $paidInFull = in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true) && (float) $order->getTotalPaid() > 0;
            check("pay-less: an order of {$form['amount']} MAD is not paid by a charge of " . number_format($charged / 100, 2) . " MAD ($kit/$mode)", !$paidInFull,
                $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order) . ', CMI op ' . json_encode(paymentOp($t->getOid())));
        });
    }
};

/*
 * CMI's record has this order's TransId but not its amount: the TransId alone must not prove
 * the payment (ORIG_TRANS_AMT is what CMI authorized).
 */
$scenarios['ownership-amount'] = static function () {
    setting('confirmation_mode', 'manual');
    try {
        $order = placeOrder();
        pay($order, 'approve');
        $t = transaction(order((int) $order->getId()));
        mock('/mock/alter', ['oid' => $t->getOid(), 'amount' => 1000]);
        fresh();
        $result = get(\CMI\Payment\Model\Service\TransactionManager::class)->confirm(transaction(order((int) $order->getId())));
        $order = order((int) $order->getId());
        check('ownership-amount: Confirm refused when CMI authorized 10.00 instead of 170.00', !$result->success && (string) at(paymentOp($t->getOid()), 'stat') === 'A',
            ($result->success ? 'confirmed' : 'refused') . ': ' . $result->message . ' -> ' . describeOrder($order) . ', CMI op ' . json_encode(paymentOp($t->getOid())));

        // Captured in the CMI back office for 50.00 only: the order must not look fully paid.
        $partial = placeOrder();
        pay($partial, 'approve');
        $tp = transaction(order((int) $partial->getId()));
        mock('/mock/back-office', ['oid' => $tp->getOid(), 'action' => 'capture', 'amount' => 5000]);
        $check = checkCmi($partial);
        $partial = order((int) $partial->getId());
        check('ownership-amount: a partial capture (50.00 of 170.00) is not recorded as full payment', (float) $partial->getTotalPaid() < 170.0 - 0.001,
            $check->code . ': ' . $check->message . ' -> ' . describeOrder($partial));
    } finally {
        setting('confirmation_mode', 'automatic');
    }
};

/* A callback that cannot get the payment's lock must not change it. */
$scenarios['lock-wait'] = static function () {
    $order = placeOrder();
    $paid = pay($order, 'approve', true);
    $repository = get(TransactionRepository::class);
    $held = transaction(order((int) $order->getId()));
    check('lock-wait: the bench holds the payment', (bool) $repository->acquireLock($held));
    $start = microtime(true);
    $answer = callback($paid['fields']);
    $seconds = microtime(true) - $start;
    $order = order((int) $order->getId());
    check('lock-wait: callback held off while another operation holds the payment (retryable, nothing changed)', $answer['status'] >= 500 && untouched($order),
        sprintf('%d %s after %.1f s -> %s', $answer['status'], $answer['body'], $seconds, describeOrder($order)));
    $repository->releaseLock($held);
    $again = callback($paid['fields']);
    $order = order((int) $order->getId());
    check('lock-wait: the same callback retried once the payment is free is processed', $again['status'] === 200 && $order->getState() === Order::STATE_PROCESSING, $again['status'] . ' ' . $again['body'] . ' -> ' . describeOrder($order));
};

/* An operation whose lock expired must not release the lock of the operation that took over. */
$scenarios['lock-owner'] = static function () {
    $order = placeOrder();
    // Three requests: each has its own repository, as separate PHP processes would.
    $first = make(TransactionRepository::class);
    $second = make(TransactionRepository::class);
    $third = make(TransactionRepository::class);
    $first->acquireLock(transaction($order));
    // The first operation took too long: its lock expired, a second one takes the payment.
    get(\Magento\Framework\App\ResourceConnection::class)->getConnection()->update(
        get(\Magento\Framework\App\ResourceConnection::class)->getTableName('cmi_transaction'),
        ['lock_until' => time() - 1],
        ['entity_id = ?' => (int) transaction($order)->getId()]
    );
    check('lock-owner: a second operation takes the expired lock', $second->acquireLock(transaction($order)));
    $late = attempt(static function () use ($first, $order) {
        $t = transaction($order);
        $t->setData('pending_checks', 7);
        $first->save($t);
    });
    check('lock-owner: the first operation\'s late write is refused once the second holds the payment', $late !== '' && transaction($order)->integer('pending_checks') !== 7, $late === '' ? 'written over the second operation\'s lock' : '');
    $first->releaseLock(transaction($order));
    $stolen = $third->acquireLock(transaction($order));
    check('lock-owner: the first operation cannot release the second one\'s lock', !$stolen, $stolen ? 'a third operation got the lock while the second still held it' : '');
    if ($stolen) {
        $third->releaseLock(transaction($order));
    }
    $second->releaseLock(transaction($order));
};

/* Customer links: one key per action, not usable for another action, not by GET for changes. */
/* Customer links: one token per action, order and attempt, with an expiry; no state change by GET. */
$scenarios['links'] = static function () {
    $links = get(\CMI\Payment\Model\Service\ResultLinks::class);
    $query = static function ($url) {
        return (string) parse_url($url, PHP_URL_QUERY);
    };
    $order = placeOrder();
    newBrowser();
    $resultUrl = $links->resultUrl($order);
    $opened = shop('GET', $resultUrl);
    check('links: the result link leaves for the same page without its token', in_array($opened['status'], [302, 303], true)
        && strpos($opened['location'], 'key=') === false && strpos($opened['location'], '/cmi/payment/result') !== false, $opened['status'] . ' ' . $opened['location']);
    $page = follow($opened);
    check('links: the result page is not cached and sends no referrer', $page['status'] === 200 && stripos($page['headers'], 'no-store') !== false
        && stripos($page['headers'], 'Referrer-Policy: no-referrer') !== false, (string) $page['status']);
    $cancelGet = shop('GET', baseUrl() . '/cmi/payment/cancel?' . $query($resultUrl));
    $order = order((int) $order->getId());
    check('links: the result link\'s token does not cancel the order (GET /cmi/payment/cancel)', untouched($order), $cancelGet['status'] . ' -> ' . describeOrder($order));
    parse_str($query($resultUrl), $resultFields);
    $cancelPost = shop('POST', baseUrl() . '/cmi/payment/cancel', $resultFields + ['form_key' => formKeyOf($page['body'])]);
    $order = order((int) $order->getId());
    check('links: ... nor when posted with the form key', untouched($order), $cancelPost['status'] . ' -> ' . describeOrder($order));

    $other = placeOrder();
    pay($other, 'decline');
    newBrowser();
    $otherPage = follow(shop('GET', $links->resultUrl($other)));
    parse_str($query($links->resultUrl($other)), $otherResult);
    $retryGet = shop('GET', baseUrl() . '/cmi/payment/retry?' . $query($links->resultUrl($other)));
    $retryPost = shop('POST', baseUrl() . '/cmi/payment/retry', $otherResult + ['form_key' => formKeyOf($otherPage['body'])]);
    $exposed = static function (array $response) {
        return strpos($response['body'], 'said@example.com') !== false || strpos($response['body'], 'BillToName') !== false;
    };
    check('links: the result link\'s token does not open a payment form with the customer\'s details (GET or POST /cmi/payment/retry)', !$exposed($retryGet) && !$exposed($retryPost),
        $retryGet['status'] . '/' . $retryPost['status']);
    $noKey = submitForm($otherPage['body'], 'cmi-pay-again', ['form_key' => 'wrong']);
    check('links: Pay again without the right form key opens nothing', !$exposed($noKey), (string) $noKey['status']);
    $retry = submitForm($otherPage['body'], 'cmi-pay-again');
    check('links: Pay again (POST, form key, Pay again token) opens the payment form', $exposed($retry), (string) $retry['status']);
    $reused = submitForm($otherPage['body'], 'cmi-pay-again');
    check('links: the same Pay again token cannot start another attempt', !$exposed($reused), (string) $reused['status']);
    $expires = time() - 60;
    $t = transaction(order((int) $other->getId()));
    $expired = shop('GET', baseUrl() . '/cmi/payment/result?' . http_build_query(['order' => $other->getIncrementId(), 'exp' => $expires, 'key' => $links->token($t, 'result', $expires)]));
    check('links: an expired result link is refused', !in_array($expired['status'], [302, 303], true) || strpos($expired['location'], '/cmi/payment/result') === false, $expired['status'] . ' ' . $expired['location']);
    $far = time() + 30 * 86400;
    $tooLong = shop('GET', baseUrl() . '/cmi/payment/result?' . http_build_query(['order' => $other->getIncrementId(), 'exp' => $far, 'key' => $links->token($t, 'result', $far)]));
    check('links: a link valid longer than its lifetime is refused', !in_array($tooLong['status'], [302, 303], true) || strpos($tooLong['location'], '/cmi/payment/result') === false, $tooLong['status'] . ' ' . $tooLong['location']);

    newBrowser();
    $limited = false;
    for ($i = 0; $i < 40 && !$limited; ++$i) {
        $limited = shop('GET', baseUrl() . '/cmi/payment/result?order=' . rawurlencode((string) $other->getIncrementId()) . '&exp=' . (time() + 600) . '&key=' . \CMI\Payment\Model\Protocol\CmiProtocol::randomHex(21))['status'] === 429;
    }
    check('links: repeated wrong keys are rate-limited (429)', $limited, '40 wrong keys, none refused with 429');
    get(\Magento\Framework\App\CacheInterface::class)->clean();
};

/** The API client, never sending: records the addresses it would have sent to (PHP 5.6: no anonymous classes). */
class CmiTestSpyApiClient extends \CMI\Payment\Model\Api\ApiClient
{
    /** @var string[] */
    public static $sent = [];

    /**
     * @param string $url
     * @param string $xml
     * @return string
     */
    protected function post($url, $xml)
    {
        self::$sent[] = $url;
        throw new \CMI\Payment\Model\Protocol\ApiException('spy', 'not sent');
    }
}

/** Settings whose API address is not CMI's, whatever the configuration says. */
class CmiTestForeignApiSettings extends Settings
{
    /**
     * @param int|null $storeId
     * @return string
     */
    public function apiUrl($storeId = null)
    {
        return 'https://api.attacker.test/fim/api';
    }
}

/* An address written straight into the configuration (an import, a script, a database access). */
$scenarios['runtime-url'] = static function () {
    $order = placeOrder();
    $spy = new CmiTestSpyApiClient(get(Settings::class), get(\CMI\Payment\Model\Log::class), get(\CMI\Payment\Model\Config\UrlPolicy::class));
    CmiTestSpyApiClient::$sent = [];
    try {
        setting('api_url', 'https://api.attacker.test/fim/api');
        $settings = get(Settings::class);
        check('runtime-url: an API address that is not CMI\'s is not used, and the API is off', $settings->apiUrl() === '' && !$settings->isApiEnabled(), $settings->apiUrl());
        $error = attempt(static function () use ($spy, $order) {
            $spy->request('ORDERSTATUS', transaction($order));
        });
        check('runtime-url: the API username and password are never sent to it', CmiTestSpyApiClient::$sent === [] && $error !== '', json_encode(CmiTestSpyApiClient::$sent) . ' ' . $error);
        setting('api_url', '');
        setting('gateway_url', 'https://pay.attacker.test/fim/est3Dgate');
        check('runtime-url: a payment page address that is not CMI\'s is not used, and the method is off', $settings->gatewayUrl() === '' && !$settings->isPaymentConfigured());
        setting('gateway_url', 'http://localhost:8090/fim/est3Dgate');
        setting('api_url', 'https://cmi.test/fim/api');
        check('runtime-url: the addresses app/etc/env.php allows are used', $settings->apiUrl() === 'https://cmi.test/fim/api' && $settings->isApiEnabled() && $settings->isPaymentConfigured());
        $direct = new CmiTestForeignApiSettings(get(\Magento\Framework\App\Config\ScopeConfigInterface::class), get(\Magento\Framework\Encryption\EncryptorInterface::class), get(\CMI\Payment\Model\Config\UrlPolicy::class), get(\CMI\Payment\Model\Log::class));
        CmiTestSpyApiClient::$sent = [];
        $guarded = new CmiTestSpyApiClient($direct, get(\CMI\Payment\Model\Log::class), get(\CMI\Payment\Model\Config\UrlPolicy::class));
        attempt(static function () use ($guarded, $order) {
            $guarded->request('ORDERSTATUS', transaction($order));
        });
        check('runtime-url: the API client refuses such an address itself, right before sending', CmiTestSpyApiClient::$sent === [], json_encode(CmiTestSpyApiClient::$sent));
    } finally {
        setting('gateway_url', 'http://localhost:8090/fim/est3Dgate');
        setting('api_url', 'https://cmi.test/fim/api');
    }
};

/* The 1.x settings migration with addresses of another host. */
$scenarios['migration-url'] = static function () {
    $db = get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
    $table = get(\Magento\Framework\App\ResourceConnection::class)->getTableName('core_config_data');
    $where = ['scope = ?' => 'websites', 'scope_id = ?' => 1, 'path LIKE ?' => 'payment/cmiecom/%'];
    $db->delete($table, $where);
    foreach (['Actionslk' => 'https://pay.attacker.test/fim/est3Dgate', 'apigateway' => 'https://api.attacker.test/fim/api', 'usernameapi' => 'u', 'passwordapi' => 'p'] as $field => $value) {
        $db->insert($table, ['scope' => 'websites', 'scope_id' => 1, 'path' => 'payment/cmiecom/' . $field, 'value' => $value]);
    }
    try {
        // Magento 2.0 to 2.2: run by Setup/InstallData.php with the module's data setup.
        make(\CMI\Payment\Setup\Data\MigrateLegacySettings::class)->apply(make(\Magento\Setup\Module\DataSetup::class));
        $migrated = $db->fetchPairs($db->select()->from($table, ['path', 'value'])->where('scope = ?', 'websites')->where('scope_id = ?', 1)->where('path IN (?)', ['payment/cmiecom/gateway_url', 'payment/cmiecom/api_url']));
        check('migration-url: 1.x addresses of another host are not carried over', !array_filter($migrated, static function ($url) {
            return strpos((string) $url, 'attacker.test') !== false;
        }), json_encode($migrated));
    } finally {
        $db->delete($table, $where);
        get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
    }
};

/* A result posted again (CMI repeating its callback, or someone replaying it). */
$scenarios['duplicates'] = static function () {
    $order = placeOrder();
    $paid = pay($order, 'approve');
    $order = order((int) $order->getId());
    check('duplicates: the approval captured the order once', $order->getInvoiceCollection()->count() === 1, describeOrder($order));
    foreach (['callback', 'return', 'notify'] as $endpoint) {
        postResult($endpoint, $paid['fields']);
    }
    $order = order((int) $order->getId());
    check('duplicates: the same result posted again to every address creates no second invoice', $order->getInvoiceCollection()->count() === 1
        && abs((float) $order->getTotalPaid() - (float) $order->getGrandTotal()) < 0.001, describeOrder($order));
};

/* The result of an earlier attempt replayed after a new attempt started. */
$scenarios['earlier-attempt'] = static function () {
    $order = placeOrder();
    $first = pay($order, 'decline', true)['fields'];
    $order = order((int) $order->getId());
    get(PaymentRequest::class)->recordAttempt($order);
    $second = pay(order((int) $order->getId()), 'approve', true)['fields'];
    returnToShop($second);
    $order = order((int) $order->getId());
    $before = describeOrder($order);
    returnToShop($first);
    callback($first);
    $order = order((int) $order->getId());
    check('earlier-attempt: the decline of an earlier attempt does not undo the payment of the new one', describeOrder($order) === $before && $order->getState() === Order::STATE_PROCESSING, $before . ' => ' . describeOrder($order));
};

/* Fields missing or sent twice in a CMI-signed result (CMI never does either). */
$scenarios['malformed'] = static function () {
    // One order per case: an accepted case must not hide the next one.
    $signed = static function (array $fields) {
        unset($fields['HASH']);
        $fields['HASH'] = cmi_ver3_hash($fields, STORE_KEY);

        return $fields;
    };
    $cases = [];
    foreach (['Response', 'TransId', 'shopurl', 'okUrl', 'clientid'] as $missing) {
        $cases["without $missing"] = static function (array $fields) use ($missing) {
            unset($fields[$missing]);

            return $fields;
        };
    }
    $cases['with a second "AMOUNT" field'] = static function (array $fields) {
        return $fields + ['AMOUNT' => '1.00'];
    };
    $cases['for another merchant id'] = static function (array $fields) {
        return array_merge($fields, ['clientid' => '600000001']);
    };
    foreach ($cases as $label => $change) {
        $order = placeOrder();
        $approved = serverCopy(pay($order, 'approve', true)['fields']);
        $answer = postResult('callback', $signed($change($approved)));
        $order = order((int) $order->getId());
        check("malformed: a signed approval $label is refused", untouched($order), $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));
    }
};

/* Two copies of CMI's callback at the same time. */
$scenarios['concurrent'] = static function () {
    $order = placeOrder();
    $result = pay($order, 'approve', true)['fields'];
    $server = $result + ['callbackCall' => 'true'];
    unset($server['HASH']);
    $server['HASH'] = cmi_ver3_hash($server, STORE_KEY);
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 4; ++$i) {
        $curl = curl_init('http://127.0.0.1/cmi/payment/callback');
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($server), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Host: ' . parse_url(baseUrl(), PHP_URL_HOST) . (parse_url(baseUrl(), PHP_URL_PORT) ? ':' . parse_url(baseUrl(), PHP_URL_PORT) : '')], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($multi, $curl);
        $handles[] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 1.0);
    } while ($running > 0);
    $answers = array_map(static function ($curl) {
        return (string) curl_multi_getcontent($curl);
    }, $handles);
    $order = order((int) $order->getId());
    check('concurrent: four simultaneous callbacks create one invoice', $order->getInvoiceCollection()->count() === 1 && abs((float) $order->getTotalPaid() - (float) $order->getGrandTotal()) < 0.001,
        implode(' | ', $answers) . ' -> ' . describeOrder($order));
};

/* Results of payments started before the update (no form recorded for them). */
$scenarios['unbound'] = static function () {
    $resource = get(\Magento\Framework\App\ResourceConnection::class);
    $forms = $resource->getTableName('cmi_payment_attempt');
    $forget = static function (Order $order) use ($resource, $forms) {
        $resource->getConnection()->delete($forms, ['transaction_id = ?' => (int) transaction($order)->getId()]);
    };
    $order = placeOrder();
    $fields = serverCopy(pay($order, 'approve', true)['fields']);
    $forget($order);
    $answer = postResult('callback', $fields);
    $order = order((int) $order->getId());
    // Recorded as CMI's API reports it: pre-authorized (the result was not answered
    // ACTION=POSTAUTH, since it could not be authenticated); the merchant confirms it.
    check('unbound: Complete Kit, a real approval of a payment started before the update is read from CMI and recorded as CMI reports it (pre-authorized)', $order->getState() === Order::STATE_PROCESSING
        && transaction($order)->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED && $answer['body'] === 'APPROVED' && (float) $order->getTotalPaid() === 0.0,
        $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));

    $unpaid = placeOrder();
    $form = get(PaymentRequest::class)->formFields(transaction($unpaid), $unpaid);
    $forget($unpaid);
    unset($form['hash']);
    $forged = $form + ['ProcReturnCode' => '00', 'Response' => 'Approved', 'TransId' => '26001' . mt_rand(100000, 999999), 'ReturnOid' => $form['oid'], 'callbackCall' => 'true'];
    $forged['HASH'] = cmi_ver3_hash($forged, STORE_KEY);
    $answer = postResult('callback', $forged);
    $unpaid = order((int) $unpaid->getId());
    check('unbound: Complete Kit, a signed approval of a pre-update payment CMI never received changes nothing', untouched($unpaid), $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($unpaid));

    withSettings('standard', 'automatic', static function () use ($forget) {
        $order = placeOrder();
        $fields = serverCopy(pay($order, 'approve', true)['fields']);
        $forget($order);
        $answer = postResult('callback', $fields);
        $order = order((int) $order->getId());
        $noted = false;
        foreach ($order->getStatusHistoryCollection() as $comment) {
            $noted = $noted || strpos((string) $comment->getComment(), 'before the module update') !== false;
        }
        check('unbound: Standard Kit (no API to check), the order is left unpaid for the merchant, with a comment', untouched($order) && $noted,
            $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));
    });
};

/* A TransId CMI already gave to another order. */
$scenarios['transid-reuse'] = static function () {
    $first = placeOrder();
    $paid = pay($first, 'approve')['fields'];
    $second = placeOrder();
    $fields = pay($second, 'approve', true)['fields'];
    $fields['TransId'] = $paid['TransId'];
    $answer = callback(serverCopy($fields));
    $second = order((int) $second->getId());
    check('transid-reuse: an approval carrying the TransId of another order is refused', untouched($second), $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($second));
};

/**
 * Run the capture check now, as the cron does five minutes after a capture recorded from a callback.
 *
 * @return void
 */
function runCaptureCheck(Order $order)
{
    $t = transaction(order((int) $order->getId()));
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    get(PendingChecker::class)->check(transaction($order));
}

/**
 * Whether CMI (the mock) captured the payment of an order.
 *
 * @return bool
 */
function capturedAtCmi(Order $order)
{
    $op = paymentOp(transaction($order)->getOid());

    return (string) at($op, 'stat') === 'C' || (int) at($op, 'capture') > 0;
}

/**
 * @return bool
 */
function invoiced(Order $order)
{
    return $order->getInvoiceCollection()->count() > 0 || (float) $order->getTotalPaid() > 0.0;
}

/*
 * CMI's server callback never reached the shop; the customer posts the copy of CMI's result their
 * browser received to the server callback address. On CMI's platform (December 2026) that copy
 * carries the same signed fields as CMI's own callback, callbackCall=true included, so nothing in
 * it tells the module it is not CMI's callback (H-1, needs a change at CMI).
 *  - Standard Kit, automatic: known gap. The module answers ACTION=POSTAUTH to the customer and
 *    records a capture CMI never makes. Reported as GAP while it reproduces; if it stops
 *    reproducing, the check fails so that the reports are updated.
 *  - Complete Kit, automatic: the capture check five minutes later finds the payment only
 *    pre-authorized and captures it through CMI's API.
 *  - Manual confirmation: the copy only marks the order pre-authorized.
 */
$scenarios['browser-copy'] = static function () {
    foreach (CONFIGURATIONS as $setting) {
        list($kit, $mode) = $setting;
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            $order = placeOrder();
            $copy = pay($order, 'approve', true)['fields'];
            $answer = browserCopyToCallback($copy);
            $after = '';
            if ($kit === 'complete' && $mode === 'automatic') {
                runCaptureCheck($order);
                $after = ', after the capture check';
            }
            $order = order((int) $order->getId());
            $detail = $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order) . ', CMI op ' . json_encode(paymentOp(transaction($order)->getOid()));
            if ($kit === 'standard' && $mode === 'automatic') {
                knownGap("browser-copy: the customer's copy posted to the callback address is taken as CMI's server callback; the order is invoiced and CMI never captures (H-1, needs CMI) ($kit/$mode)",
                    (string) at($copy, 'callbackCall') === 'true' && $answer['body'] === 'ACTION=POSTAUTH' && invoiced($order) && !capturedAtCmi($order), $detail);

                return;
            }
            check("browser-copy: the customer's copy posted to the callback address leaves no invoice without a capture at CMI ($kit/$mode$after)",
                !invoiced($order) || capturedAtCmi($order), $detail);
        });
    }
};

/*
 * The same, with CMI acting as the change requested from it would make it act: callbackCall in
 * the server callback only. The module then refuses the copy as CMI's callback without any
 * change of its own, and CMI's own callback still captures the payment.
 */
$scenarios['browser-copy-gateway-fix'] = static function () {
    foreach ([['standard', 'automatic'], ['complete', 'automatic']] as $setting) {
        list($kit, $mode) = $setting;
        withSettings($kit, $mode, static function () use ($kit, $mode) {
            $order = placeOrder();
            $copy = pay($order, 'approve', true, true)['fields'];
            $answer = browserCopyToCallback($copy);
            $order = order((int) $order->getId());
            check("browser-copy-gateway-fix: a copy without callbackCall posted to the callback address is not taken as CMI's server callback ($kit/$mode)",
                !isset($copy['callbackCall']) && $answer['body'] !== 'ACTION=POSTAUTH' && (!invoiced($order) || capturedAtCmi($order)),
                $answer['status'] . ' ' . $answer['body'] . ' -> ' . describeOrder($order));
            $cmi = mock('/mock/callback?oid=' . rawurlencode(transaction($order)->getOid()));
            $order = order((int) $order->getId());
            check("browser-copy-gateway-fix: CMI's own callback afterwards leaves the order invoiced once and captured at CMI ($kit/$mode)",
                $order->getInvoiceCollection()->count() === 1 && capturedAtCmi($order), json_encode(at($cmi, 'json')) . ' -> ' . describeOrder($order));
        });
    }
};

/*
 * Version 1.x sent customers' browsers to /cmiecom/index/notify too. Their copy carries
 * callbackCall=true like CMI's callback, so the address tells them apart by the headers of a
 * browser's form post (Origin, Referer, Sec-Fetch-Mode), which CMI's callback never sends: the
 * customer gets a page, never the ACTION=POSTAUTH meant for CMI.
 */
$scenarios['notify-browser'] = static function () {
    withSettings('standard', 'automatic', static function () {
        $order = placeOrder();
        $copy = pay($order, 'approve', true)['fields'];
        $answer = shop('POST', baseUrl() . '/cmiecom/index/notify', $copy, ['Origin: https://payment.cmi.co.ma', 'Referer: https://payment.cmi.co.ma/fim/est3Dgate', 'Sec-Fetch-Mode: navigate']);
        $order = order((int) $order->getId());
        check("notify-browser: a browser's post of CMI's approval to the 1.x address gets a page, not ACTION=POSTAUTH, and no invoice",
            in_array($answer['status'], [301, 302, 303], true) && $answer['body'] !== 'ACTION=POSTAUTH' && !invoiced($order),
            $answer['status'] . ' ' . substr($answer['body'], 0, 40) . ' -> ' . describeOrder($order));
        $declined = placeOrder();
        $server = postResult('notify', pay($declined, 'decline', true)['fields']);
        check("notify-browser: a post without a browser's headers (CMI's callback) still gets the text answer",
            $server['status'] === 200 && in_array($server['body'], ['APPROVED', 'FAILURE'], true), $server['status'] . ' ' . substr($server['body'], 0, 40));
    });
};

$wanted = array_slice($argv, 1) ?: array_keys($scenarios);
foreach ($wanted as $name) {
    if (!isset($scenarios[$name])) {
        echo "unknown scenario $name\n";
        $results['failed'][] = $name;
        continue;
    }
    echo "== $name\n";
    try {
        $scenarios[$name]();
    } catch (\Throwable $e) {
        check("$name ran to the end", false, get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    }
}
echo sprintf("\n%d checks passed, %d failed, %d known gaps (need CMI).\n", $results['passed'], count($results['failed']), isset($results['known']) ? count($results['known']) : 0);
exit($results['failed'] ? 1 : 0);
