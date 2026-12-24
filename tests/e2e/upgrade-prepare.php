<?php

/**
 * Upgrade test, step 1 (module 1.4.7 installed): writes 1.x settings and creates two 1.x orders,
 * one paid with 1.x (invoiced, TransId saved as 1.x did) and one still waiting for CMI's answer.
 * Run inside a shop container:  php /cmi-tests/upgrade-prepare.php
 */
require __DIR__ . '/bootstrap.php';

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;

$writer = get(WriterInterface::class);
// Settings as version 1.4.7 saved them (secrets in plain text).
$legacy = [
    'active' => '1', 'title' => 'CMI', 'ClientId' => '600000000', 'Secretkey' => 'TEST_store_key_2026',
    'Actionslk' => 'https://payment.cmi.co.ma/fim/est3Dgate', 'callback_mode' => '0', 'apigateway' => 'https://cmi.test/fim/api',
    'usernameapi' => 'apiuser', 'passwordapi' => 'apipass', 'cardholder_authentication' => '1', 'confirmation_mode' => '1',
    'automatic_redirection' => '1', 'order_status' => 'complete', 'mantener_carrito' => '1',
];
foreach ($legacy as $field => $value) {
    $writer->save('payment/cmiecom/' . $field, $value);
}
// A website-level value, as a merchant may have set one.
$writer->save('payment/cmiecom/ClientId', '600000001', 'websites', 1);
get(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();

/**
 * @return \Magento\Sales\Model\Order
 */
function place()
{
    $stores = get(\Magento\Store\Model\StoreManagerInterface::class);
    $stores->setCurrentStore($stores->getStore(1));
    $maskedId = get(\Magento\Quote\Api\GuestCartManagementInterface::class)->createEmptyCart();
    $item = make(\Magento\Quote\Api\Data\CartItemInterface::class);
    $item->setSku('cmi-test')->setQty(1.0)->setQuoteId($maskedId);
    get(\Magento\Quote\Api\GuestCartItemRepositoryInterface::class)->save($item);
    $address = static function () {
        $address = make(\Magento\Quote\Api\Data\AddressInterface::class);
        $address->setFirstname('Said')->setLastname('El Idrissi')->setStreet(['15 rue Ibn Battouta'])->setCity('Casablanca')
            ->setCountryId('MA')->setPostcode('20000')->setTelephone('0600000000')->setEmail('said@example.com');

        return $address;
    };
    $shipping = make(\Magento\Checkout\Api\Data\ShippingInformationInterface::class);
    $shipping->setShippingAddress($address())->setBillingAddress($address())->setShippingCarrierCode('flatrate')->setShippingMethodCode('flatrate');
    get(\Magento\Checkout\Api\GuestShippingInformationManagementInterface::class)->saveAddressInformation($maskedId, $shipping);
    $payment = make(\Magento\Quote\Api\Data\PaymentInterface::class);
    $payment->setMethod('cmiecom');
    $orderId = (int) get(\Magento\Checkout\Api\GuestPaymentInformationManagementInterface::class)
        ->savePaymentInformationAndPlaceOrder($maskedId, 'said@example.com', $payment, $address());
    $order = make(Order::class);
    $order->load($orderId);

    return $order;
}

// Paid with 1.x: invoiced, and CMI's TransId saved in the capture transaction, as 1.x did.
$paid = place();
$paid->setState(Order::STATE_PROCESSING)->setStatus('processing');
$invoice = get(\Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($paid);
$invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_OFFLINE);
$invoice->register();
$payment = $paid->getPayment();
$payment->setTransactionId('cmiecom_Response_' . time());
$payment->setTransactionAdditionalInfo(Transaction::RAW_DETAILS, ['TransId' => 'T1X0000000001', 'OrderID' => $paid->getIncrementId()]);
$payment->setIsTransactionClosed(true);
$payment->addTransaction(Transaction::TYPE_CAPTURE);
get(\Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($paid)->save();

// Sent to CMI by 1.x just before the update; CMI answers after it.
$waiting = place();
$waiting->setState(Order::STATE_PENDING_PAYMENT)->setStatus('pending_payment');
$waiting->save();

file_put_contents('/tmp/cmi-upgrade.json', json_encode(['paid' => (int) $paid->getId(), 'waiting' => (int) $waiting->getId()]));
echo 'prepared: paid ' . $paid->getIncrementId() . ' (' . $paid->getGrandTotal() . '), waiting ' . $waiting->getIncrementId() . "\n";
