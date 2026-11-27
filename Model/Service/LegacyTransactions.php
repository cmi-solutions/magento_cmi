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
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction as PaymentTransaction;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Payment\Transaction\CollectionFactory as PaymentTransactionCollectionFactory;

/**
 * Orders paid with version 1.x of the module (cmi_cmiecom), which kept no payment record and
 * sent the order number itself as the CMI OrderId.
 */
class LegacyTransactions
{
    /** @var Settings */
    private $settings;
    /** @var TransactionRepository */
    private $repository;
    /** @var OrderCollectionFactory */
    private $orderCollectionFactory;
    /** @var PaymentTransactionCollectionFactory */
    private $paymentTransactions;

    public function __construct(
        Settings $settings,
        TransactionRepository $repository,
        OrderCollectionFactory $orderCollectionFactory,
        PaymentTransactionCollectionFactory $paymentTransactions
    ) {
        $this->settings = $settings;
        $this->repository = $repository;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->paymentTransactions = $paymentTransactions;
    }

    /**
     * The CMI order of a 1.x OrderId (its order number), when it was paid with CMI.
     *
     * @param string $oid
     * @return \Magento\Sales\Model\Order|null
     */
    public function findOrder($oid)
    {
        if ($oid === '' || !preg_match('/^[A-Za-z0-9_-]{1,50}$/', $oid)) {
            return null;
        }
        /** @var Order $order */
        $order = $this->orderCollectionFactory->create()->addFieldToFilter('increment_id', $oid)->setPageSize(1)->getFirstItem();
        if (!$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE) {
            return null;
        }

        return $order;
    }

    /**
     * Payment record of an order paid with version 1.x, so Check CMI and the actions can be used
     * on it, or of a 1.x payment answered by CMI after the update ($inFlight).
     * @param \Magento\Sales\Model\Order $order
     * @param bool $inFlight
     * @return \CMI\Payment\Model\Transaction|null
     */
    public function forOrder(Order $order, $inFlight = false)
    {
        if (!$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE) {
            return null;
        }
        $existing = $this->repository->findByOrderId((int) $order->getId());
        if ($existing) {
            return $existing;
        }
        $orderCurrency = strtoupper((string) $order->getOrderCurrencyCode());
        $baseCurrency = strtoupper((string) $order->getBaseCurrencyCode());
        $grandTotal = (float) $order->getGrandTotal();
        $baseTotal = (float) $order->getBaseGrandTotal();
        // Version 1.x sent the order total when the order was in MAD, otherwise an amount
        // converted with the rate of that moment: only the first is certain.
        $charged = 0.0;
        if ($orderCurrency === Amounts::MAD) {
            $charged = round($grandTotal, 2);
        } elseif ($baseCurrency === Amounts::MAD) {
            $charged = round($baseTotal, 2);
        }

        $transaction = $this->repository->create();
        $transaction->setData([
            'store_id' => (int) $order->getStoreId(),
            'order_id' => (int) $order->getId(),
            'increment_id' => (string) $order->getIncrementId(),
            'oid' => (string) $order->getIncrementId(),
            'payment_state' => $inFlight ? PaymentState::INITIATED : '',
            'client_id' => $this->settings->clientId((int) $order->getStoreId()),
            'environment' => $this->settings->environment((int) $order->getStoreId()),
            'currency_iso' => Amounts::MAD,
            'currency_num' => Amounts::MAD_NUMERIC,
            'amount_charged' => $charged,
            'order_currency' => $orderCurrency,
            'amount_order' => $grandTotal,
            'base_currency' => $baseCurrency,
            'amount_base' => $baseTotal,
            'rate' => $charged > 0 && $grandTotal > 0 ? $charged / $grandTotal : 0.0,
            'rate_base' => $charged > 0 && $baseTotal > 0 ? $charged / $baseTotal : 0.0,
            'legacy' => 1,
            'sent_at' => 0,
            'own_ids' => (string) json_encode($this->savedTransIds((int) $order->getPayment()->getId())),
            'last_response' => '{}',
        ]);
        $this->repository->save($transaction);

        return $transaction;
    }

    /**
     * CMI TransIds that version 1.x saved in the order's payment transactions: they prove that
     * CMI's transaction is this order's own.
     *
     * @return string[]
     * @param int $paymentId
     */
    private function savedTransIds($paymentId)
    {
        $paymentId = (int) $paymentId;
        $ids = [];
        $collection = $this->paymentTransactions->create()->addFieldToFilter('payment_id', $paymentId);
        foreach ($collection as $paymentTransaction) {
            $details = $paymentTransaction->getAdditionalInformation(PaymentTransaction::RAW_DETAILS);
            if (is_array($details) && trim((string) (isset($details['TransId']) ? $details['TransId'] : '')) !== '') {
                $ids[] = trim((string) $details['TransId']);
            }
        }

        return array_values(array_unique($ids));
    }
}
