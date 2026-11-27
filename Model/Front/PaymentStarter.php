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
use Magento\Directory\Model\CurrencyFactory;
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
    /** @var CurrencyFactory */
    private $currencies;

    public function __construct(
        PaymentRequest $paymentRequest,
        TransactionRepository $repository,
        OrderUpdater $orders,
        Escaper $escaper,
        AssetRepository $assets,
        CurrencyFactory $currencies
    ) {
        $this->paymentRequest = $paymentRequest;
        $this->repository = $repository;
        $this->orders = $orders;
        $this->escaper = $escaper;
        $this->assets = $assets;
        $this->currencies = $currencies;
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

        return $this->render($this->paymentRequest->gatewayUrl($order), $this->paymentRequest->formFields($transaction, $order), $order);
    }

    /**
     * The page shown while the customer is sent to CMI: the order, the amount charged by CMI and a
     * button for browsers without JavaScript (js/redirect.js posts the form at once).
     *
     * @param array<string, string> $fields
     * @param string $action
     * @return string
     */
    private function render($action, array $fields, Order $order)
    {
        $action = (string) $action;
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $this->attribute((string) $name) . '" value="' . $this->attribute((string) $value) . '">' . "\n";
        }
        $language = in_array(isset($fields['lang']) ? $fields['lang'] : '', ['fr', 'en', 'ar'], true) ? $fields['lang'] : 'fr';
        $title = $this->html((string) __('Redirecting to secure payment'));
        $charged = $this->currencies->create()->load('MAD')->formatTxt((float) (isset($fields['amount']) ? $fields['amount'] : 0));
        $rows = $this->row((string) __('Shop'), (string) $order->getStore()->getFrontendName())
            . $this->row((string) __('Order'), (string) $order->getIncrementId());
        if ((string) $order->getOrderCurrencyCode() !== 'MAD') {
            $rows .= $this->row((string) __('Order total'), (string) $order->getOrderCurrency()->formatTxt((float) $order->getGrandTotal()));
        }
        $rows .= $this->row((string) __('Amount to pay'), $charged, 'total');

        return '<!DOCTYPE html><html lang="' . $language . '"' . ($language === 'ar' ? ' dir="rtl"' : '') . '><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title><style>'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;'
            . 'background:#f2f4f7;color:#1f2937;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif}'
            . '.card{width:100%;max-width:440px;background:#fff;border-radius:14px;box-shadow:0 12px 32px rgba(16,24,40,.10);padding:32px 28px;text-align:center}'
            . '.logo{height:52px}h1{font-size:20px;margin:18px 0 6px}.lead{margin:0;color:#667085;font-size:14px}'
            . '.summary{margin:22px 0 4px;border:1px solid #e4e7ec;border-radius:10px;text-align:start}'
            . '.row{display:flex;justify-content:space-between;gap:12px;padding:10px 14px;font-size:14px}.row+.row{border-top:1px solid #f2f4f7}'
            . '.row span{color:#667085}.total strong{font-size:17px;color:#101828}'
            . '.spinner{width:34px;height:34px;margin:22px auto 6px;border:3px solid #e4e7ec;border-top-color:#00519e;border-radius:50%;animation:spin .9s linear infinite}'
            . '@keyframes spin{to{transform:rotate(360deg)}}@media (prefers-reduced-motion:reduce){.spinner{animation:none}}'
            . '.wait{font-size:14px;color:#344054;margin:0}'
            . 'button{margin-top:20px;width:100%;padding:12px 16px;border:0;border-radius:8px;background:#00519e;color:#fff;font-size:15px;font-weight:600;cursor:pointer}'
            . 'button:hover{background:#003f7d}.secure{margin-top:18px;display:flex;align-items:center;justify-content:center;gap:6px;font-size:12px;color:#667085}'
            . '.cards{margin-top:10px;height:22px}</style></head><body><main class="card">'
            . '<img class="logo" src="' . $this->asset('images/cmi.png') . '" alt="CMI">'
            . '<h1>' . $title . '</h1>'
            . '<p class="lead">' . $this->html((string) __('You are being redirected to the secure payment page of CMI. Please do not close this window.')) . '</p>'
            . '<div class="summary">' . $rows . '</div>'
            . '<div class="spinner" role="status" aria-label="' . $title . '"></div>'
            . '<p class="wait">' . $this->html((string) __('Please wait...')) . '</p>'
            . '<form id="cmi-payment-form" method="post" action="' . $this->attribute($action) . '">' . $inputs
            . '<button type="submit">' . $this->html((string) __('Continue to the payment page')) . '</button></form>'
            . '<div class="secure"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">'
            . '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>'
            . $this->html((string) __('Payment secured by CMI (3-D Secure)')) . '</div>'
            . '<img class="cards" src="' . $this->asset('images/cards.png') . '" alt="">'
            . '</main><script src="' . $this->asset('js/redirect.js') . '"></script></body></html>';
    }

    /**
     * @param string $label
     * @param string $value
     * @param string $class
     * @return string
     */
    private function row($label, $value, $class = '')
    {
        $label = (string) $label;
        $value = (string) $value;
        $class = (string) $class;
        return '<div class="row' . ($class !== '' ? ' ' . $class : '') . '"><span>' . $this->html($label) . '</span><strong>' . $this->html($value) . '</strong></div>';
    }

    /**
     * @param string $file
     * @return string
     */
    private function asset($file)
    {
        $file = (string) $file;
        return $this->attribute($this->assets->getUrlWithParams('CMI_Payment::' . $file, ['_secure' => true, 'area' => 'frontend']));
    }

    /**
     * @param string $text
     * @return string
     */
    private function html($text)
    {
        $text = (string) $text;
        return (string) $this->escaper->escapeHtml($text);
    }

    /**
     * An HTML attribute value that the browser decodes back to exactly $value (signed fields).
     *
     * @param string $value
     * @return string
     */
    private function attribute($value)
    {
        $value = (string) $value;
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
