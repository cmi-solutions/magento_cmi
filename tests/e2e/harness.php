<?php

/**
 * Test bench scenarios: real Magento orders, real HTTP calls to the module's controllers, the
 * mock CMI for the payment page, callbacks and API. Run inside a shop container, as www-data:
 *   php /cmi-tests/harness.php [scenario ...]
 * Prints one line per check and exits 1 when one fails.
 */
require __DIR__ . '/bootstrap.php';
// CMI's signature written from CMI's specification, not the module's code (see mock/signature.php).
require_once __DIR__ . '/mock/signature.php';

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\PaymentRequest;
use CMI\Payment\Model\Service\PendingChecker;
use CMI\Payment\Model\Service\ResultLinks;
use CMI\Payment\Model\Service\TransactionManager;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

const MOCK = 'http://cmi-app:8000';
const STORE_KEY = 'TEST_store_key_2026';

$results = ['passed' => 0, 'failed' => []];

/**
 * @return void
 * @param string $label
 * @param bool $condition
 * @param string $detail
 */
function check($label, $condition, $detail = '')
{
    $label = (string) $label;
    $condition = (bool) $condition;
    $detail = (string) $detail;
    global $results;
    if ($condition) {
        ++$results['passed'];
        echo "  ok   $label\n";
    } else {
        $results['failed'][] = $label;
        echo "  FAIL $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
    }
}

/**
 * @return string
 */
function baseUrl()
{
    return rtrim((string) get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->getValue('web/unsecure/base_url'), '/');
}

/** HTTP to the shop itself (Apache on port 80 in this container, under the shop's public host). */
/**
 * A request to the shop, as the customer's browser: its cookies (the Magento session) are kept
 * from one request to the next until newBrowser().
 *
 * @param string $method
 * @param string $url
 * @return mixed[]
 */
function shop($method, $url, array $fields = [], array $extraHeaders = [])
{
    $method = (string) $method;
    $url = (string) $url;
    $parts = parse_url($url);
    $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $target = 'http://127.0.0.1' . (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    // The shop's own address in the Host header, served by this container's web server (PHP 5.6's
    // curl cannot connect elsewhere than the URL's host): the shop's cookies are kept here.
    $headers = ['Host: ' . $host];
    if (!empty($GLOBALS['cmiCookies'])) {
        $pairs = [];
        foreach ($GLOBALS['cmiCookies'] as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $headers = array_merge($headers, $extraHeaders);
    $curl = curl_init($target);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 120,
    ]);
    if ($method === 'POST') {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = (string) curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);
    $headers = (string) substr($raw, 0, $headerSize);
    preg_match('/^Location:\s*(.+)$/mi', $headers, $location);
    preg_match_all('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)(.*)$/mi', $headers, $cookies, PREG_SET_ORDER);
    foreach ($cookies as $cookie) {
        if ($cookie[2] === 'deleted' || $cookie[2] === '' || preg_match('/max-age=0\b/i', $cookie[3])) {
            unset($GLOBALS['cmiCookies'][$cookie[1]]);
        } else {
            $GLOBALS['cmiCookies'][$cookie[1]] = $cookie[2];
        }
    }

    return ['status' => $status, 'body' => trim((string) substr($raw, $headerSize)), 'location' => trim(isset($location[1]) ? $location[1] : ''), 'headers' => $headers];
}

/**
 * Another customer's browser: no cookies, no session.
 *
 * @return void
 */
function newBrowser()
{
    $GLOBALS['cmiCookies'] = [];
}

/**
 * Follow the shop's redirects (at most $max), as a browser would.
 *
 * @param mixed[] $response
 * @param int $max
 * @return mixed[]
 */
function follow(array $response, $max = 3)
{
    while ($max-- > 0 && $response['location'] !== '' && in_array($response['status'], [301, 302, 303], true)) {
        $location = $response['location'];
        if ($location[0] === '/') {
            $location = baseUrl() . $location;
        }
        $response = shop('GET', $location);
    }

    return $response;
}

/**
 * Submit a form of a page as the browser would (its hidden fields, the form key among them).
 *
 * @param array<string, string> $override fields to change
 * @param string $html
 * @param string $formId
 * @param mixed[] $override
 * @return mixed[]
 */
function submitForm($html, $formId, array $override = [])
{
    if (!preg_match('/<form[^>]*id="' . preg_quote($formId, '/') . '"[^>]*>(.*?)<\/form>/s', $html, $form)
        || !preg_match('/action="([^"]+)"/', $form[0], $action)) {
        return ['status' => 0, 'body' => 'form ' . $formId . ' not found', 'location' => '', 'headers' => ''];
    }
    preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)"/', $form[1], $inputs, PREG_SET_ORDER);
    $fields = [];
    foreach ($inputs as $input) {
        $fields[html_entity_decode($input[1], ENT_QUOTES)] = html_entity_decode($input[2], ENT_QUOTES);
    }

    return shop('POST', html_entity_decode($action[1], ENT_QUOTES), $override + $fields);
}

/**
 * @param string $path
 * @param bool $json
 * @return mixed[]
 */
function mock($path, $body = null, $json = true)
{
    $path = (string) $path;
    $json = (bool) $json;
    $curl = curl_init(MOCK . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $json ? json_encode($body) : http_build_query($body));
    }
    $response = (string) curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $decoded = json_decode($response, true);

    return ['status' => $status, 'body' => $response, 'json' => is_array($decoded) ? $decoded : null];
}

/**
 * Forget the orders Magento's repository cached in this process: other requests change them.
 *
 * @return void
 */
function fresh()
{
    $repository = get(\Magento\Sales\Model\OrderRepository::class);
    $reflection = new ReflectionProperty($repository, 'registry');
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    $reflection->setValue($repository, []);
}

/**
 * @param int $id
 * @return \Magento\Sales\Model\Order
 */
function order($id)
{
    $id = (int) $id;
    fresh();
    $order = make(Order::class);
    $order->load($id);

    return $order;
}

/**
 * @return \CMI\Payment\Model\Transaction|null
 */
function transaction(Order $order)
{
    return get(TransactionRepository::class)->findByOrderId((int) $order->getId());
}

/**
 * @return void
 * @param string $field
 * @param string $value
 */
function setting($field, $value)
{
    $field = (string) $field;
    $value = (string) $value;
    get(WriterInterface::class)->save('payment/cmiecom/' . $field, $value);
    get(ReinitableConfigInterface::class)->reinit();
    get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
}

/**
 * Display currency of the storefront, as its currency switcher sets it (dropping the stores' cached currency).
 *
 * @return void
 * @param string $code
 */
function displayCurrency($code)
{
    $code = (string) $code;
    get(HttpContext::class)->setValue(HttpContext::CONTEXT_CURRENCY, $code, 'MAD');
    $stores = array_values(get(StoreManagerInterface::class)->getStores(true));
    $stores[] = get(StoreRepositoryInterface::class)->getById(1);
    foreach ($stores as $store) {
        $store->setCurrentCurrencyCode($code);
        $store->unsetData('current_currency');
    }
}

/**
 * Place a guest order paid with CMI (150 MAD + 20 MAD shipping), as the storefront checkout does.
 *
 * @return \Magento\Sales\Model\Order
 */
function placeOrder(array $options = [])
{
    $options += ['currency' => 'MAD', 'firstname' => 'Said', 'lastname' => 'El Idrissi', 'qty' => 1];
    $stores = get(StoreManagerInterface::class);
    $stores->setCurrentStore($stores->getStore(1));
    displayCurrency($options['currency']);
    try {
        $maskedId = get(\Magento\Quote\Api\GuestCartManagementInterface::class)->createEmptyCart();
        $item = make(\Magento\Quote\Api\Data\CartItemInterface::class);
        $item->setSku('cmi-test')->setQty((float) $options['qty'])->setQuoteId($maskedId);
        get(\Magento\Quote\Api\GuestCartItemRepositoryInterface::class)->save($item);
        $address = static function () use ($options) {
            $address = make(\Magento\Quote\Api\Data\AddressInterface::class);
            $address->setFirstname($options['firstname'])->setLastname($options['lastname'])->setStreet((isset($options['street']) ? $options['street'] : ['15 rue Ibn Battouta', 'Etage 2']))
                ->setCity((isset($options['city']) ? $options['city'] : 'Casablanca'))->setCountryId('MA')->setPostcode((isset($options['postcode']) ? $options['postcode'] : '20000'))
                ->setTelephone((isset($options['telephone']) ? $options['telephone'] : '+212 600-000-000'))->setCompany((isset($options['company']) ? $options['company'] : ''))->setEmail('said@example.com');

            return $address;
        };
        $shipping = make(\Magento\Checkout\Api\Data\ShippingInformationInterface::class);
        $shipping->setShippingAddress($address())->setBillingAddress($address())->setShippingCarrierCode('flatrate')->setShippingMethodCode('flatrate');
        get(\Magento\Checkout\Api\GuestShippingInformationManagementInterface::class)->saveAddressInformation($maskedId, $shipping);
        $payment = make(\Magento\Quote\Api\Data\PaymentInterface::class);
        $payment->setMethod(Settings::METHOD_CODE);
        $orderId = get(\Magento\Checkout\Api\GuestPaymentInformationManagementInterface::class)
            ->savePaymentInformationAndPlaceOrder($maskedId, 'said@example.com', $payment, $address());
    } finally {
        displayCurrency('MAD');
    }

    return order((int) $orderId);
}

/**
 * Send the order to the mock CMI as the customer's browser would, and answer its payment page.
 *
 * @return array{fields: array, request: array, callback: string, page: array}
 * @param string $outcome
 * @param bool $loseCallback
 */
function pay(Order $order, $outcome, $loseCallback = false, $gatewayFix = false)
{
    $outcome = (string) $outcome;
    $loseCallback = (bool) $loseCallback;
    $gatewayFix = (bool) $gatewayFix;
    $transaction = transaction($order);
    $request = get(PaymentRequest::class)->formFields($transaction, $order);
    $page = mock('/fim/est3Dgate', $request, false);
    // gateway_fix: the mock acts as CMI would with the change requested from it (callbackCall in
    // the server callback only).
    $result = mock('/mock/pay', ['oid' => $transaction->getOid(), 'outcome' => $outcome] + ($loseCallback ? ['no_callback' => '1'] : []) + ($gatewayFix ? ['gateway_fix' => '1'] : []), false);
    preg_match('/id="callback">Callback answer: <b>([^<]*)</', $result['body'], $callback);
    preg_match_all('/<input type="hidden" name="([^"]*)" value="([^"]*)">/', $result['body'], $inputs, PREG_SET_ORDER);
    $fields = [];
    foreach ($inputs as $input) {
        $fields[html_entity_decode($input[1], ENT_QUOTES)] = html_entity_decode($input[2], ENT_QUOTES);
    }

    return ['fields' => $fields, 'request' => $request, 'callback' => trim(html_entity_decode(isset($callback[1]) ? $callback[1] : '', ENT_QUOTES)), 'page' => $page];
}

/**
 * The customer's browser posts CMI's result back to the shop, then opens the result page.
 *
 * @return mixed[]
 */
function returnToShop(array $fields)
{
    $post = shop('POST', baseUrl() . '/cmi/payment/return', $fields);
    // The result link opens the page once and leaves it for the same page without its token.
    $page = $post['location'] !== '' ? follow(shop('GET', $post['location'])) : ['status' => 0, 'body' => '', 'location' => '', 'headers' => ''];

    return ['post' => $post, 'page' => $page];
}

/**
 * Post fields to the CMI callback as CMI's server.
 *
 * @return mixed[]
 */
function callback(array $fields)
{
    // A result CMI signed is posted as CMI's own server callback would be (serverCopy()).
    // Anything else (tampered, unsigned) is posted as it is.
    $hash = (string) (isset($fields['HASH']) ? $fields['HASH'] : '');
    if ($hash !== '' && hash_equals(cmi_ver3_hash($fields, STORE_KEY), $hash)) {
        $fields = serverCopy($fields);
    }

    return shop('POST', baseUrl() . '/cmi/payment/callback', $fields);
}

/**
 * CMI's server callback of a result: the browser copy's field names, CMI's own rnd and
 * callbackCall=true, signed by CMI. On CMI's platform the browser copy carries callbackCall=true
 * too: only rnd and the signature differ.
 *
 * @param mixed[] $fields
 * @return mixed[]
 */
function serverCopy(array $fields)
{
    unset($fields['HASH']);
    $fields['rnd'] = substr(base64_encode(openssl_random_pseudo_bytes(15)), 0, 20);
    $fields['callbackCall'] = 'true';
    $fields['HASH'] = cmi_ver3_hash($fields, STORE_KEY);

    return $fields;
}

/**
 * Post the copy of CMI's result the customer's browser receives to the callback address.
 *
 * @param mixed[] $fields
 * @return mixed[]
 */
function browserCopyToCallback(array $fields)
{
    return shop('POST', baseUrl() . '/cmi/payment/callback', $fields);
}

/**
 * @param string $oid
 * @return mixed[]
 */
function mockState($oid)
{
    $oid = (string) $oid;
    return at(mock('/mock/state?oid=' . rawurlencode($oid)), 'json') ?: [];
}

/**
 * @param string $oid
 * @return mixed[]
 */
function paymentOp($oid)
{
    $oid = (string) $oid;
    foreach (array_reverse(at(mockState($oid), 'ops') ?: []) as $op) {
        if ($op['type'] === 'S') {
            return $op;
        }
    }

    return [];
}

/**
 * Online credit memo: an amount alone ($adjustment, no item), or every item and the shipping
 * less a fee ($adjustment = 0).
 * @return void
 * @param float $adjustment
 * @param float $fee
 */
function refundOnline(Order $order, $adjustment = 0.0, $fee = 0.0)
{
    $adjustment = (double) $adjustment;
    $fee = (double) $fee;
    $order = order((int) $order->getId());
    $invoice = $order->getInvoiceCollection()->getFirstItem();
    $invoice->setOrder($order);
    if ($adjustment > 0) {
        $qtys = [];
        foreach ($order->getAllItems() as $item) {
            $qtys[(int) $item->getId()] = 0;
        }
        $data = ['qtys' => $qtys, 'shipping_amount' => 0, 'adjustment_positive' => $adjustment];
    } else {
        $data = $fee > 0 ? ['adjustment_negative' => $fee] : [];
    }
    $creditmemo = get(CreditmemoFactory::class)->createByInvoice($invoice, $data);
    get(CreditmemoManagementInterface::class)->refund($creditmemo, false);
}

/**
 * Invoice with Capture Online, as the admin's New Invoice page saves it (its errors shown as they are).
 *
 * @return void
 */
function captureOnline(Order $order)
{
    $order = order((int) $order->getId());
    if (!$order->canInvoice()) {
        throw new \RuntimeException('The order cannot be invoiced.');
    }
    $invoice = get(\Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($order);
    $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_ONLINE);
    $invoice->register();
    $invoice->getOrder()->setIsInProcess(true);
    get(\Magento\Framework\DB\TransactionFactory::class)->create()->addObject($invoice)->addObject($invoice->getOrder())->save();
}

/**
 * @return void
 */
function cancelOrder(Order $order)
{
    fresh();
    get(OrderManagementInterface::class)->cancel((int) $order->getId());
}

/**
 * @return \CMI\Payment\Model\Service\ActionResult
 */
function checkCmi(Order $order)
{
    fresh();

    return get(TransactionManager::class)->check(transaction($order));
}

/**
 * @return string
 */
function attempt(callable $operation)
{
    try {
        $operation();

        return '';
    } catch (\Throwable $e) {
        return $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
    } catch (\Exception $e) {
        return $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
    }
}

// ── Scenarios ───────────────────────────────────────────────────────────────

$scenarios = [];

$scenarios['automatic'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder();
    $t = transaction($order);
    check('order awaiting CMI payment', $order->getState() === Order::STATE_PENDING_PAYMENT && $order->getStatus() === Settings::STATUS_AWAITING, $order->getState() . '/' . $order->getStatus());
    // The bench has e-mails off (Magento then records send_email = 0): what matters is when Magento is asked to send it.
    check('order e-mail held back until CMI answers', !$order->getEmailSent() && $order->getSendEmail() === null);
    check('payment record created at checkout', $t !== null && $t->getPaymentState() === PaymentState::INITIATED);
    $prefix = get(Settings::class)->oidPrefix(1);
    check('order number starts with the Order ID prefix', $prefix !== '' && strpos((string) $order->getIncrementId(), $prefix) === 0, $prefix . ' / ' . $order->getIncrementId());
    check('CMI OrderId = the order number', $t && $t->getOid() === $order->getIncrementId(), $t ? $t->getOid() : '');
    check('170 MAD charged', $t && abs($t->number('amount_charged') - 170.0) < 0.001, $t ? (string) $t->number('amount_charged') : '');
    check('automatic checks planned (Complete Kit)', $t && $t->integer('next_check_at') > time());

    $paid = pay($order, 'approve');
    check('mock accepted the signed form', strpos((string) $paid['page']['body'], 'Mock CMI payment page') !== false, substr((string) $paid['page']['body'], 0, 200));
    check('form: 3-D Secure hosted page, PreAuth', $paid['request']['storetype'] === '3d_pay_hosting' && $paid['request']['TranType'] === 'PreAuth');
    check('form: billing details sent', $paid['request']['BillToName'] === 'Said El Idrissi' && $paid['request']['BillToCountry'] === 'MA' && $paid['request']['tel'] === '+212 600000000', json_encode([$paid['request']['BillToName'], $paid['request']['tel']]));
    check('callback answered ACTION=POSTAUTH', $paid['callback'] === '200 ACTION=POSTAUTH', $paid['callback']);
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('order paid and processing', $order->getState() === Order::STATE_PROCESSING && $order->getStatus() === 'processing' && abs((float) $order->getTotalPaid() - 170.0) < 0.001, $order->getState() . '/' . $order->getStatus() . ' paid ' . $order->getTotalPaid());
    check('one paid invoice', $order->getInvoiceCollection()->count() === 1 && (int) $order->getInvoiceCollection()->getFirstItem()->getState() === \Magento\Sales\Model\Order\Invoice::STATE_PAID);
    check('payment captured (record), capture check planned in 5 minutes', $t->getPaymentState() === PaymentState::CONFIRMED && $t->integer('next_check_at') > time() && $t->integer('next_check_at') <= time() + PaymentState::CAPTURE_CHECK_DELAY);
    check('card recorded (last digits)', $t->cardLastDigits() === '1111' && $t->cardBrand() === 'VISA');
    check('order e-mail sent after payment', $order->getSendEmail() !== null, var_export($order->getSendEmail(), true));

    // The customer's copy carries the same signed fields as CMI's callback (callbackCall=true
    // included, as on CMI's platform), so it is answered as CMI's repeated callback would be. That
    // answer goes to the customer, not to CMI, and must change nothing.
    $before = transaction(order((int) $order->getId()))->getPaymentState();
    $copy = browserCopyToCallback($paid['fields']);
    $after = order((int) $order->getId());
    check('the browser\'s copy posted to the callback address after payment changes nothing (one invoice, same payment state)',
        $after->getInvoiceCollection()->count() === 1 && transaction($after)->getPaymentState() === $before, $copy['status'] . ' ' . $copy['body'] . ', invoices ' . $after->getInvoiceCollection()->count() . ', state ' . transaction($after)->getPaymentState());
    $again = callback($paid['fields']);
    check('repeated callback, capture not verified yet: ACTION=POSTAUTH again', $again['status'] === 200 && $again['body'] === 'ACTION=POSTAUTH', $again['status'] . ' ' . $again['body']);
    check('no second invoice', order((int) $order->getId())->getInvoiceCollection()->count() === 1);
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    get(PendingChecker::class)->check(transaction($order));
    $t = transaction(order((int) $order->getId()));
    check('capture check: CMI confirms the capture', $t->text('trans_stat') === 'C' && $t->integer('next_check_at') === 0, $t->text('trans_stat'));
    $again = callback($paid['fields']);
    check('repeated callback once the capture is verified: APPROVED', $again['body'] === 'APPROVED', $again['body']);
    $tampered = $paid['fields'];
    $tampered['amount'] = '1.00';
    $bad = callback($tampered);
    check('tampered callback refused', $bad['status'] === 400 && $bad['body'] === 'FAILURE', $bad['status'] . ' ' . $bad['body']);
    $unsigned = $paid['fields'];
    unset($unsigned['HASH']);
    check('unsigned callback refused', callback($unsigned)['status'] === 400);

    $back = returnToShop($paid['fields']);
    check('customer return redirected to the result page', strpos($back['post']['location'], '/cmi/payment/result') !== false, $back['post']['status'] . ' ' . $back['post']['location']);
    check('result page: payment successful', $back['page']['status'] === 200 && strpos($back['page']['body'], 'cmi-payment-result') !== false && strpos($back['page']['body'], 'data-state="confirmed"') !== false, (string) $back['page']['status']);
    newBrowser();
    $wrongKey = follow(shop('GET', preg_replace('/key=[A-Za-z0-9_-]+/', 'key=' . str_repeat('A', 43), $back['post']['location'])));
    check('result page refused with a wrong key', strpos($wrongKey['body'], 'cmi-payment-result') === false, (string) $wrongKey['status']);

    $error = attempt(static function () use ($order) {
        refundOnline($order, 50.0);
    });
    $t = transaction(order((int) $order->getId()));
    check('partial refund (50 MAD) made on CMI', $error === '' && abs($t->number('refunded') - 50.0) < 0.001 && $t->getPaymentState() === PaymentState::CONFIRMED, $error);
    check('after a partial refund: status Partially refunded', order((int) $order->getId())->getStatus() === Settings::STATUS_PARTIALLY_REFUNDED, order((int) $order->getId())->getStatus());
    $gridState = get(\Magento\Framework\App\ResourceConnection::class)->getConnection()->fetchOne('SELECT cmi_state FROM sales_order_grid WHERE entity_id = ?', [(int) $order->getId()]);
    check('orders grid: CMI payment Partially refunded', $gridState === 'partially_refunded', (string) $gridState);
    $error = attempt(static function () use ($order) {
        refundOnline($order, 0.0, 50.0);
    });
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('refund of the rest: fully refunded', $error === '' && abs($t->number('refunded') - 170.0) < 0.001 && $t->getPaymentState() === PaymentState::REFUNDED, $error . ' refunded ' . $t->number('refunded'));
    check('order closed after full refund', $order->getState() === Order::STATE_CLOSED, $order->getState());
    $credits = 0;
    foreach (at(mockState($t->getOid()), 'ops') ?: [] as $op) {
        $credits += $op['type'] === 'C' ? (int) $op['amount'] : 0;
    }
    check('CMI refunded 170.00 MAD in total', $credits === 17000, (string) $credits);
};

$scenarios['manual'] = static function () {
    setting('confirmation_mode', 'manual');
    $order = placeOrder();
    $paid = pay($order, 'approve');
    check('manual: callback answered APPROVED', $paid['callback'] === '200 APPROVED', $paid['callback']);
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('pre-authorized: status to confirm, not paid', $order->getStatus() === Settings::STATUS_PREAUTHORIZED && (float) $order->getTotalPaid() === 0.0 && $t->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED, $order->getStatus());
    $auth = $order->getPayment()->getAuthorizationTransaction();
    check('open authorization in Magento', $auth && !$auth->getIsClosed());
    check('mock: pre-authorization only', (at(paymentOp($t->getOid()), 'stat') ?: '') === 'A');

    $error = attempt(static function () use ($order) {
        captureOnline($order);
    });
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('Invoice > Capture Online confirms on CMI', $error === '' && $t->getPaymentState() === PaymentState::CONFIRMED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'C', $error);
    check('order paid with the status after capture', abs((float) $order->getTotalPaid() - 170.0) < 0.001 && $order->getStatus() === 'processing', $order->getStatus());
    $error = attempt(static function () use ($order) {
        captureOnline($order);
    });
    check('second capture refused by Magento', $error !== '');

    // Cancel of a pre-authorized order voids it on CMI.
    $other = placeOrder();
    pay($other, 'approve');
    $error = attempt(static function () use ($other) {
        cancelOrder($other);
    });
    $other = order((int) $other->getId());
    $t = transaction($other);
    check('Cancel voids the pre-authorization on CMI', $error === '' && $other->getState() === Order::STATE_CANCELED && $t->getPaymentState() === PaymentState::VOIDED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'V', $error . ' ' . $other->getState());

    setting('confirmation_mode', 'automatic');
};

$scenarios['decline'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder();
    $declined = pay($order, 'decline');
    check('declined: callback answered APPROVED', $declined['callback'] === '200 APPROVED', $declined['callback']);
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('order waits with status CMI payment declined', $order->getState() === Order::STATE_PENDING_PAYMENT && $order->getStatus() === Settings::STATUS_DECLINED && $t->getPaymentState() === PaymentState::FAILED, $order->getStatus());
    $back = returnToShop($declined['fields']);
    check('result page offers Pay again', strpos($back['page']['body'], 'id="cmi-pay-again"') !== false, (string) $back['page']['status']);
    $retryPage = submitForm($back['page']['body'], 'cmi-pay-again');
    $retryBody = html_entity_decode($retryPage['body'], ENT_QUOTES | ENT_HTML5);
    check('Pay again opens the signed form to CMI', $retryPage['status'] === 200 && strpos($retryBody, 'id="cmi-payment-form"') !== false && strpos($retryBody, 'localhost:8090/fim/est3Dgate') !== false, $retryPage['status'] . ' ' . substr(strip_tags($retryBody), 0, 300));
    check('the new attempt restarted the checks', transaction(order((int) $order->getId()))->getPaymentState() === PaymentState::INITIATED);
    $paid = pay(order((int) $order->getId()), 'approve');
    check('approved on the second attempt', $paid['callback'] === '200 ACTION=POSTAUTH', $paid['callback']);
    $late = callback($declined['fields']);
    $order = order((int) $order->getId());
    check('late decline ignored', $late['body'] === 'APPROVED' && $order->getState() === Order::STATE_PROCESSING && transaction($order)->getPaymentState() === PaymentState::CONFIRMED, $late['body']);
};

// CMI's server callback never reaches the shop (e.g. a shop on localhost): the customer's signed
// return records the result.
$scenarios['browser-first'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder();
    $paid = pay($order, 'approve', true);
    $t = transaction(order((int) $order->getId()));
    check('lost callback: CMI only pre-authorized', (at(paymentOp($t->getOid()), 'stat') ?: '') === 'A');
    $back = returnToShop($paid['fields']);
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('automatic: the return captures through the API, order paid', $order->getState() === Order::STATE_PROCESSING && abs((float) $order->getTotalPaid() - 170.0) < 0.001
        && $t->getPaymentState() === PaymentState::CONFIRMED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'C' && $order->getInvoiceCollection()->count() === 1, $order->getState() . ' ' . $t->getPaymentState());
    check('result page: payment successful', strpos($back['page']['body'], 'data-state="confirmed"') !== false, (string) $back['page']['status']);
    $late = callback($paid['fields']);
    check('CMI\'s callback afterwards: APPROVED, still one invoice', $late['body'] === 'APPROVED' && order((int) $order->getId())->getInvoiceCollection()->count() === 1, $late['body']);
    check('second return: nothing changes', returnToShop($paid['fields'])['post']['status'] === 302 && order((int) $order->getId())->getInvoiceCollection()->count() === 1);

    setting('confirmation_mode', 'manual');
    try {
        $preauth = placeOrder();
        returnToShop(pay($preauth, 'approve', true)['fields']);
        $preauth = order((int) $preauth->getId());
        check('manual: the return records the pre-authorization', $preauth->getStatus() === Settings::STATUS_PREAUTHORIZED && transaction($preauth)->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED
            && (float) $preauth->getTotalPaid() === 0.0, $preauth->getStatus());
    } finally {
        setting('confirmation_mode', 'automatic');
    }

    $declined = placeOrder();
    $back = returnToShop(pay($declined, 'decline', true)['fields']);
    $declined = order((int) $declined->getId());
    check('declined: the return records it (CMI payment declined)', $declined->getStatus() === Settings::STATUS_DECLINED && transaction($declined)->getPaymentState() === PaymentState::FAILED, $declined->getStatus());
    check('declined: result page offers Pay again', strpos($back['page']['body'], 'id="cmi-pay-again"') !== false);
    $history = count($declined->getStatusHistories());
    returnToShop(pay(order((int) $declined->getId()), 'decline', true)['fields']);
    check('declined again: nothing more recorded while still declined', count(order((int) $declined->getId())->getStatusHistories()) === $history);

    setting('kit', 'standard');
    try {
        $standard = placeOrder();
        returnToShop(pay($standard, 'approve', true)['fields']);
        $standard = order((int) $standard->getId());
        check('Standard Kit: the return records a pre-authorization to capture in the back office', $standard->getStatus() === Settings::STATUS_PREAUTHORIZED
            && transaction($standard)->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED, $standard->getStatus());
    } finally {
        setting('kit', 'complete');
    }
};

$scenarios['cancel'] = static function () {
    $order = placeOrder();
    // CMI's shopurl: the Cancel link of CMI's payment page.
    $link = get(PaymentRequest::class)->formFields(transaction($order), $order)['shopurl'];
    newBrowser();
    $wrong = shop('GET', preg_replace('/key=[A-Za-z0-9_-]+/', 'key=' . str_repeat('B', 43), $link));
    check('cancel link with a wrong key does nothing', $wrong['status'] === 302 && order((int) $order->getId())->getState() === Order::STATE_PENDING_PAYMENT, (string) $wrong['status']);
    $page = shop('GET', $link);
    check('Cancel on CMI\'s page asks the customer to confirm, and cancels nothing yet', $page['status'] === 200 && strpos($page['body'], 'id="cmi-cancel-form"') !== false
        && order((int) $order->getId())->getState() === Order::STATE_PENDING_PAYMENT, (string) $page['status']);
    $cancel = submitForm($page['body'], 'cmi-cancel-form');
    $order = order((int) $order->getId());
    check('confirmed: the unpaid order is cancelled', $order->getState() === Order::STATE_CANCELED && transaction($order)->getPaymentState() === PaymentState::CLIENT_CANCELLED, $cancel['status'] . ' ' . $order->getState());

    $paidOrder = placeOrder();
    $paidLink = get(PaymentRequest::class)->formFields(transaction($paidOrder), $paidOrder)['shopurl'];
    pay(order((int) $paidOrder->getId()), 'approve');
    $after = shop('GET', $paidLink);
    check('Cancel after payment does not cancel', order((int) $paidOrder->getId())->getState() === Order::STATE_PROCESSING && strpos($after['body'], 'cmi-cancel-form') === false, (string) $after['status']);
};

$scenarios['foreign'] = static function () {
    setting('confirmation_mode', 'manual');
    $order = placeOrder();
    $t = transaction($order);
    mock('/mock/seed', ['oid' => $t->getOid(), 'amount' => 9900, 'days_ago' => 30]);
    $result = checkCmi($order);
    check('Check CMI: another website\'s payment is reported', $result->code === 'FOREIGN', $result->code . ' ' . $result->message);
    check('the order still waits for its payment', order((int) $order->getId())->getState() === Order::STATE_PENDING_PAYMENT);
    setting('confirmation_mode', 'automatic');
};

$scenarios['pending'] = static function () {
    setting('confirmation_mode', 'automatic');
    // Lost callback: the customer paid, CMI never reached the shop.
    $order = placeOrder();
    pay($order, 'approve', true);
    $t = transaction($order);
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    fresh();
    get(PendingChecker::class)->check(transaction($order));
    $order = order((int) $order->getId());
    check('automatic check finds the pre-authorization', $order->getStatus() === Settings::STATUS_PREAUTHORIZED && transaction($order)->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED, $order->getStatus());

    // Abandoned: never paid, last check.
    $abandoned = placeOrder();
    $t = transaction($abandoned);
    $t->setData('next_check_at', time() - 1)->setData('pending_checks', 2);
    get(TransactionRepository::class)->save($t);
    fresh();
    get(PendingChecker::class)->check(transaction($abandoned));
    $abandoned = order((int) $abandoned->getId());
    check('abandoned order cancelled at the last check', $abandoned->getState() === Order::STATE_CANCELED && transaction($abandoned)->integer('next_check_at') === 0, $abandoned->getState());

    // First check of an unpaid order: nothing changes, next check planned.
    $waiting = placeOrder();
    $t = transaction($waiting);
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    fresh();
    get(PendingChecker::class)->check(transaction($waiting));
    $t = transaction(order((int) $waiting->getId()));
    check('first check without payment: next one planned', order((int) $waiting->getId())->getState() === Order::STATE_PENDING_PAYMENT && $t->integer('pending_checks') === 1 && $t->integer('next_check_at') > time() + 3000);
};

$scenarios['back-office'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder();
    pay($order, 'approve');
    $t = transaction(order((int) $order->getId()));
    mock('/mock/back-office', ['oid' => $t->getOid(), 'action' => 'refund', 'amount' => 3000]);
    $error = attempt(static function () use ($order) {
        refundOnline($order, 20.0);
    });
    check('refund blocked until the back-office refund is recorded', stripos($error, 'Check CMI') !== false, $error);
    $result = checkCmi($order);
    $t = transaction(order((int) $order->getId()));
    check('Check CMI records the 30 MAD back-office refund', $result->code === 'PARTIALLY_REFUNDED' && abs($t->number('refunded') - 30.0) < 0.001, $result->code . ' ' . $t->number('refunded'));
    $error = attempt(static function () use ($order) {
        refundOnline($order, 20.0);
    });
    $t = transaction(order((int) $order->getId()));
    check('then a refund from Magento works', $error === '' && abs($t->number('refunded') - 50.0) < 0.001, $error);

    // Captured in the CMI back office while Magento holds a pre-authorization.
    setting('confirmation_mode', 'manual');
    $preauth = placeOrder();
    pay($preauth, 'approve');
    mock('/mock/back-office', ['oid' => transaction($preauth)->getOid(), 'action' => 'capture']);
    $result = checkCmi($preauth);
    $preauth = order((int) $preauth->getId());
    check('capture made in the CMI back office: order invoiced and paid', $result->code === 'APPROVED' && abs((float) $preauth->getTotalPaid() - 170.0) < 0.001, $result->code . ' paid ' . $preauth->getTotalPaid());
    $auth = $preauth->getPayment()->getAuthorizationTransaction();
    check('Magento\'s authorization closed', !$auth || (bool) $auth->getIsClosed());
    setting('confirmation_mode', 'automatic');
};

$scenarios['currency'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder(['currency' => 'EUR']);
    $t = transaction($order);
    check('EUR order charged in MAD from the base amount', $order->getOrderCurrencyCode() === 'EUR' && abs($t->number('amount_charged') - 170.0) < 0.001 && $t->text('order_currency') === 'EUR', $order->getOrderCurrencyCode() . ' ' . $t->number('amount_charged'));
    $paid = pay($order, 'approve');
    // No amountCur / symbolCur any more: CMI does not sign field names, and that smaller number,
    // sorted before "clientid", could be renamed into the amount CMI charges.
    check('form: the MAD amount only (no other amount CMI could be made to charge)', $paid['request']['currency'] === '504' && $paid['request']['amount'] === '170.00'
        && !isset($paid['request']['amountCur']) && !isset($paid['request']['symbolCur']), json_encode([$paid['request']['amount'], (isset($paid['request']['amountCur']) ? $paid['request']['amountCur'] : '')]));
    check('EUR order paid', $paid['callback'] === '200 ACTION=POSTAUTH', $paid['callback']);
    $error = attempt(static function () use ($order) {
        refundOnline($order, 54.0);
    });
    $t = transaction(order((int) $order->getId()));
    check('credit memo of 54 MAD (base) refunds 54 MAD', $error === '' && abs($t->number('refunded') - 54.0) < 0.001, $error . ' ' . $t->number('refunded'));
};

$scenarios['names'] = static function () {
    $error = attempt(static function () {
        placeOrder(['firstname' => 'محمد', 'lastname' => 'العلوي']);
    });
    check('a name in Arabic letters only is refused at checkout', stripos($error, 'Latin') !== false, $error);
};

$scenarios['availability'] = static function () {
    $method = get(\Magento\Payment\Helper\Data::class)->getMethodInstance(Settings::METHOD_CODE);
    $quote = make(Quote::class);
    $quote->setStoreId(1)->setQuoteCurrencyCode('MAD')->setBaseCurrencyCode('MAD')->setGrandTotal(100)->setBaseGrandTotal(100);
    check('CMI offered for a MAD cart', $method->isAvailable($quote));
    setting('active', '0');
    check('not offered when disabled', !$method->isAvailable($quote));
    setting('active', '1');
};

$scenarios['standard-kit'] = static function () {
    setting('kit', 'standard');
    try {
        setting('confirmation_mode', 'automatic');
        $order = placeOrder();
        check('Standard Kit: no automatic checks', transaction($order)->integer('next_check_at') === 0);
        $paid = pay($order, 'approve');
        $order = order((int) $order->getId());
        check('Standard Kit: the callback captures', $paid['callback'] === '200 ACTION=POSTAUTH' && $order->getState() === Order::STATE_PROCESSING, $paid['callback']);
        $error = attempt(static function () use ($order) {
            refundOnline($order, 10.0);
        });
        check('Standard Kit: online refund refused with guidance', stripos($error, 'Refund Offline') !== false, $error);
        check('Standard Kit: nothing sent to CMI', !array_filter(at(mockState(transaction($order)->getOid()), 'ops') ?: [], static function (array $op) {
            return $op['type'] === 'C';
        }));

        setting('confirmation_mode', 'manual');
        $preauth = placeOrder();
        pay($preauth, 'approve');
        $error = attempt(static function () use ($preauth) {
            captureOnline($preauth);
        });
        check('Standard Kit: Capture Online refused with guidance', stripos($error, 'Capture Offline') !== false, $error);
        $error = attempt(static function () use ($preauth) {
            cancelOrder($preauth);
        });
        $preauth = order((int) $preauth->getId());
        check('Standard Kit: Cancel cancels in Magento only', $error === '' && $preauth->getState() === Order::STATE_CANCELED && (at(paymentOp(transaction($preauth)->getOid()), 'stat') ?: '') === 'A', $error);
    } finally {
        setting('kit', 'complete');
        setting('confirmation_mode', 'automatic');
    }
};

$scenarios['void'] = static function () {
    setting('confirmation_mode', 'manual');
    try {
        $order = placeOrder();
        pay($order, 'approve');
        $order = order((int) $order->getId());
        // What the order page's Void button does.
        $error = attempt(static function () use ($order) {
            $order->getPayment()->void(new \Magento\Framework\DataObject());
            get(\Magento\Sales\Api\OrderRepositoryInterface::class)->save($order);
        });
        $order = order((int) $order->getId());
        $t = transaction($order);
        $auth = $order->getPayment()->getAuthorizationTransaction();
        check('Void voids the pre-authorization on CMI', $error === '' && $t->getPaymentState() === PaymentState::VOIDED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'V', $error);
        check('Magento\'s authorization closed by Void', !$auth || (bool) $auth->getIsClosed());
        check('the order can then be cancelled', attempt(static function () use ($order) {
            cancelOrder($order);
        }) === '' && order((int) $order->getId())->getState() === Order::STATE_CANCELED);
    } finally {
        setting('confirmation_mode', 'automatic');
    }
};

$scenarios['late-approval'] = static function () {
    setting('confirmation_mode', 'automatic');
    $order = placeOrder();
    $request = get(PaymentRequest::class)->formFields(transaction($order), $order);
    cancelOrder($order);
    // The customer was still on CMI's page and paid after the cancellation.
    mock('/fim/est3Dgate', $request, false);
    $result = mock('/mock/pay', ['oid' => transaction($order)->getOid(), 'outcome' => 'approve'], false);
    preg_match('/id="callback">Callback answer: <b>([^<]*)</', $result['body'], $callback);
    $order = order((int) $order->getId());
    $t = transaction($order);
    check('approval after cancellation not captured', trim(isset($callback[1]) ? $callback[1] : '') === '200 APPROVED' && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'A', isset($callback[1]) ? $callback[1] : '');
    check('order stays cancelled, payment to void', $order->getState() === Order::STATE_CANCELED && $t->getPaymentState() === PaymentState::PRE_CONFIRMATION_REQUIRED);
    $void = get(TransactionManager::class)->void($t);
    check('Void at CMI voids it', $void->success && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'V', $void->message);
};

$scenarios['pay-again-account'] = static function () {
    $registry = get(\Magento\Framework\Registry::class);
    $block = make(\CMI\Payment\Block\PayAgain::class);
    $declined = placeOrder();
    pay($declined, 'decline');
    $registry->unregister('current_order');
    $registry->register('current_order', order((int) $declined->getId()));
    check('account order details: Pay again for a declined payment', strpos($block->getRetryUrl(), '/cmi/payment/retry') !== false);
    $paid = placeOrder();
    pay($paid, 'approve');
    $registry->unregister('current_order');
    $registry->register('current_order', order((int) $paid->getId()));
    check('no Pay again once paid', $block->getRetryUrl() === '');
    $registry->unregister('current_order');
};

$scenarios['replay'] = static function () {
    setting('confirmation_mode', 'automatic');
    // CMI's callback did not reach the shop; the customer posts their own signed result to it.
    $order = placeOrder();
    $browser = pay($order, 'approve', true)['fields'];
    $first = callback($browser);
    $t = transaction(order((int) $order->getId()));
    check('customer\'s copy first: recorded, capture check planned', $first['body'] === 'ACTION=POSTAUTH' && $t->getPaymentState() === PaymentState::CONFIRMED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'A', $first['body']);
    // CMI's own callback afterwards is answered ACTION=POSTAUTH too, so CMI captures.
    $cmi = at(mock('/mock/callback?oid=' . rawurlencode($t->getOid())), 'json') ?: [];
    check('CMI\'s own callback afterwards: ACTION=POSTAUTH, CMI captures', (isset($cmi['body']) ? $cmi['body'] : '') === 'ACTION=POSTAUTH' && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'C', json_encode($cmi));
    check('still one invoice', order((int) $order->getId())->getInvoiceCollection()->count() === 1);

    // CMI never receives ACTION=POSTAUTH: the capture check captures through the API.
    $lost = placeOrder();
    callback(pay($lost, 'approve', true)['fields']);
    $t = transaction(order((int) $lost->getId()));
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    get(PendingChecker::class)->check(transaction($lost));
    $t = transaction(order((int) $lost->getId()));
    check('capture check: only pre-authorized on CMI, captured through the API', (at(paymentOp($t->getOid()), 'stat') ?: '') === 'C' && $t->text('trans_stat') === 'C' && $t->integer('next_check_at') === 0, ($t->text('trans_stat') ?: '-') . ' ' . (at(paymentOp($t->getOid()), 'stat') ?: '-'));

    // Voided on CMI meanwhile: the invoiced order is put on hold.
    $voided = placeOrder();
    callback(pay($voided, 'approve', true)['fields']);
    $t = transaction(order((int) $voided->getId()));
    mock('/mock/back-office', ['oid' => $t->getOid(), 'action' => 'void']);
    $t->setData('next_check_at', time() - 1);
    get(TransactionRepository::class)->save($t);
    get(PendingChecker::class)->check(transaction($voided));
    $voided = order((int) $voided->getId());
    check('capture check: not captured on CMI, order put on hold', $voided->getState() === Order::STATE_HOLDED && transaction($voided)->integer('next_check_at') === 0, $voided->getState());
};

$scenarios['encoded-oid'] = static function () {
    $order = placeOrder();
    $fields = serverCopy(pay($order, 'approve', true)['fields']);
    $oid = (string) $fields['oid'];
    $fields['oid'] = substr($oid, 0, -1) . '&#' . ord(substr($oid, -1)) . ';';
    check('entity-encoded OrderId: signature still valid', \CMI\Payment\Model\Protocol\CmiProtocol::isValidCallback($fields, STORE_KEY));
    // The raw value would have been cleaned to another OrderId ("...&#51;" -> "...51"); the
    // module uses the signed (decoded) value, i.e. this order's own OrderId.
    $answer = callback($fields);
    check('entity-encoded OrderId resolves to the signed OrderId only', $answer['body'] === 'ACTION=POSTAUTH' && order((int) $order->getId())->getState() === Order::STATE_PROCESSING && get(TransactionRepository::class)->findByOid(\CMI\Payment\Model\Protocol\CmiProtocol::sanitizeOid($fields['oid'])) === null, $answer['status'] . ' ' . $answer['body']);
    $fields['oid'] = $oid . '&lt;';
    check('OrderId that is not well-formed once decoded: refused', callback($fields)['status'] === 400);
};

$scenarios['test-mode'] = static function () {
    // The bench runs on the test platform (environment = test).
    $config = make(\CMI\Payment\Model\Ui\ConfigProvider::class)->getConfig()['payment'][Settings::METHOD_CODE];
    check('checkout: test mode shown to the customer', $config['testMode'] === true);
    $order = placeOrder();
    pay($order, 'approve');
    $comments = implode(' ', array_map(static function ($item) {
        return (string) $item->getComment();
    }, order((int) $order->getId())->getStatusHistories()));
    check('order paid in test mode says it is not a real payment', strpos($comments, 'TEST') !== false, $comments);
    $message = make(\CMI\Payment\Model\Notification\TestModeMessage::class);
    check('admin system message while in test mode', $message->isDisplayed() && strpos($message->getText(), 'test platform') !== false);
    setting('environment', 'production');
    try {
        check('no system message in production', !make(\CMI\Payment\Model\Notification\TestModeMessage::class)->isDisplayed());
        check('checkout: no test notice in production', make(\CMI\Payment\Model\Ui\ConfigProvider::class)->getConfig()['payment'][Settings::METHOD_CODE]['testMode'] === false);
    } finally {
        setting('environment', 'test');
    }
};

$scenarios['settings-hosts'] = static function () {
    // app/etc/env.php as the deployment would write it (given to the policy here: writing the
    // file's "system" section during a run would make Magento ask for app:config:import).
    $deployment = static function (array $env) {
        return new \CMI\Payment\Model\Config\UrlPolicy(new \Magento\Framework\App\DeploymentConfig(get(\Magento\Framework\App\DeploymentConfig\Reader::class), $env));
    };
    $save = static function ($url, \CMI\Payment\Model\Config\UrlPolicy $policy) {
        $field = make(\CMI\Payment\Model\Config\Backend\HttpsUrl::class, ['urlPolicy' => $policy]);
        $field->setPath('payment/cmiecom/api_url')->setValue($url);

        return attempt(static function () use ($field) {
            $field->beforeSave();
        });
    };
    $none = $deployment(['cmi_payment' => ['allowed_hosts' => []]]);
    check('CMI\'s API address accepted', $save('https://payment.cmi.co.ma/fim/api', $none) === '');
    check('another https host refused', stripos($save('https://evil.example/fim/api', $none), 'cmi.co.ma') !== false);
    check('look-alike host refused', $save('https://payment.cmi.co.ma.evil.example/fim/api', $none) !== '');
    check('plain http refused', stripos($save('http://payment.cmi.co.ma/fim/api', $none), 'https://') !== false);
    check('CMI host on another port refused', $save('https://payment.cmi.co.ma:8443/fim/api', $none) !== '');
    check('address with a user name refused', $save('https://user:pass@payment.cmi.co.ma/fim/api', $none) !== '');
    setting('allow_custom_hosts', '1');
    try {
        check('the database alone never allows another host', $save('https://cmi.test/fim/api', $deployment(['cmi_payment' => ['allowed_hosts' => []]])) !== '');
    } finally {
        get(\Magento\Framework\App\ResourceConnection::class)->getConnection()->delete(
            get(\Magento\Framework\App\ResourceConnection::class)->getTableName('core_config_data'),
            ['path = ?' => 'payment/cmiecom/allow_custom_hosts']
        );
    }
    $custom = $deployment(['cmi_payment' => ['allowed_hosts' => []], 'system' => ['default' => ['payment' => ['cmiecom' => ['allow_custom_hosts' => '1']]]]]);
    check('another host accepted once app/etc/env.php allows custom hosts', $save('https://cmi.test/fim/api', $custom) === '');
    check('... still over https only', $save('http://cmi.test/fim/api', $custom) !== '');
    $listed = $deployment(['cmi_payment' => ['allowed_hosts' => ['cmi.test']]]);
    check('a host app/etc/env.php lists is accepted', $save('https://cmi.test/fim/api', $listed) === '');
    check('... over https on port 443 only', $save('https://cmi.test:8443/fim/api', $listed) !== '' && $save('http://cmi.test/fim/api', $listed) !== '');
    $origin = $deployment(['cmi_payment' => ['allowed_hosts' => ['http://localhost:8090']]]);
    check('an origin app/etc/env.php lists (test bench) is accepted as it is', $save('http://localhost:8090/fim/api', $origin) === '' && $save('http://localhost:8091/fim/api', $origin) !== '');
};

// CMI actions of the orders grid and of the CMI tab: Confirm, Refund (partial, rest, everything), Void.
$scenarios['admin-actions'] = static function () {
    $actions = get(\CMI\Payment\Model\Service\AdminActions::class);
    check('actions by payment state', \CMI\Payment\Model\Service\AdminActions::forState(PaymentState::PRE_CONFIRMATION_REQUIRED, true) === ['check', 'confirm', 'void']
        && \CMI\Payment\Model\Service\AdminActions::forState(PaymentState::CONFIRMED, true) === ['check', 'refund']
        && \CMI\Payment\Model\Service\AdminActions::forState(PaymentState::INITIATED, true) === ['check']
        && \CMI\Payment\Model\Service\AdminActions::forState(PaymentState::CONFIRMED, false) === []);

    setting('confirmation_mode', 'manual');
    $order = placeOrder();
    pay($order, 'approve');
    $id = (int) $order->getId();
    $error = attempt(static function () use ($actions, $id) {
        $actions->confirm(order($id), transaction(order($id)));
    });
    $order = order($id);
    $t = transaction($order);
    check('Confirm: captured on CMI, order invoiced and paid', $error === '' && $t->getPaymentState() === PaymentState::CONFIRMED
        && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'C' && abs((float) $order->getTotalPaid() - 170.0) < 0.001 && $order->getInvoiceCollection()->getSize() === 1, $error);
    check('Confirm refused once captured', attempt(static function () use ($actions, $id) {
        $actions->confirm(order($id), transaction(order($id)));
    }) !== '');

    $error = attempt(static function () use ($actions, $id) {
        $actions->refund(order($id), transaction(order($id)), 50.0, 'Partial refund');
    });
    $order = order($id);
    $t = transaction($order);
    check('Refund 50: credit memo of 50, refunded on CMI', $error === '' && abs((float) $order->getBaseTotalRefunded() - 50.0) < 0.001
        && abs($t->balance()['refunded'] - 50.0) < 0.001 && $t->getPaymentState() === PaymentState::CONFIRMED, $error);
    check('120 can still be refunded', abs($actions->refundable($order) - 120.0) < 0.001, (string) $actions->refundable($order));
    check('status Partially refunded', $order->getStatus() === Settings::STATUS_PARTIALLY_REFUNDED && $order->getState() === Order::STATE_PROCESSING, $order->getState() . '/' . $order->getStatus());
    check('Refund over the remaining amount refused', attempt(static function () use ($actions, $id) {
        $actions->refund(order($id), transaction(order($id)), 500.0);
    }) !== '');
    $error = attempt(static function () use ($actions, $id) {
        $actions->refund(order($id), transaction(order($id)), 120.0);
    });
    $order = order($id);
    $t = transaction($order);
    check('Refund of the rest: fully refunded on CMI', $error === '' && $t->getPaymentState() === PaymentState::REFUNDED
        && abs((float) $order->getBaseTotalRefunded() - 170.0) < 0.001, $error . ' ' . $t->getPaymentState());
    check('fully refunded by amounts: order closed', $order->getState() === Order::STATE_CLOSED && $order->getStatus() === 'closed', $order->getState() . '/' . $order->getStatus());

    $other = placeOrder();
    pay($other, 'approve');
    $otherId = (int) $other->getId();
    $error = attempt(static function () use ($actions, $otherId) {
        $actions->void(order($otherId), transaction(order($otherId)));
    });
    $other = order($otherId);
    $t = transaction($other);
    check('Void: voided on CMI and order cancelled', $error === '' && $t->getPaymentState() === PaymentState::VOIDED
        && $other->getState() === Order::STATE_CANCELED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'V', $error . ' ' . $other->getState());

    setting('confirmation_mode', 'automatic');
    $third = placeOrder();
    pay($third, 'approve');
    $thirdId = (int) $third->getId();
    $error = attempt(static function () use ($actions, $thirdId) {
        $actions->refund(order($thirdId), transaction(order($thirdId)), 170.0);
    });
    $third = order($thirdId);
    $t = transaction($third);
    $refundedQty = 0.0;
    foreach ($third->getAllItems() as $item) {
        $refundedQty += (float) $item->getQtyRefunded();
    }
    check('Refund of everything at once: items refunded, order closed', $error === '' && $t->getPaymentState() === PaymentState::REFUNDED
        && $third->getState() === Order::STATE_CLOSED && $refundedQty > 0, $error . ' ' . $third->getState());
};

// Status after capture: the choices, "Custom" (created, renamed) and the status of a captured order;
// without an Order ID prefix, the OrderId is the order number.
$scenarios['captured-status'] = static function () {
    $statuses = get(\CMI\Payment\Model\Service\OrderStatuses::class);
    $options = array_column(get(\CMI\Payment\Model\Source\CapturedStatus::class)->toOptionArray(), 'value');
    check('choices: Processing, Paid, Delivered, Waiting CMI validation ... Custom',
        array_slice($options, 0, 4) === ['processing', 'cmi_paid', 'cmi_delivered', 'cmi_awaiting_validation'] && end($options) === 'cmi_custom'
        && !in_array('fraud', $options, true), implode(',', $options));
    $db = get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
    $db->delete('sales_order_status_state', ['status = ?' => Settings::STATUS_CUSTOM]);
    $db->delete('sales_order_status', ['status = ?' => Settings::STATUS_CUSTOM]);
    $save = static function ($value, $name = '') {
        $value = (string) $value;
        $name = (string) $name;
        $model = make(\CMI\Payment\Model\Config\Backend\CapturedStatus::class);
        $model->setPath('payment/cmiecom/order_status')->setValue($value)->setData('fieldset_data', ['custom_status_label' => $name]);
        $model->beforeSave();
    };
    check('Custom without a name refused', attempt(static function () use ($save) {
        $save(Settings::STATUS_CUSTOM);
    }) !== '');
    $save(Settings::STATUS_CUSTOM, 'Payé par carte (CMI)');
    $state = $db->fetchOne($db->select()->from('sales_order_status_state', ['state'])->where('status = ?', Settings::STATUS_CUSTOM));
    check('Custom creates the status in the Processing state', $statuses->label(Settings::STATUS_CUSTOM) === 'Payé par carte (CMI)' && $state === 'processing', (string) $statuses->label(Settings::STATUS_CUSTOM));
    $save(Settings::STATUS_CUSTOM, 'Paid by card');
    check('Custom renames it', $statuses->label(Settings::STATUS_CUSTOM) === 'Paid by card');
    $save(Settings::STATUS_DELIVERED);
    check('Delivered created when chosen', $statuses->label(Settings::STATUS_DELIVERED) === 'Delivered');

    setting('order_status', Settings::STATUS_CUSTOM);
    $order = placeOrder();
    pay($order, 'approve');
    $order = order((int) $order->getId());
    check('captured order: custom status', $order->getStatus() === Settings::STATUS_CUSTOM && $order->getState() === Order::STATE_PROCESSING, $order->getStatus());

    setting('order_status', Settings::STATUS_DELIVERED);
    setting('confirmation_mode', 'manual');
    $prefix = get(Settings::class)->oidPrefix(1);
    setting('oid_prefix', '');
    $other = placeOrder();
    pay($other, 'approve');
    $otherId = (int) $other->getId();
    check('no prefix: the CMI OrderId is the order number', transaction(order($otherId))->getOid() === order($otherId)->getIncrementId(), transaction(order($otherId))->getOid());
    get(\CMI\Payment\Model\Service\AdminActions::class)->confirm(order($otherId), transaction(order($otherId)));
    check('confirmed later: status after capture', order($otherId)->getStatus() === Settings::STATUS_DELIVERED, order($otherId)->getStatus());

    setting('oid_prefix', $prefix);
    setting('order_status', 'processing');
    setting('confirmation_mode', 'automatic');
};

// ── Run ─────────────────────────────────────────────────────────────────────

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
    } catch (\Exception $e) {
        check("$name ran to the end", false, get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    }
}
echo sprintf("\n%d checks passed, %d failed.\n", $results['passed'], count($results['failed']));
exit($results['failed'] ? 1 : 0);
