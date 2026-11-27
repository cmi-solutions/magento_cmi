<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Payment\PaymentState;
use CMI\Payment\Model\Service\OrderUpdater;
use CMI\Payment\Model\Service\PaymentRequest;
use CMI\Payment\Model\Transaction;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\Escaper;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Sales\Model\Order;

/**
 * Sends the customer to CMI's payment page for an order awaiting payment: after Place Order,
 * and for "Pay again".
 */
class PaymentStarter
{
    /** @var PaymentRequest */
    private $paymentRequest;
    /** @var TransactionRepository */
    private $repository;
    /** @var OrderUpdater */
    private $orders;
    /** @var Escaper */
    private $escaper;
    /** @var AssetRepository */
    private $assets;

    public function __construct(PaymentRequest $paymentRequest, TransactionRepository $repository, OrderUpdater $orders, Escaper $escaper, AssetRepository $assets)
    {
        $this->paymentRequest = $paymentRequest;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->escaper = $escaper;
        $this->assets = $assets;
    }

    /**
     * Whether the order may (still) be paid with CMI.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param \CMI\Payment\Model\Transaction|null $transaction
     * @return bool
     */
    public function canPay(Order $order, $transaction)
    {
        return $order->getPayment() && $order->getPayment()->getMethod() === Settings::METHOD_CODE
            && $this->orders->isAwaiting($order) && !$this->orders->isPaid($order)
            && ($transaction === null || PaymentState::isAwaitingPayment($transaction->getPaymentState()));
    }

    /**
     * The page that posts the signed form to CMI, or null when the order cannot be paid.
     *
     * @param bool $newAttempt a new attempt ("Pay again"): the checks restart
     * @param \Magento\Sales\Model\Order $order
     * @return string|null
     */
    public function page(Order $order, $newAttempt)
    {
        $transaction = $this->repository->findByOrderId((int) $order->getId());
        if (!$this->canPay($order, $transaction)) {
            return null;
        }
        if (!$transaction || $newAttempt || $transaction->getPaymentState() !== PaymentState::INITIATED) {
            $transaction = $this->paymentRequest->recordAttempt($order);
            if (!$transaction instanceof Transaction) {
                return null;
            }
        }

        return $this->render($this->paymentRequest->gatewayUrl($order), $this->paymentRequest->formFields($transaction, $order), (string) $order->getOrderCurrencyCode());
    }

    /**
     * @param array<string, string> $fields
     * @param string $action
     * @param string $currency
     * @return string
     */
    private function render($action, array $fields, $currency)
    {
        $action = (string) $action;
        $currency = (string) $currency;
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . self::attribute((string) $name) . '" value="' . self::attribute((string) $value) . '">' . "\n";
        }
        $script = $this->assets->getUrlWithParams('CMI_Payment::js/redirect.js', ['_secure' => true, 'area' => 'frontend']);
        $title = $this->escaper->escapeHtml((string) __('Redirecting to CMI\'s secure payment page'));
        $wait = $this->escaper->escapeHtml((string) __('You are being redirected to CMI\'s secure payment page. Please wait...'));
        $button = $this->escaper->escapeHtml((string) __('Continue to the payment page'));

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title>'
            . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;max-width:520px;margin:15vh auto;padding:0 20px;text-align:center;color:#333}'
            . 'button{margin-top:16px;padding:10px 20px;font-size:16px;cursor:pointer}</style></head><body>'
            . '<p>' . $wait . '</p>'
            . '<form id="cmi-payment-form" method="post" action="' . self::attribute($action) . '">' . $inputs
            . '<button type="submit">' . $button . '</button></form>'
            . '<script src="' . self::attribute($script) . '"></script>'
            . '</body></html>';
    }

    /**
     * An HTML attribute value that the browser decodes back to exactly $value (the signed fields
     * must reach CMI unchanged). Magento 2.0 and 2.1 have no Escaper::escapeHtmlAttr(), and their
     * escapeHtml() leaves existing entities such as "&amp;" as they are.
     * @param string $value
     * @return string
     */
    private static function attribute($value)
    {
        $value = (string) $value;
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
