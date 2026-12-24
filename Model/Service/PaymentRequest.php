<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Service;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\Amounts;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Payment\TransactionGuard;
use CMI\Payment\Model\Protocol\CmiProtocol;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Url;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;

/**
 * Prepares a payment: the amount CMI charges (in MAD), the payment record, and the signed form
 * that sends the customer to CMI's payment page.
 */
class PaymentRequest
{
    const ERROR_RATE = 'rate';
    const ERROR_NAME = 'name';
    const ERROR_CONFIGURATION = 'configuration';

    /** @var Settings */
    private $settings;
    /** @var TransactionRepository */
    private $repository;
    /** @var CurrencyFactory */
    private $currencyFactory;
    /** @var Url frontend links, also when called from another area */
    private $url;
    /** @var ScopeConfigInterface */
    private $scopeConfig;
    /** @var ResultLinks */
    private $links;

    public function __construct(
        Settings $settings,
        TransactionRepository $repository,
        CurrencyFactory $currencyFactory,
        Url $url,
        ScopeConfigInterface $scopeConfig,
        ResultLinks $links
    ) {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->currencyFactory = $currencyFactory;
        $this->url = $url;
        $this->scopeConfig = $scopeConfig;
        $this->links = $links;
    }

    /**
     * What CMI will charge, always in MAD. An order in another currency is converted with the
     * order's own base amount when the base currency is MAD, otherwise with Magento's rate from
     * the base currency to MAD (Stores > Currency Rates).
     *
     * @return array<string, mixed>|string the charge, or an ERROR_* code when CMI cannot be used
     * @param string $orderCurrency
     * @param float $orderTotal
     * @param string $baseCurrency
     * @param float $baseTotal
     * @param int|null $storeId
     */
    public function charge($orderCurrency, $orderTotal, $baseCurrency, $baseTotal, $storeId)
    {
        if (!$this->settings->isPaymentConfigured($storeId)) {
            return self::ERROR_CONFIGURATION;
        }
        $orderCurrency = strtoupper($orderCurrency);
        $baseCurrency = strtoupper($baseCurrency);
        if ($orderCurrency === Amounts::MAD) {
            $charged = round($orderTotal, 2);
        } elseif ($baseCurrency === Amounts::MAD) {
            $charged = round($baseTotal, 2);
        } else {
            // Never send an unconverted amount: CMI would charge it as MAD.
            $rate = $this->currencyFactory->create()->load($baseCurrency)->getRate(Amounts::MAD);
            $rate = Amounts::rateBetween(1.0, (float) $rate, false);
            if ($rate <= 0) {
                return self::ERROR_RATE;
            }
            $charged = Amounts::toCharged($baseTotal, $rate);
        }
        if ($charged <= 0) {
            return self::ERROR_RATE;
        }

        return [
            'client_id' => $this->settings->clientId($storeId),
            'environment' => $this->settings->environment($storeId),
            'currency_iso' => Amounts::MAD,
            'currency_num' => Amounts::MAD_NUMERIC,
            'amount_charged' => $charged,
            'order_currency' => $orderCurrency,
            'amount_order' => round($orderTotal, 4),
            'base_currency' => $baseCurrency,
            'amount_base' => round($baseTotal, 4),
            'rate' => $orderTotal > 0 ? $charged / $orderTotal : 0.0,
            'rate_base' => $baseTotal > 0 ? $charged / $baseTotal : 0.0,
        ];
    }

    /**
     * @return array<string, mixed>|string
     * @param \Magento\Sales\Model\Order $order
     */
    public function chargeOrder(Order $order)
    {
        return $this->charge(
            (string) $order->getOrderCurrencyCode(),
            (float) $order->getGrandTotal(),
            (string) $order->getBaseCurrencyCode(),
            (float) $order->getBaseGrandTotal(),
            (int) $order->getStoreId()
        );
    }

    /**
     * CMI receives names in Latin letters only: one typed only in Arabic would arrive empty.
     *
     * @param \Magento\Sales\Model\Order\Address|null $address
     * @return bool
     */
    public function hasValidName($address)
    {
        return $address !== null && CmiProtocol::hasLatinName($address->getFirstname() . ' ' . $address->getLastname());
    }

    /**
     * Record the payment of an order just placed, or a new attempt to pay it ("Pay again").
     * The OrderId sent to CMI is the store's prefix + the order number.
     *
     * @return Transaction|string the payment record, or an ERROR_* code
     * @param \Magento\Sales\Model\Order $order
     */
    public function recordAttempt(Order $order)
    {
        $charge = $this->chargeOrder($order);
        if (!is_array($charge)) {
            return $charge;
        }
        $storeId = (int) $order->getStoreId();
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        if (!$transaction) {
            $transaction = $this->repository->create();
            $transaction->setData([
                'store_id' => $storeId,
                'order_id' => (int) $order->getId(),
                'increment_id' => (string) $order->getIncrementId(),
                'oid' => TransactionGuard::applyOidPrefix($this->settings->oidPrefix($storeId), (string) $order->getIncrementId()),
                // First time sent: CMI transactions older than this are not this order's.
                'sent_at' => time(),
                'own_ids' => '[]',
                'last_response' => '{}',
            ]);
        }
        foreach ($charge as $field => $value) {
            $transaction->setData($field, $value);
        }
        // A new attempt: links and forms of the previous ones no longer start or cancel anything.
        $transaction->setData('attempt_no', $transaction->integer('attempt_no') + 1);
        $transaction->setPaymentState(PaymentState::INITIATED);
        $transaction->setData('pending_checks', 0);
        // The order may stay awaiting payment (callback lost, customer declined and left): the
        // Complete Kit checks CMI automatically. Every new attempt restarts the checks.
        $transaction->setData('next_check_at', $this->settings->isApiEnabled($storeId) ? time() + (int) PaymentState::pendingCheckDelay(0) : 0);
        $this->repository->save($transaction);

        return $transaction;
    }

    /**
     * The fields of the form posted to CMI's payment page, signed, and recorded as a new form of
     * the payment: CMI's result is only accepted when it carries this form's values back
     * (CmiProtocol::bindingError()).
     *
     * @return array<string, string>
     * @param \CMI\Payment\Model\Transaction $transaction
     * @param \Magento\Sales\Model\Order $order
     */
    public function formFields(Transaction $transaction, Order $order)
    {
        $storeId = (int) $order->getStoreId();
        $address = $order->getBillingAddress();
        $locale = (string) $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);
        $this->url->setScope($storeId);
        $returnUrl = $this->url->getUrl('cmi/payment/return', ['_secure' => true, '_nosid' => true]);
        $street = $address ? implode(' ', array_filter(array_map('trim', (array) $address->getStreet()))) : '';
        // This form's own random value. CMI sends shopurl back with its result, so the result
        // names the form it answers.
        $nonce = CmiProtocol::randomHex(16);
        // The customer's values never look like one of CMI's (see CmiProtocol::customerValue()).
        $customer = static function ($value, $label) {
            return CmiProtocol::customerValue(CmiProtocol::withoutAccents($value), $label);
        };

        $fields = [
            'clientid' => $transaction->text('client_id'),
            // Always 3-D Secure, as CMI requires.
            'storetype' => '3d_pay_hosting',
            'hashAlgorithm' => 'ver3',
            'TranType' => 'PreAuth',
            // Random, as CMI's specification asks (CMI replaces it in its result).
            'rnd' => CmiProtocol::randomHex(10),
            'lang' => $this->settings->paymentLanguage($locale, $storeId),
            'currency' => $transaction->text('currency_num'),
            'amount' => CmiProtocol::formatAmount($transaction->number('amount_charged')),
            'oid' => $transaction->getOid(),
            'okUrl' => $returnUrl,
            'failUrl' => $returnUrl,
            'shopurl' => $this->links->cancelUrl($order, $transaction, $nonce),
            // CMI calls the shop after each payment (callbackUrl), as in the other CMI plugins.
            'CallbackResponse' => 'true',
            'callbackUrl' => $this->url->getUrl('cmi/payment/callback', ['_secure' => true, '_nosid' => true]),
            'AutoRedirect' => $this->settings->isAutoRedirect($storeId) ? 'true' : 'false',
            'refreshtime' => '5',
            'email' => (string) $order->getCustomerEmail(),
            'BillToName' => $address ? $customer($address->getFirstname() . ' ' . $address->getLastname(), 'Client') : '',
            'BillToCompany' => $address ? $customer((string) $address->getCompany(), 'Societe') : '',
            'BillToStreet1' => $customer($street, 'No'),
            'BillToCity' => $address ? $customer((string) $address->getCity(), 'Ville') : '',
            'BillToStateProv' => $address ? $customer((string) $address->getRegion(), 'Region') : '',
            'BillToCountry' => $address ? (string) $address->getCountryId() : '',
            'BillToPostalCode' => $address ? $customer((string) $address->getPostcode(), 'CP') : '',
            'tel' => $address ? CmiProtocol::cleanPhone((string) $address->getTelephone()) : '',
            'encoding' => 'UTF-8',
        ];
        // No amountCur / symbolCur (the order's own currency shown on CMI's page): sorted before
        // "clientid", that smaller number could be renamed into the amount CMI charges.
        $fields['hash'] = CmiProtocol::requestHash($fields, $this->settings->storeKey($storeId));
        $this->repository->recordForm($transaction, $nonce, $fields);

        return $fields;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return string
     */
    public function gatewayUrl(Order $order)
    {
        return $this->settings->gatewayUrl((int) $order->getStoreId());
    }
}
