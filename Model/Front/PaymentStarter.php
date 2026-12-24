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

    public function __construct(
        PaymentRequest $paymentRequest,
        TransactionRepository $repository,
        OrderUpdater $orders,
        Escaper $escaper,
        AssetRepository $assets
    ) {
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
        if (!$transaction) {
            return $this->start($order, null, $newAttempt);
        }
        // CMI's callback, a merchant action or the cron may be updating this payment: start the
        // attempt only once they are done, and only if the order is still unpaid then.
        if (!$this->repository->acquireLockWaiting($transaction, 5)) {
            return null;
        }
        try {
            $transaction = $this->repository->refresh($transaction);
            $order = $this->orders->orderOf($transaction) ?: $order;
            if (!$this->canPay($order, $transaction)) {
                return null;
            }

            return $this->start($order, $transaction, $newAttempt);
        } finally {
            $this->repository->releaseLock($transaction);
        }
    }

    /**
     * @param Order $order
     * @param Transaction|null $transaction
     * @param bool $newAttempt
     * @return string|null
     */
    private function start(Order $order, $transaction, $newAttempt)
    {
        if (!$transaction || $newAttempt || $transaction->getPaymentState() !== PaymentState::INITIATED) {
            $transaction = $this->paymentRequest->recordAttempt($order);
            if (!$transaction instanceof Transaction) {
                return null;
            }
        }

        return $this->render($this->paymentRequest->gatewayUrl($order), $this->paymentRequest->formFields($transaction, $order));
    }

    /**
     * The page shown while the customer is sent to CMI: a loader and a short message
     * (js/redirect.js posts the form at once; without JavaScript, a button does it).
     *
     * @param array<string, string> $fields
     * @param string $action
     * @return string
     */
    private function render($action, array $fields)
    {
        $action = (string) $action;
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $this->attribute((string) $name) . '" value="' . $this->attribute((string) $value) . '">' . "\n";
        }
        $language = in_array(isset($fields['lang']) ? $fields['lang'] : '', ['fr', 'en', 'ar'], true) ? $fields['lang'] : 'fr';
        $title = $this->html((string) __('Redirecting to the payment page...'));

        return '<!DOCTYPE html><html lang="' . $language . '"' . ($language === 'ar' ? ' dir="rtl"' : '') . '><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title><style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box;'
            . 'background:#fff;color:#344054;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;text-align:center}'
            . '.spinner{width:44px;height:44px;margin:0 auto 20px;border:4px solid #e4e7ec;border-top-color:#00519e;border-radius:50%;animation:spin .9s linear infinite}'
            . '@keyframes spin{to{transform:rotate(360deg)}}@media (prefers-reduced-motion:reduce){.spinner{animation:none}}'
            . 'p{margin:0}.wait{margin-top:6px;font-size:14px;color:#667085}'
            . 'button{margin-top:24px;padding:12px 24px;border:0;border-radius:8px;background:#00519e;color:#fff;font-size:15px;font-weight:600;cursor:pointer;'
            . 'visibility:hidden;animation:reveal 0s 6s forwards}@keyframes reveal{to{visibility:visible}}</style>'
            // Without JavaScript the button is shown at once; with it, only if the page is still there after a few seconds.
            . '<noscript><style>button{visibility:visible;animation:none}</style></noscript></head><body><main>'
            . '<div class="spinner" role="status" aria-label="' . $title . '"></div>'
            . '<p>' . $title . '</p>'
            . '<p class="wait">' . $this->html((string) __('Please wait, do not close this window.')) . '</p>'
            . '<form id="cmi-payment-form" method="post" action="' . $this->attribute($action) . '">' . $inputs
            . '<button type="submit">' . $this->html((string) __('Continue to the payment page')) . '</button></form>'
            . '</main><script src="' . $this->asset('js/redirect.js') . '"></script></body></html>';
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
