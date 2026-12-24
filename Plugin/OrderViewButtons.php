<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use CMI\Payment\Model\Config\Settings;
use Magento\Framework\AuthorizationInterface;
use Magento\Sales\Block\Adminhtml\Order\View;

/** "Check CMI" button at the top of the order page (Complete Kit). */
class OrderViewButtons
{
    /** @var Settings */
    private $settings;
    /** @var AuthorizationInterface */
    private $authorization;

    public function __construct(Settings $settings, AuthorizationInterface $authorization)
    {
        $this->settings = $settings;
        $this->authorization = $authorization;
    }

    /**
     * @param \Magento\Sales\Block\Adminhtml\Order\View $subject
     * @return void
     */
    public function beforeSetLayout(View $subject)
    {
        $order = $subject->getOrder();
        if (!$order || !$order->getPayment() || $order->getPayment()->getMethod() !== Settings::METHOD_CODE
            || !$this->settings->isApiEnabled((int) $order->getStoreId())
            || !$this->authorization->isAllowed('CMI_Payment::actions')) {
            return;
        }
        $subject->addButton('cmi_check', [
            'label' => __('Check CMI'),
            'class' => 'cmi-check',
            // Posted with the form key (Check CMI updates the order), like the CMI actions of the grid.
            'onclick' => sprintf(
                "require(['CMI_Payment/js/actions'], function (actions) { actions.run({href: '%s'}); }); return false;",
                $subject->getUrl('cmi/transaction/check', ['order_id' => (int) $order->getId()])
            ),
        ]);
    }
}
