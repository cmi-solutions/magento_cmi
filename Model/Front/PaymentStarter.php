<?php

declare(strict_types=1);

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

    /** Whether the order may (still) be paid with CMI. */
    public function canPay(Order $order, ?Transaction $transaction): bool
    {
        return $order->getPayment() && $order->getPayment()->getMethod() === Settings::METHOD_CODE
            && $this->orders->isAwaiting($order) && !$this->orders->isPaid($order)
            && ($transaction === null || PaymentState::isAwaitingPayment($transaction->getPaymentState()));
    }

    /**
     * The page that posts the signed form to CMI, or null when the order cannot be paid.
     *
     * @param bool $newAttempt a new attempt ("Pay again"): the checks restart
     */
    public function page(Order $order, bool $newAttempt): ?string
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

    /** @param array<string, string> $fields */
    private function render(string $action, array $fields, string $currency): string
    {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $this->escaper->escapeHtmlAttr($name) . '" value="' . $this->escaper->escapeHtmlAttr($value) . '">' . "\n";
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
            . '<form id="cmi-payment-form" method="post" action="' . $this->escaper->escapeHtmlAttr($action) . '">' . $inputs
            . '<button type="submit">' . $button . '</button></form>'
            . '<script src="' . $this->escaper->escapeHtmlAttr($script) . '"></script>'
            . '</body></html>';
    }
}
