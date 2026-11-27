<?php

/**
 * Admin permissions: CMI actions and Magento's Void with an admin role that may only view
 * orders, and Void with a role that may also cancel them. Creates temporary test users, turns
 * the admin URL secret keys off while it runs, and restores everything.
 * Run inside a shop container:  php /cmi-tests/admin-acl.php
 */
$source = (string) file_get_contents(__DIR__ . '/harness.php');
$library = sys_get_temp_dir() . '/cmi-harness-lib.php';
file_put_contents($library, str_replace("__DIR__ . '/bootstrap.php'", "'" . __DIR__ . "/bootstrap.php'", substr($source, 0, (int) strpos($source, '// ── Run'))));
require $library;

use Magento\Authorization\Model\Acl\Role\Group as RoleGroup;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Sales\Model\Order;

$base = rtrim((string) get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->getValue('web/unsecure/base_url'), '/');
$host = parse_url($base, PHP_URL_HOST) . ':' . parse_url($base, PHP_URL_PORT);
// The session's cookies, kept here: PHP 5.6's libcurl drops cookies for "localhost" when the
// request goes to 127.0.0.1 with a Host header.
$jar = [];

/**
 * @param string $method
 * @param string $path
 * @return mixed[]
 */
function admin($method, $path, array $fields = [])
{
    $method = (string) $method;
    $path = (string) $path;
    global $jar, $host;
    $h = curl_init('http://127.0.0.1' . $path);
    $cookies = [];
    foreach ($jar as $name => $value) {
        $cookies[] = $name . '=' . $value;
    }
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => array_merge(['Host: ' . $host], $cookies ? ['Cookie: ' . implode('; ', $cookies)] : []),
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 120]);
    if ($method === 'POST') {
        curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = (string) curl_exec($h);
    $size = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $location);
    preg_match_all('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)/mi', substr($raw, 0, $size), $set, PREG_SET_ORDER);
    foreach ($set as $cookie) {
        if ($cookie[2] === 'deleted' || $cookie[2] === '') {
            unset($jar[$cookie[1]]);
        } else {
            $jar[$cookie[1]] = $cookie[2];
        }
    }

    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'body' => substr($raw, $size), 'location' => isset($location[1]) ? $location[1] : ''];
}

/**
 * @return string
 */
function formKey()
{
    $page = admin('GET', '/admin/');
    if ($page['location'] !== '') {
        $page = admin('GET', (string) parse_url($page['location'], PHP_URL_PATH));
    }

    return preg_match('/name="form_key"[^>]*value="([^"]+)"/', $page['body'], $m) || preg_match("/FORM_KEY\\s*=\\s*'([^']+)'/", $page['body'], $m) ? $m[1] : '';
}

/**
 * @return bool
 */
function denied(array $response)
{
    // Magento 2.0: HTTP 403 "Access denied"; later versions: "Sorry, you need permissions...".
    return $response['status'] === 403 || stripos($response['body'], 'Sorry, you need permissions') !== false;
}

/**
 * A temporary admin user with these permissions, logged in (new session).
 *
 * @return mixed[]
 */
function loginAs(array $resources)
{
    global $jar;
    $role = make(\Magento\Authorization\Model\Role::class);
    $role->setRoleName('CMI bench ' . bin2hex(openssl_random_pseudo_bytes(3)))->setRoleType(RoleGroup::ROLE_TYPE)
        ->setUserType(UserContextInterface::USER_TYPE_ADMIN)->setParentId(0)->save();
    make(\Magento\Authorization\Model\Rules::class)->setRoleId($role->getId())->setResources($resources)->saveRel();
    $password = 'Bench-' . bin2hex(openssl_random_pseudo_bytes(6)) . '9';
    $name = 'cmi_bench_' . bin2hex(openssl_random_pseudo_bytes(3));
    $user = make(\Magento\User\Model\User::class);
    $user->setData(['username' => $name, 'firstname' => 'Bench', 'lastname' => 'User', 'email' => $name . '@example.com', 'password' => $password, 'is_active' => 1]);
    $user->setRoleId($role->getId())->save();
    $jar = [];
    admin('POST', '/admin/', ['form_key' => formKey(), 'login' => ['username' => $name, 'password' => $password]]);

    return [$user, $role, formKey()];
}

/**
 * @return \Magento\Sales\Model\Order
 */
function preauthorized()
{
    setting('confirmation_mode', 'manual');
    $order = placeOrder();
    pay($order, 'approve');
    setting('confirmation_mode', 'automatic');

    return order((int) $order->getId());
}

$view = ['Magento_Backend::dashboard', 'Magento_Sales::sales', 'Magento_Sales::sales_operation', 'Magento_Sales::sales_order', 'Magento_Sales::actions', 'Magento_Sales::actions_view'];
$writer = get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
$writer->save('admin/security/use_form_key', '0');
get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
$created = [];
try {
    $order = preauthorized();
    $id = (int) $order->getId();
    list($user, $role, $key) = loginAs($view);
    $created[] = [$user, $role];
    check('view-only role: Check CMI denied', denied(admin('POST', "/admin/cmi/transaction/check/order_id/$id/", ['form_key' => $key])));
    check('view-only role: Void at CMI denied', denied(admin('POST', "/admin/cmi/transaction/voidPreauth/order_id/$id/", ['form_key' => $key])));
    check('view-only role: credit memo denied', denied(admin('GET', "/admin/sales/order_creditmemo/new/order_id/$id/")));
    admin('POST', "/admin/sales/order/voidPayment/order_id/$id/", ['form_key' => $key]);
    $t = transaction(order($id));
    check('view-only role: Magento\'s Void does not void on CMI', $t->getPaymentState() === \CMI\Payment\Model\Payment\PaymentState::PRE_CONFIRMATION_REQUIRED && (at(paymentOp($t->getOid()), 'stat') ?: '') === 'A', $t->getPaymentState());

    list($user, $role, $key) = loginAs(array_merge($view, ['Magento_Sales::cancel']));
    $created[] = [$user, $role];
    admin('POST', "/admin/sales/order/voidPayment/order_id/$id/", ['form_key' => $key]);
    $t = transaction(order($id));
    check('role allowed to cancel: Void voids on CMI', (at(paymentOp($t->getOid()), 'stat') ?: '') === 'V', $t->getPaymentState());
} finally {
    $writer->save('admin/security/use_form_key', '1');
    get(\Magento\Framework\App\Cache\TypeListInterface::class)->cleanType('config');
    foreach ($created as list($user, $role)) {
        $user->delete();
        $role->delete();
    }
}
echo sprintf("\n%d checks passed, %d failed.\n", $results['passed'], count($results['failed']));
exit($results['failed'] ? 1 : 0);
