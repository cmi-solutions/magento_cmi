<?php

declare(strict_types=1);

/**
 * Sets a bench shop up against the mock CMI: module settings, MAD base currency with EUR
 * (1 EUR = 10.8 MAD), Morocco, flat-rate shipping, e-mails off, and a test product.
 * Run inside a shop container:  php /cmi-tests/configure.php [mode=manual] [kit=standard]
 */
require __DIR__ . '/bootstrap.php';

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

$options = ['mode' => 'automatic', 'kit' => 'complete', 'redirect' => '1'];
foreach (array_slice($argv, 1) as $argument) {
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, '');
    $options[$name] = $value;
}

$writer = get(WriterInterface::class);
$encryptor = get(EncryptorInterface::class);
$port = (string) parse_url((string) get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->getValue('web/unsecure/base_url'), PHP_URL_PORT);

$settings = [
    'payment/cmiecom/active' => '1',
    'payment/cmiecom/title' => 'Pay securely by bank card with CMI',
    'payment/cmiecom/client_id' => '600000000',
    'payment/cmiecom/store_key' => $encryptor->encrypt('TEST_store_key_2026'),
    'payment/cmiecom/environment' => 'test',
    // The mock's payment page, opened by the customer's browser on the host.
    'payment/cmiecom/gateway_url' => 'http://localhost:8090/fim/est3Dgate',
    'payment/cmiecom/api_url' => 'https://cmi.test/fim/api',
    'payment/cmiecom/api_username' => 'apiuser',
    'payment/cmiecom/api_password' => $encryptor->encrypt('apipass'),
    'payment/cmiecom/kit' => $options['kit'],
    'payment/cmiecom/confirmation_mode' => $options['mode'],
    'payment/cmiecom/auto_redirect' => $options['redirect'],
    'payment/cmiecom/order_status' => 'processing',
    'payment/cmiecom/oid_prefix' => 'M' . $port . '-',
    'currency/options/base' => 'MAD',
    'currency/options/default' => 'MAD',
    'currency/options/allow' => 'MAD,EUR',
    'general/country/default' => 'MA',
    'general/country/allow' => 'MA,FR',
    'carriers/flatrate/active' => '1',
    'carriers/flatrate/price' => '20',
    'carriers/flatrate/type' => 'O',
    'system/smtp/disable' => '1',
    'checkout/options/guest_checkout' => '1',
    'web/url/use_store' => '0',
];
// The mock's addresses are not CMI's: the deployment allows them, in app/etc/env.php, as a shop
// would for a test bench (the database alone never can).
deploymentSetting('cmi_payment', ['allowed_hosts' => BENCH_ALLOWED_HOSTS]);
foreach ($settings as $path => $value) {
    $writer->save($path, $value);
}
// Website-level values written by earlier runs (e.g. the settings page) would win: remove them.
$db = get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
$db->delete($db->getTableName('core_config_data'), ['path LIKE ?' => 'payment/cmiecom/%', 'scope <> ?' => 'default']);

// 1 EUR = 10.8 MAD (Magento stores base -> other: 1 MAD = 0.0925925926 EUR).
get(\Magento\Directory\Model\Currency::class)->saveRates(['MAD' => ['MAD' => 1, 'EUR' => 1 / 10.8]]);

get(ReinitableConfigInterface::class)->reinit();
foreach (['config', 'full_page', 'block_html', 'layout'] as $type) {
    get(TypeListInterface::class)->cleanType($type);
}

// The test product (150 MAD), in stock.
$products = get(ProductRepositoryInterface::class);
try {
    $product = $products->get('cmi-test');
} catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
    $product = make(\Magento\Catalog\Model\Product::class);
    $product->setSku('cmi-test')->setName('CMI test product')->setUrlKey('cmi-test-product')
        ->setAttributeSetId(4)->setTypeId(Type::TYPE_SIMPLE)->setWebsiteIds([1])
        ->setVisibility(Visibility::VISIBILITY_BOTH)->setStatus(Status::STATUS_ENABLED)
        ->setWeight(1)->setTaxClassId(0);
}
$product->setPrice(150)->setStockData(['use_config_manage_stock' => 0, 'manage_stock' => 1, 'qty' => 100000, 'is_in_stock' => 1]);
$products->save($product);

echo 'configured: ' . json_encode($options) . "\n";
