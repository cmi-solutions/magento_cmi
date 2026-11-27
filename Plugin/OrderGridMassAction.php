<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Plugin;

use Magento\Backend\Model\UrlInterface;
use Magento\Ui\Component\ActionFactory;
use Magento\Ui\Component\MassAction;

/**
 * "Check CMI" in the actions of the orders grid. Magento 2.0 names the grid's toolbar
 * <container name="listing_top"> and 2.1 and later <listingToolbar name="listing_top">, so no
 * single ui_component file can add the action to both: it is added as a child action here,
 * which MassAction::prepare() lists after Magento's own actions in every version.
 */
class OrderGridMassAction
{
    /** @var ActionFactory */
    private $actionFactory;
    /** @var UrlInterface */
    private $url;

    public function __construct(ActionFactory $actionFactory, UrlInterface $url)
    {
        $this->actionFactory = $actionFactory;
        $this->url = $url;
    }

    /**
     * @param \Magento\Ui\Component\MassAction $subject
     */
    public function beforePrepare(MassAction $subject)
    {
        if ($subject->getContext()->getNamespace() !== 'sales_order_grid' || isset($subject->getChildComponents()['cmi_check'])) {
            return null;
        }
        $subject->addComponent('cmi_check', $this->actionFactory->create([
            'context' => $subject->getContext(),
            'data' => [
                'name' => 'cmi_check',
                'config' => [
                    'type' => 'cmi_check',
                    'label' => (string) __('Check CMI'),
                    'url' => $this->url->getUrl('cmi/transaction/massCheck'),
                ],
            ],
        ]));

        return null;
    }
}
