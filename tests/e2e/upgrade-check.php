<?php

/**
 * Upgrade test, step 2 (version 2.0.0 installed over 1.4.7): settings moved, order statuses,
 * the order paid with 1.x managed by version 2, and the 1.x payment answered by CMI after the
 * update. Run inside a shop container:  php /cmi-tests/upgrade-check.php
 */
require __DIR__ . '/bootstrap.php';

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\TransactionManager;
use CMI\Payment\Model\Service\LegacyTransactions;
use Magento\Sales\Model\Order;

$passed = 0;
$failed = [];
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
    global $passed, $failed;
    if ($condition) {
        ++$passed;
        echo "  ok   $label\n";
    } else {
        $failed[] = $label;
        echo "  FAIL $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
    }
}

$db = get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
$config = static function ($field, $scope = 'default', $scopeId = 0) use ($db) {
    $field = (string) $field;
    $scope = (string) $scope;
    $scopeId = (int) $scopeId;
    return $db->fetchOne($db->select()->from($db->getTableName('core_config_data'), ['value'])
        ->where('path = ?', 'payment/cmiecom/' . $field)->where('scope = ?', $scope)->where('scope_id = ?', $scopeId));
};
$settings = get(Settings::class);

check('Client ID moved', $config('client_id') === '600000000' && $settings->clientId(1) === '600000001', $settings->clientId(1));
check('website Client ID moved', $config('client_id', 'websites', 1) === '600000001');
check('store key encrypted and readable', $config('store_key') !== 'TEST_store_key_2026' && $settings->storeKey(1) === 'TEST_store_key_2026');
check('API password encrypted and readable', $config('api_password') !== 'apipass' && $settings->apiPassword(1) === 'apipass');
check('CMI\'s own payment page address replaced by the platform setting', $config('gateway_url') === false && $settings->environment(1) === Settings::ENV_PRODUCTION && $settings->gatewayUrl(1) === 'https://payment.cmi.co.ma/fim/est3Dgate');
check('another API address kept', $settings->apiUrl(1) === 'https://cmi.test/fim/api');
check('API credentials: Complete Kit', $settings->kit(1) === Settings::KIT_COMPLETE);
check('confirmation 1 = automatic', $settings->confirmationMode(1) === Settings::MODE_AUTOMATIC);
check('automatic redirect kept', $settings->isAutoRedirect(1));
check('status "complete" (not Processing) dropped', $config('order_status') === false && $settings->capturedStatus(1) === 'processing');
check('1.x settings removed', $config('Secretkey') === false && $config('passwordapi') === false && $config('callback_mode') === false && $config('ClientId', 'websites', 1) === false);
check('title kept', $settings->title(1) === 'CMI');
check('no Order ID prefix: OrderIds stay the order numbers, as with 1.x', $settings->oidPrefix(1) === '', $settings->oidPrefix(1));
$statuses = $db->fetchPairs($db->select()->from($db->getTableName('sales_order_status_state'), ['status', 'state'])->where('status LIKE ?', 'cmi_%'));
check('order statuses installed', (isset($statuses['cmi_pending']) ? $statuses['cmi_pending'] : '') === 'pending_payment' && (isset($statuses['cmi_declined']) ? $statuses['cmi_declined'] : '') === 'pending_payment' && (isset($statuses['cmi_preauthorized']) ? $statuses['cmi_preauthorized'] : '') === 'processing', json_encode($statuses));

// The bench's mock CMI: the module's addresses for the rest of the checks.
$writer = get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
$writer->save('payment/cmiecom/gateway_url', 'http://localhost:8090/fim/est3Dgate');
get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();

$ids = json_decode((string) file_get_contents('/tmp/cmi-upgrade.json'), true);
$paid = make(Order::class)->load((int) $ids['paid']);
$transaction = get(LegacyTransactions::class)->forOrder($paid);
check('order paid with 1.x gets a payment record', $transaction && $transaction->isLegacy() && $transaction->getOid() === $paid->getIncrementId() && in_array('T1X0000000001', $transaction->getOwnIds(), true));
check('its amount is known (MAD order)', $transaction && abs($transaction->number('amount_charged') - (float) $paid->getGrandTotal()) < 0.001);
// CMI's record of that 1.x payment (captured a day ago).
$curl = curl_init('http://cmi-app:8000/mock/seed');
curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode(['oid' => $paid->getIncrementId(), 'amount' => (int) round((float) $paid->getGrandTotal() * 100), 'days_ago' => 1])]);
curl_exec($curl);
$result = get(TransactionManager::class)->check($transaction);
check('Check CMI on the 1.x order', $result->code === 'APPROVED' && $transaction->getPaymentState() === PaymentState::CONFIRMED, $result->code . ' ' . $result->message);

// The 1.x payment answered by CMI after the update, at the 1.x callback address.
$waiting = make(Order::class)->load((int) $ids['waiting']);
$fields = [
    'clientid' => '600000000', 'oid' => $waiting->getIncrementId(), 'ReturnOid' => $waiting->getIncrementId(),
    'amount' => number_format((float) $waiting->getGrandTotal(), 2, ',', ''), 'currency' => '504', 'CallbackResponse' => '1',
    'Response' => 'Approved', 'ProcReturnCode' => '00', 'TransId' => 'T1X0000000002', 'AuthCode' => '123456', 'MaskedPan' => '411111***1111',
];
$curl = curl_init('http://cmi-app:8000/mock/sign');
curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($fields)]);
$signed = json_decode((string) curl_exec($curl), true);
$base = rtrim((string) get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->getValue('web/unsecure/base_url'), '/');
$host = (string) parse_url($base, PHP_URL_HOST) . ':' . (string) parse_url($base, PHP_URL_PORT);
$curl = curl_init('http://127.0.0.1/cmiecom/index/notify');
curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: ' . $host], CURLOPT_POSTFIELDS => http_build_query($signed)]);
$answer = trim((string) curl_exec($curl));
$waiting = make(Order::class)->load((int) $ids['waiting']);
check('1.x callback address answers ACTION=POSTAUTH', $answer === 'ACTION=POSTAUTH', $answer);
check('the 1.x payment is recorded and the order paid', $waiting->getState() === Order::STATE_PROCESSING && abs((float) $waiting->getTotalPaid() - (float) $waiting->getGrandTotal()) < 0.001, $waiting->getState() . ' paid ' . $waiting->getTotalPaid());

echo sprintf("\n%d checks passed, %d failed.\n", $passed, count($failed));
exit($failed ? 1 : 0);
