<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Sales\Model\Order;

/**
 * The page shown when the customer clicks Cancel on CMI's payment page: the order is cancelled
 * only when the customer confirms it (a form posted with the form key), never by opening a link.
 */
class CancelPage
{
    /** @var Escaper */
    private $escaper;
    /** @var FormKey */
    private $formKey;

    public function __construct(Escaper $escaper, FormKey $formKey)
    {
        $this->escaper = $escaper;
        $this->formKey = $formKey;
    }

    /**
     * @param array<string, string> $fields the order, expiry and Cancel token of the link
     * @param Order $order
     * @param string $action
     * @param mixed[] $fields
     * @param string $keepUrl
     * @return string
     */
    public function render(Order $order, $action, array $fields, $keepUrl)
    {
        $inputs = '<input type="hidden" name="form_key" value="' . $this->attribute($this->formKey->getFormKey()) . '">';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $this->attribute((string) $name) . '" value="' . $this->attribute((string) $value) . '">';
        }
        $title = $this->html((string) __('Cancel your order?'));

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex,nofollow"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title><style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box;'
            . 'background:#fff;color:#344054;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;text-align:center}'
            . 'h1{font-size:20px;margin:0 0 8px}p{margin:0 0 24px;color:#667085}'
            . 'button,a{display:inline-block;margin:6px;padding:12px 24px;border-radius:8px;font-size:15px;font-weight:600;text-decoration:none;cursor:pointer}'
            . 'button{border:0;background:#b42318;color:#fff}a{border:1px solid #d0d5dd;color:#344054}</style></head><body><main>'
            . '<h1>' . $title . '</h1>'
            . '<p>' . $this->html((string) __('Order #%1 has not been paid. If you cancel it, you can no longer pay for it.', (string) $order->getIncrementId())) . '</p>'
            . '<form id="cmi-cancel-form" method="post" action="' . $this->attribute($action) . '">' . $inputs
            . '<button type="submit">' . $this->html((string) __('Yes, cancel my order')) . '</button>'
            . '<a href="' . $this->attribute($keepUrl) . '">' . $this->html((string) __('Keep my order')) . '</a></form>'
            . '</main></body></html>';
    }

    /**
     * @param string $text
     * @return string
     */
    private function html($text)
    {
        return (string) $this->escaper->escapeHtml($text);
    }

    /**
     * @param string $value
     * @return string
     */
    private function attribute($value)
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
