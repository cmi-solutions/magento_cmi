<?php

/**
 * Unit tests of the module's Magento-independent rules.
 *
 * Run with: php tests/run-tests.php
 * They load the module's own classes (not copies), so a change to a rule fails here.
 */

spl_autoload_register(static function ($class) {
    $class = (string) $class;
    $prefix = 'CMI\\Payment\\';
    if (strpos($class, $prefix) === 0) {
        $file = __DIR__ . '/../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use CMI\Payment\Model\Payment\Amounts;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Payment\TransactionGuard;
use CMI\Payment\Model\Protocol\ApiException;
use CMI\Payment\Model\Protocol\ApiResponseParser;
use CMI\Payment\Model\Protocol\CmiProtocol;

$passed = 0;
$failures = [];

/**
 * @return void
 * @param string $label
 * @param bool $condition
 */
function check($label, $condition)
{
    $label = (string) $label;
    $condition = (bool) $condition;
    global $passed, $failures;
    if ($condition) {
        ++$passed;
    } else {
        $failures[] = $label;
    }
}

/**
 * @return void
 * @param string $label
 */
function same($label, $expected, $actual)
{
    $label = (string) $label;
    global $passed, $failures;
    if ($expected === $actual) {
        ++$passed;
    } else {
        $failures[] = $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

// ── 1. Signatures ──────────────────────────────────────────────────────────────
// Known answers computed with CMI's PHP examples (2.SendData.php for the request, callback.php
// for the callback): natural order, "|" and "\" escaped, HTML entities decoded.
$key = 'Key|With\\Pipe';
$request = [
    'clientid' => '600000000', 'amount' => '1250.00', 'oid' => 'WC69DF-31', 'okUrl' => 'https://shop.ma/?wc-api=WC_Gateway_cmi_return',
    'BillToName' => 'Said El Idrissi', 'BillToStreet1' => ' 15 rue | Ibn &amp;amp; Battouta ', 'currency' => '504', 'rnd' => 'abc123',
    'id10' => 'x', 'id2' => 'y', 'encoding' => 'UTF-8', 'hash' => 'old', 'description' => 'C:\\path',
];
$callback = $request + ['Response' => 'Approved', 'ProcReturnCode' => '00', 'ErrMsg' => "Line\n", 'HASH' => 'zzz', 'EXTRA.TRXDATE' => '20261105 10:00:00', 'Note' => 'l&#039;ordre &eacute;t&eacute;'];
same('request signature matches CMI example', 'IdDy9ygtwjbfMtXFRYhhk8vjxG8Ifek+PZCf/42CvFq4y2n8hdJj7J9JEFkZk5YiO1Sc3xNxdU98j8CHe0j+Ag==', CmiProtocol::requestHash($request, $key));
same('callback signature matches CMI example', 'M+xLM+4LHpELGHl7FMclfOibjhOf3vK4WRGa4VOkK1UqEhi/eqPlIVm9Nt2mQd65IGBsgAK4WP2mse2u44+iyA==', CmiProtocol::callbackHash($callback, $key));

$signed = ['oid' => 'PS1A2B-XKBKNABJK', 'amount' => '150.00', 'ProcReturnCode' => '00', 'Response' => 'Approved'];
$signed['HASH'] = CmiProtocol::callbackHash($signed, 'secret');
check('a correctly signed callback is accepted', CmiProtocol::isValidCallback($signed, 'secret'));
check('a callback signed with another key is refused', !CmiProtocol::isValidCallback($signed, 'other'));
$tampered = $signed;
$tampered['amount'] = '1.00';
check('a tampered amount is refused', !CmiProtocol::isValidCallback($tampered, 'secret'));
$noHash = $signed;
unset($noHash['HASH']);
check('a callback without HASH is refused', !CmiProtocol::isValidCallback($noHash, 'secret'));
check('an empty store key never validates', !CmiProtocol::isValidCallback($signed, ''));
$lowerHash = $signed;
$lowerHash['hash'] = $lowerHash['HASH'];
unset($lowerHash['HASH']);
check('the hash field name is case-insensitive', CmiProtocol::isValidCallback($lowerHash, 'secret'));
same('hash and encoding are left out of the digest', CmiProtocol::requestHash(['a' => '1'], 'k'), CmiProtocol::requestHash(['a' => '1', 'HASH' => 'x', 'encoding' => 'UTF-8'], 'k'));

// A value rewritten with HTML entities keeps its signature: the module acts on the signed values.
$encoded = $signed;
$encoded['oid'] = 'PS1A2B-XKBKNABJ&#75;';
check('an entity-encoded value keeps the signature (CMI decodes before hashing)', CmiProtocol::isValidCallback($encoded, 'secret'));
same('signed values: entities decoded', 'PS1A2B-XKBKNABJK', CmiProtocol::signedValues($encoded)['oid']);
same('signed values: one trailing line break removed', 'Line', CmiProtocol::signedValues(['ErrMsg' => "Line\n"])['ErrMsg']);
check('well-formed OrderId', CmiProtocol::isWellFormedOid('MG7F3A-000000123') && CmiProtocol::isWellFormedOid('000000123'));
check('malformed OrderIds refused', !CmiProtocol::isWellFormedOid('') && !CmiProtocol::isWellFormedOid('MG-1&#51;') && !CmiProtocol::isWellFormedOid('MG 1') && !CmiProtocol::isWellFormedOid(str_repeat('A', 65)));

// ── 2. Values sent to CMI ──────────────────────────────────────────────────────
same('accents removed from a name', 'Jose Martin', CmiProtocol::withoutAccents('José Martín'));
same('ligatures and slashed letters kept as Latin letters', 'AEsir Olaf', CmiProtocol::withoutAccents('Æsir Ølaf'));
same('a name in Arabic has no Latin letter left', '', CmiProtocol::withoutAccents('محمد العلوي'));
check('Arabic-only name is detected', !CmiProtocol::hasLatinName('محمد العلوي'));
check('Latin name is accepted', CmiProtocol::hasLatinName('Mohamed Alami'));
check('mixed name is accepted', CmiProtocol::hasLatinName('محمد Alami'));
same('international phone keeps its +', '+212 600000000', CmiProtocol::cleanPhone(' +212 600-000-000 '));
same('local phone', '0600000000', CmiProtocol::cleanPhone('06.00.00.00.00'));
same('OrderId keeps letters, digits, - and _', 'CMD-2026_01', CmiProtocol::sanitizeOid('CMD-2026_01'));
same('OrderId loses spaces and punctuation', 'CMD20260001', CmiProtocol::sanitizeOid('CMD / 2026 # 0001!'));
same('OrderId accents removed', 'COMMANDE-ETE', CmiProtocol::sanitizeOid('COMMANDE-ÉTÉ'));
same('OrderId limited to 64 characters', 64, strlen(CmiProtocol::sanitizeOid(str_repeat('A', 80))));
same('amount format', '1080.50', CmiProtocol::formatAmount(1080.5));
same('amount format rounds', '0.10', CmiProtocol::formatAmount(0.1 + 0.2 - 0.2));

// ── 3. XML requests ───────────────────────────────────────────────────────────
$evil = '1001</OrderId><Injected>x</Injected><OrderId>1001';
$xml = (string) CmiProtocol::xmlRequest('PostAuth', 'admin', 'p&ss<1>', 'client"1"', $evil);
check('PostAuth escapes injected tags', strpos($xml, '&lt;Injected&gt;') !== false);
$parsed = simplexml_load_string($xml);
check('PostAuth is well-formed', $parsed !== false);
same('PostAuth type', 'PostAuth', (string) $parsed->Type);
check('full PostAuth has no Total', !isset($parsed->Total));
same('partial PostAuth Total', '50.00', (string) simplexml_load_string((string) CmiProtocol::xmlRequest('PostAuth', 'a', 'b', 'c', '1', '50.00'))->Total);
$void = simplexml_load_string((string) CmiProtocol::xmlRequest('Void', 'a', 'b', 'c', '1'));
check('Void has no Total or Currency', !isset($void->Total) && !isset($void->Currency));
$credit = simplexml_load_string((string) CmiProtocol::xmlRequest('Credit', 'a', 'b', 'c', '1', '150.00', '978'));
same('Credit currency', '978', (string) $credit->Currency);
same('Credit total', '150.00', (string) $credit->Total);
same('ORDERSTATUS query', 'QUERY', (string) simplexml_load_string((string) CmiProtocol::xmlRequest('ORDERSTATUS', 'a', 'b', 'c', '1'))->Extra->ORDERSTATUS);
same('ORDERHISTORY query', 'QUERY', (string) simplexml_load_string((string) CmiProtocol::xmlRequest('ORDERHISTORY', 'a', 'b', 'c', '1'))->Extra->ORDERHISTORY);
same('unknown request type', null, CmiProtocol::xmlRequest('Sale', 'a', 'b', 'c', '1'));

// ── 4. API answers ────────────────────────────────────────────────────────────
$sample = '<CC5Response>
    <ErrMsg>Record(s) found for ORDER-16056Q4hJ17661</ErrMsg>
    <ProcReturnCode>00</ProcReturnCode>
    <Response>Approved</Response>
    <OrderId>ORDER-16056Q4hJ17661</OrderId>
    <TransId>16056Q6HA17676</TransId>
    <Extra>
        <AUTH_CODE>073085</AUTH_CODE>
        <HOST_REF_NUM>605616000032</HOST_REF_NUM>
        <AUTH_DTTM>2016-02-25 16:56:06.995</AUTH_DTTM>
        <TRANS_ID>16056Q6HA17676</TRANS_ID>
        <CHARGE_TYPE_CD>S</CHARGE_TYPE_CD>
        <TRANS_STAT>C</TRANS_STAT>
        <ORIG_TRANS_AMT>9196</ORIG_TRANS_AMT>
        <CAPTURE_AMT>9196</CAPTURE_AMT>
    </Extra>
</CC5Response>';
$status = ApiResponseParser::parse($sample);
same('parser: Response', 'Approved', $status['Response']);
same('parser: TRANS_STAT', 'C', $status['TRANS_STAT']);
same('parser: AuthCode from Extra', '073085', $status['AuthCode']);
same('parser: HostRefNum from Extra', '605616000032', $status['HostRefNum']);
same('parser: ORIG_TRANS_AMT', '9196', $status['ORIG_TRANS_AMT']);
$history = ApiResponseParser::parse('<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><Extra>'
    . '<TRX1>S C 10000 10000 2026-10-29 10:01:00.000 2026-10-29 10:05:00.000 730214004948 123456 00 17201OSAE17750</TRX1>'
    . '<TRX2>C C 3000 3000 2026-10-30 09:00:00.000 2026-10-30 09:00:00.000 730314004950 1 00 17201OUPB17934</TRX2>'
    . '</Extra></CC5Response>');
same('parser: history lines', 2, count($history['HISTORY']));
$inline = ApiResponseParser::parse('<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><Extra><ORDERSTATUS>ORD_ID:X TRANS_STAT:A CHARGE_TYPE_CD:S ORIG_TRANS_AMT:15000 AUTH_DTTM:2026-10-29 10:01:00.000 TRANS_ID:ABC123</ORDERSTATUS></Extra></CC5Response>');
same('parser: TRANS_STAT from ORDERSTATUS text', 'A', $inline['TRANS_STAT']);
same('parser: amount from ORDERSTATUS text', '15000', $inline['ORIG_TRANS_AMT']);
same('parser: TransId from ORDERSTATUS text', 'ABC123', $inline['TransId']);
$broken = ApiResponseParser::parse('garbage<Response>Declined</Response><ProcReturnCode>99</ProcReturnCode><ErrMsg>Order not found</ErrMsg>');
same('parser: tag fallback on broken XML', '99', $broken['ProcReturnCode']);
foreach (['' => 'empty_response', '<html><body>Login</body></html>' => 'html_response', '<x>nothing</x>' => 'invalid_response'] as $body => $reason) {
    try {
        ApiResponseParser::parse($body);
        $failures[] = 'parser should refuse: ' . $reason;
    } catch (ApiException $e) {
        same('parser refuses ' . $reason, $reason, $e->getReason());
    }
}
try {
    ApiResponseParser::parse('<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><CC5Response><Response>&x;</Response><ProcReturnCode>00</ProcReturnCode></CC5Response>');
    $failures[] = 'parser should refuse a DOCTYPE (external entities)';
} catch (ApiException $e) {
    same('parser refuses a DOCTYPE (external entities)', 'invalid_response', $e->getReason());
}

// ── 5. Payment states ─────────────────────────────────────────────────────────
same('approved, automatic', PaymentState::CONFIRMED, PaymentState::fromCallback('00', 'automatic'));
same('approved, manual', PaymentState::PRE_CONFIRMATION_REQUIRED, PaymentState::fromCallback('00', 'manual'));
foreach (['05', '51', '99', '12', '01'] as $code) {
    same('declined ' . $code, PaymentState::FAILED, PaymentState::fromCallback($code, 'automatic'));
}
check('only a pre-authorization can be confirmed', PaymentState::canConfirm(PaymentState::PRE_CONFIRMATION_REQUIRED) && !PaymentState::canConfirm(PaymentState::CONFIRMED) && !PaymentState::canConfirm(PaymentState::INITIATED));
check('only a captured payment can be refunded', PaymentState::canRefund(PaymentState::CONFIRMED) && !PaymentState::canRefund(PaymentState::PRE_CONFIRMATION_REQUIRED) && !PaymentState::canRefund(PaymentState::REFUNDED));
check('a decline never overwrites a pre-authorization', !PaymentState::acceptsCallback(PaymentState::PRE_CONFIRMATION_REQUIRED, false));
check('a decline never overwrites a capture', !PaymentState::acceptsCallback(PaymentState::CONFIRMED, false));
check('a decline updates an initiated payment', PaymentState::acceptsCallback(PaymentState::INITIATED, false));
check('an approval after a decline is accepted (customer tried again)', PaymentState::acceptsCallback(PaymentState::FAILED, true));
check('an approval never reopens a voided payment', !PaymentState::acceptsCallback(PaymentState::VOIDED, true));
check('an approval never reopens a refunded payment', !PaymentState::acceptsCallback(PaymentState::REFUNDED, true));
check('awaiting payment', PaymentState::isAwaitingPayment(PaymentState::INITIATED) && PaymentState::isAwaitingPayment(PaymentState::FAILED) && !PaymentState::isAwaitingPayment(PaymentState::CONFIRMED));
same('pre-authorization of 4 days: no warning', 0, PaymentState::preauthWarningDays(1000, 1000 + 4 * 86400));
same('pre-authorization of 6 days: warning', 6, PaymentState::preauthWarningDays(1000, 1000 + 6 * 86400 + 60));
same('unknown pre-authorization date: no warning', 0, PaymentState::preauthWarningDays(0, 99999999));
same('first check after 15 minutes', 900, PaymentState::pendingCheckDelay(0));
same('no check after the third', null, PaymentState::pendingCheckDelay(3));
check('a pre-authorization found by a check applies', PaymentState::pendingCheckApplies('A'));
check('a decline applies only at the last check', !PaymentState::pendingCheckApplies('D') && PaymentState::pendingCheckApplies('D', true));
check('not found never applies', !PaymentState::pendingCheckApplies('', true));
check('customer cancel allowed without payment', PaymentState::customerCancelAllowed('NOT_FOUND') && PaymentState::customerCancelAllowed(''));
check('customer cancel refused with a payment', !PaymentState::customerCancelAllowed('PRE_AUTHORIZED') && !PaymentState::customerCancelAllowed('APPROVED') && !PaymentState::customerCancelAllowed('ERROR'));
check('captured TRANS_STAT', PaymentState::isCapturedTransStat('C') && PaymentState::isCapturedTransStat('s') && !PaymentState::isCapturedTransStat('A'));

// ── 6. Ownership guard ────────────────────────────────────────────────────────
$sentAt = TransactionGuard::parseCmiDatetime('2026-10-29 10:00:00');
$oursCallback = ['ids' => ['17201OMPE17205'], 'amount_minor' => 10000, 'sent_at' => $sentAt];
$oursPostAuth = ['ids' => ['17201OMPE17205', '17201OSAE17750'], 'amount_minor' => 10000, 'sent_at' => $sentAt];
$statusOurs = ['TransId' => '17201OMPE17205', 'TRANS_STAT' => 'A', 'CHARGE_TYPE_CD' => 'S', 'ORIG_TRANS_AMT' => '10000', 'AUTH_DTTM' => '2026-10-29 10:01:00.000'];
same('own pre-authorization recognised by its TransId', TransactionGuard::OWNED, TransactionGuard::ownership($statusOurs, [], $oursCallback));
$afterPostAuth = ['TransId' => '17201OSAE17750', 'TRANS_STAT' => 'C', 'CHARGE_TYPE_CD' => 'S', 'ORIG_TRANS_AMT' => '10000', 'AUTH_DTTM' => '2026-10-29 10:05:00.000'];
same('captured by CMI itself: amount and date match', TransactionGuard::OWNED, TransactionGuard::ownership($afterPostAuth, [], $oursCallback));
$afterRefund = ['TransId' => '17201OUPB17934', 'TRANS_STAT' => 'C', 'CHARGE_TYPE_CD' => 'C', 'ORIG_TRANS_AMT' => '3000'];
same('the Credit alone cannot be matched', TransactionGuard::FOREIGN, TransactionGuard::ownership($afterRefund, [], $oursPostAuth));
same('the history with our PostAuth proves ownership', TransactionGuard::OWNED, TransactionGuard::ownership($afterRefund, $history['HISTORY'], $oursPostAuth));
$foreign = ['TransId' => '16056Q6HA17676', 'HostRefNum' => '605616000032', 'TRANS_STAT' => 'C', 'CHARGE_TYPE_CD' => 'S', 'ORIG_TRANS_AMT' => '9196', 'AUTH_DTTM' => '2016-02-25 16:56:06.995'];
$foreignHistory = ['S C 9196 9196 2016-02-25 16:56:06.995 2016-02-25 16:56:06.995 605616000032 073085 00 16056Q6HA17676'];
same('another website\'s payment is refused', TransactionGuard::FOREIGN, TransactionGuard::ownership($foreign, $foreignHistory, $oursCallback));
same('another website\'s older payment with the same amount is refused', TransactionGuard::FOREIGN, TransactionGuard::ownership($foreign, $foreignHistory, ['ids' => [], 'amount_minor' => 9196, 'sent_at' => $sentAt]));
same('nothing to compare: unverified', TransactionGuard::UNVERIFIED, TransactionGuard::ownership($statusOurs, [], ['ids' => [], 'amount_minor' => null, 'sent_at' => null]));
same('older order without send time: the amount decides', TransactionGuard::OWNED, TransactionGuard::ownership($foreign, [], ['ids' => [], 'amount_minor' => 9196, 'sent_at' => null]));
$oneHourBefore = $statusOurs;
$oneHourBefore['TransId'] = 'OTHER';
$oneHourBefore['AUTH_DTTM'] = '2026-10-29 09:00:00.000';
same('one hour apart (time zone): still ours', TransactionGuard::OWNED, TransactionGuard::ownership($oneHourBefore, [], ['ids' => [], 'amount_minor' => 10000, 'sent_at' => $sentAt]));
$oneHourBefore['AUTH_DTTM'] = '2026-10-29 07:00:00.000';
same('three hours before sending: refused', TransactionGuard::FOREIGN, TransactionGuard::ownership($oneHourBefore, [], ['ids' => [], 'amount_minor' => 10000, 'sent_at' => $sentAt]));
check('unknown OrderId is not found', TransactionGuard::isNotFound(['Response' => 'Error', 'ProcReturnCode' => '', 'ErrMsg' => 'Order not found']));
check('answer without transaction data is not found', TransactionGuard::isNotFound(['Response' => 'Approved', 'ProcReturnCode' => '99', 'ErrMsg' => 'No record found']));
check('a real transaction is found', !TransactionGuard::isNotFound($foreign));
same('confirm allowed on a pre-authorization', '', TransactionGuard::actionBlockReason('confirm', 'A', 'S'));
same('confirm refused when captured', 'already_captured', TransactionGuard::actionBlockReason('confirm', 'C', 'S'));
same('void refused when settled', 'already_captured', TransactionGuard::actionBlockReason('void', 'S', 'S'));
same('refund allowed after a partial refund', '', TransactionGuard::actionBlockReason('refund', 'C', 'C'));
same('refund refused on a pre-authorization', 'not_captured', TransactionGuard::actionBlockReason('refund', 'A', 'S'));
same('missing TRANS_STAT blocks', 'unknown_state', TransactionGuard::actionBlockReason('refund', '', ''));
same('voided blocks', 'voided', TransactionGuard::actionBlockReason('confirm', 'V', 'S'));
$totals = TransactionGuard::historyTotals($history['HISTORY']);
same('history captured total', 10000, $totals['captured']);
same('history refunded total', 3000, $totals['refunded']);
same('a voided refund is not counted', 3000, TransactionGuard::historyTotals(array_merge($history['HISTORY'], ['C V 7000 7000 2026-10-31 09:00:00.000 2026-10-31 09:00:00.000 1 1 00 Z9']))['refunded']);
same('prefix cleaned', 'SHOP2-', TransactionGuard::sanitizeOidPrefix('SHOP 2-'));
same('prefix limited to 20', 20, strlen(TransactionGuard::sanitizeOidPrefix(str_repeat('A', 30))));
same('prefix applied', 'PS7F3A-XKBKNABJK', TransactionGuard::applyOidPrefix('PS7F3A-', 'XKBKNABJK'));
same('no prefix: empty string', '', TransactionGuard::sanitizeOidPrefix(''));
same('no prefix: the OrderId is the order number', '000000123', TransactionGuard::applyOidPrefix('', '000000123'));
same('prefixed OrderId within 64', 64, strlen(TransactionGuard::applyOidPrefix('PS7F3A-', str_repeat('9', 80))));
same('order number already prefixed: used as it is', 'SHOP1-000000012', TransactionGuard::applyOidPrefix('SHOP1-', 'SHOP1-000000012'));
same('no prefix: the order number', '000000012', TransactionGuard::applyOidPrefix('', '000000012'));
if (!interface_exists(\Magento\Framework\DB\Sequence\SequenceInterface::class)) {
    // Magento's interface, as declared by the framework (these tests run without Magento).
    eval('namespace Magento\Framework\DB\Sequence; interface SequenceInterface { public function getCurrentValue(); public function getNextValue(); }');
}
// A sequence at 000000012 (PHP 5.6 has no anonymous classes).
eval('class CmiTestSequence implements \Magento\Framework\DB\Sequence\SequenceInterface { public function getCurrentValue() { return "000000012"; } public function getNextValue() { return "000000013"; } }');
$sequence = new \CmiTestSequence();
$prefixed = new \CMI\Payment\Model\Sequence\PrefixedSequence($sequence, 'SHOP1-');
same('order numbers: the prefix starts the next number', 'SHOP1-000000013', $prefixed->getNextValue());
same('order numbers: and the current one', 'SHOP1-000000012', $prefixed->getCurrentValue());
check('store key with SKS refused', !TransactionGuard::isValidStoreKey('abcsks9') && TransactionGuard::isValidStoreKey('S-K-S'));
same('centimes', 108289, TransactionGuard::toMinorUnits(1082.89));

// ── 6b. Results bound to the payment form (field names are not signed) ───────
$sentForm = ['oid' => 'M1-000000012', 'amount' => '170.00', 'currency' => '504', 'clientid' => '600000000', 'okUrl' => 'https://shop.test/cmi/payment/return',
    'failUrl' => 'https://shop.test/cmi/payment/return', 'callbackUrl' => 'https://shop.test/cmi/payment/callback', 'shopurl' => 'https://shop.test/cmi/payment/cancel?n=0123456789abcdef0123456789abcdef',
    'AutoRedirect' => 'true', 'CallbackResponse' => 'true'];
$result = $sentForm + ['ReturnOid' => 'M1-000000012', 'ProcReturnCode' => '00', 'Response' => 'Approved', 'TransId' => '26001ABC', 'callbackCall' => 'true'];
same('the answer to the form sent is bound to it', '', CmiProtocol::bindingError($result, $sentForm));
foreach (['amount' => '1.00', 'currency' => '978', 'oid' => 'M1-000000013', 'clientid' => '600000001', 'shopurl' => 'https://shop.test/cmi/payment/cancel?n=ffffffffffffffffffffffffffffffff', 'okUrl' => 'https://evil.test/', 'AutoRedirect' => 'false'] as $name => $other) {
    same("a different $name is refused", 'different_' . strtolower($name), CmiProtocol::bindingError(array_merge($result, [$name => $other]), $sentForm));
}
$missing = $result;
unset($missing['callbackUrl']);
same('a missing bound field is refused', 'missing_or_repeated_callbackurl', CmiProtocol::bindingError($missing, $sentForm));
same('a bound field sent twice under another case is refused', 'missing_or_repeated_amount', CmiProtocol::bindingError($result + ['AMOUNT' => '170.00'], $sentForm));
same('a ReturnOid of another order is refused', 'different_returnoid', CmiProtocol::bindingError(array_merge($result, ['ReturnOid' => 'M1-000000099']), $sentForm));
same('the amount is compared to the centime ("170" = "170.00")', '', CmiProtocol::bindingError(array_merge($result, ['amount' => '170']), $sentForm));
check('an approval has ProcReturnCode 00, Response Approved and a TransId', CmiProtocol::isApproval($result));
check('ProcReturnCode 00 alone is not an approval', !CmiProtocol::isApproval(['ProcReturnCode' => '00']) && !CmiProtocol::isApproval(array_merge($result, ['Response' => 'Declined'])));
check('an approval without TransId is not one', !CmiProtocol::isApproval(array_merge($result, ['TransId' => ' '])));
check('an approval with ProcReturnCode sent twice is not one', !CmiProtocol::isApproval($result + ['procreturncode' => '00']));
same('single(): one value, any case of the name', '00', CmiProtocol::single(['procReturnCode' => '00'], 'ProcReturnCode'));
same('single(): a name sent twice has no value', null, CmiProtocol::single(['oid' => 'A', 'OID' => 'B'], 'oid'));
check('sameAmount: equal to the centime', CmiProtocol::sameAmount('170.00', '170.00') && CmiProtocol::sameAmount('170', '170.00') && CmiProtocol::sameAmount(' 0.5 ', '0.50'));
check('sameAmount: no tolerance', !CmiProtocol::sameAmount('169.99', '170.00') && !CmiProtocol::sameAmount('170.01', '170.00'));
check('sameAmount: nothing that is not an amount', !CmiProtocol::sameAmount('170,00', '170.00') && !CmiProtocol::sameAmount('1.7e2', '170.00') && !CmiProtocol::sameAmount('0x10', '16.00')
    && !CmiProtocol::sameAmount('170.001', '170.00') && !CmiProtocol::sameAmount('', '') && !CmiProtocol::sameAmount('0.00', '0.00') && !CmiProtocol::sameAmount('-170.00', '-170.00'));
foreach (['1', '170.00', '+1', '-2', '.5', '0x1A', 'NaN', 'inf', 'Infinity', ' 12', 'true', 'FALSE', 'True '] as $value) {
    check("customer value \"$value\" is labelled", CmiProtocol::customerValue($value, 'Ville') === 'Ville ' . $value);
}
foreach (['Casablanca', 'Rue 12', 'Truelove', 'Nancy', 'Information'] as $value) {
    same("customer value \"$value\" is kept", $value, CmiProtocol::customerValue($value, 'Ville'));
}

// ── 6c. Amount check, apart from ownership ────────────────────────────────────
$status = ['TransId' => 'T1', 'TRANS_STAT' => 'A', 'CHARGE_TYPE_CD' => 'S', 'ORIG_TRANS_AMT' => '17000'];
same('right TransId, right amount', TransactionGuard::AMOUNT_MATCH, TransactionGuard::amountCheck($status, [], 17000, false));
same('right TransId, smaller amount authorized', TransactionGuard::AMOUNT_MISMATCH, TransactionGuard::amountCheck(array_merge($status, ['ORIG_TRANS_AMT' => '1000']), [], 17000, false));
same('captured in full', TransactionGuard::AMOUNT_MATCH, TransactionGuard::amountCheck(array_merge($status, ['TRANS_STAT' => 'C', 'CAPTURE_AMT' => '17000']), [], 17000, true));
same('captured in part (back office)', TransactionGuard::AMOUNT_MISMATCH, TransactionGuard::amountCheck(array_merge($status, ['TRANS_STAT' => 'C', 'CAPTURE_AMT' => '5000']), [], 17000, true));
same('captured, no capture amount and no history: unknown', TransactionGuard::AMOUNT_UNKNOWN, TransactionGuard::amountCheck(array_merge($status, ['TRANS_STAT' => 'C']), [], 17000, true));
same('original amount missing: unknown', TransactionGuard::AMOUNT_UNKNOWN, TransactionGuard::amountCheck(['TRANS_STAT' => 'A', 'CHARGE_TYPE_CD' => 'S'], [], 17000, false));
same('amount not in centimes ("170.00"): unknown', TransactionGuard::AMOUNT_UNKNOWN, TransactionGuard::amountCheck(array_merge($status, ['ORIG_TRANS_AMT' => '170.00']), [], 17000, false));
same('nothing expected (no amount recorded): unknown', TransactionGuard::AMOUNT_UNKNOWN, TransactionGuard::amountCheck($status, [], null, false));
$refundedStatus = ['TransId' => 'T3', 'TRANS_STAT' => 'C', 'CHARGE_TYPE_CD' => 'C', 'ORIG_TRANS_AMT' => '5000'];
$paymentLine = 'S C 17000 17000 2026-10-29 10:01:00.000 2026-10-29 10:05:00.000 605616000032 073085 00 T1';
same('partly refunded: the payment line of the history decides', TransactionGuard::AMOUNT_MATCH, TransactionGuard::amountCheck($refundedStatus, [$paymentLine, 'C C 5000 5000 2026-10-30 09:00:00.000 2026-10-30 09:00:00.000 1 1 00 T3'], 17000, true));
same('refunded, payment line of another amount', TransactionGuard::AMOUNT_MISMATCH, TransactionGuard::amountCheck($refundedStatus, [str_replace('17000 17000', '1000 1000', $paymentLine)], 17000, true));
same('two payment lines that disagree under one OrderId: unknown', TransactionGuard::AMOUNT_UNKNOWN, TransactionGuard::amountCheck($refundedStatus, [$paymentLine, str_replace('17000 17000', '1000 1000', $paymentLine)], 17000, true));

// ── 7. Amounts and currencies ─────────────────────────────────────────────────
same('100 EUR to MAD', 1080.0, Amounts::toCharged(100.0, 10.8));
same('MAD back to EUR', 100.0, Amounts::fromCharged(1080.0, 10.8));
same('zero rate never divides', 0.0, Amounts::fromCharged(100.0, 0.0));
same('rate from Magento rates (MAD base)', round(1 / 0.0926, 6), round(Amounts::rateBetween(0.0926, 1.0, false), 6));
same('rate from Magento rates (EUR base)', 10.8, Amounts::rateBetween(1.0, 10.8, false));
same('rate of exactly 1 between two currencies is refused', 0.0, Amounts::rateBetween(1.0, 1.0, false));
same('same currency', 1.0, Amounts::rateBetween(1.0, 1.0, true));
same('zero rate refused', 0.0, Amounts::rateBetween(0.0, 10.8, false));
$full = Amounts::splitRefund(1080.0, 1080.0, 100.0, 10.8);
check('full refund', $full['full'] && $full['charged'] === 1080.0 && $full['order'] === 100.0);
$partial = Amounts::splitRefund(540.0, 1080.0, 100.0, 10.8);
check('partial refund', !$partial['full'] && $partial['charged'] === 540.0 && $partial['order'] === 50.0);
$rate = 10.8291;
$total = Amounts::toCharged(99.99, $rate);
$first = Amounts::splitRefund(333.33, $total, 99.99, $rate);
$second = Amounts::splitRefund($total - $first['charged'], $total - $first['charged'], 99.99 - $first['order'], $rate);
same('two refunds add up exactly in the charged currency', $total, round($first['charged'] + $second['charged'], 2));
same('two refunds add up exactly in the order currency', 99.99, round($first['order'] + $second['order'], 2));
$balance = Amounts::balance(150.0, 40.0);
same('balance remaining', 110.0, $balance['remaining']);
same('refunded never exceeds total', 150.0, Amounts::balance(150.0, 200.0)['refunded']);
same('amount typed with comma', 10.5, Amounts::parse('10,50'));
same('negative amount refused', 0.0, Amounts::parse('-5'));
same('text refused', 0.0, Amounts::parse('abc'));

// Credit memos are in the base currency (here EUR, 1 EUR = 10.8291 MAD frozen at payment).
$baseRate = 10.8291;
$charged = Amounts::toCharged(99.99, $baseRate);
$part = Amounts::refundFromBase(33.33, 99.99, $charged, $baseRate);
check('partial credit memo', !$part['full'] && $part['charged'] === round(33.33 * $baseRate, 2));
$rest = Amounts::refundFromBase(66.66, 99.99 - 33.33, $charged - $part['charged'], $baseRate);
check('last credit memo refunds the exact remaining MAD', $rest['full'] && round($part['charged'] + $rest['charged'], 2) === $charged);
check('credit memo never exceeds the remaining MAD', Amounts::refundFromBase(50.0, 60.0, 100.0, 10.8)['charged'] === 100.0);

// ── Result ────────────────────────────────────────────────────────────────────
echo sprintf("%d checks passed, %d failed.\n", $passed, count($failures));
foreach ($failures as $failure) {
    echo '  FAIL: ' . $failure . "\n";
}
exit($failures ? 1 : 0);
