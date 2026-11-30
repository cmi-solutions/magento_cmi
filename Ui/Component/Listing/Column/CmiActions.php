<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Ui\Component\Listing\Column;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Service\AdminActions;
use CMI\Payment\Model\Source\PaymentStateOptions;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "CMI actions" column of the orders grid (Complete Kit): buttons for Check CMI on every CMI order,
 * Confirm and Void on a pre-authorized payment, Refund on a captured one (a window to enter the
 * amount). Only the actions the admin user is allowed to do are shown. The buttons are drawn and run
 * by view/adminhtml/web/js/grid/columns/cmi-actions.js.
 */
class CmiActions extends Column
{
    /** @var UrlInterface */
    private $urls;
    /** @var Settings */
    private $settings;
    /** @var AdminActions */
    private $actions;

    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        UrlInterface $urls,
        Settings $settings,
        AdminActions $actions,
        array $components = [],
        array $data = []
    ) {
        $this->urls = $urls;
        $this->settings = $settings;
        $this->actions = $actions;
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param mixed[] $dataSource
     */
    public function prepareDataSource(array $dataSource)
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }
        $name = (string) $this->getData('name');
        foreach ($dataSource['data']['items'] as &$item) {
            $state = PaymentStateOptions::paymentState((string) (isset($item['cmi_state']) ? $item['cmi_state'] : ''));
            if ($state === '' || empty($item['entity_id'])) {
                continue;
            }
            $params = ['order_id' => (int) $item['entity_id'], 'back' => 'grid'];
            $number = (string) (isset($item['increment_id']) ? $item['increment_id'] : '');
            $links = [];
            foreach (AdminActions::forState($state, $this->settings->isApiEnabled((int) (isset($item['store_id']) ? $item['store_id'] : 0))) as $action) {
                if (!$this->actions->isAllowed($action)) {
                    continue;
                }
                switch ($action) {
                    case AdminActions::CHECK:
                        $links[$action] = ['href' => $this->urls->getUrl('cmi/transaction/check', $params), 'label' => __('Check CMI'), 'post' => true];
                        break;
                    case AdminActions::CONFIRM:
                        $links[$action] = [
                            'href' => $this->urls->getUrl('cmi/transaction/confirm', $params),
                            'label' => __('Confirm'),
                            'post' => true,
                            'confirm' => [
                                'title' => __('Confirm the payment'),
                                'message' => __('Capture the pre-authorized payment of order #%1 on CMI? The order is invoiced.', $number),
                            ],
                        ];
                        break;
                    case AdminActions::VOID:
                        $links[$action] = [
                            'href' => $this->urls->getUrl('cmi/transaction/voidPreauth', $params),
                            'label' => __('Void'),
                            'post' => true,
                            'confirm' => [
                                'title' => __('Void the payment'),
                                'message' => __('Void the pre-authorization of order #%1 on CMI and cancel the order? The customer will not be charged.', $number),
                            ],
                        ];
                        break;
                    case AdminActions::REFUND:
                        $links[$action] = [
                            'href' => $this->urls->getUrl('cmi/transaction/refund', $params),
                            'label' => __('Refund'),
                            'refund' => true,
                            'title' => __('Refund on CMI: order #%1', $number),
                        ];
                        break;
                }
            }
            if ($links) {
                $item[$name] = $links;
            }
        }

        return $dataSource;
    }
}
