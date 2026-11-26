/**
 * CMI payment module for Magento 2.
 *
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push({
        type: 'cmiecom',
        component: 'CMI_Payment/js/view/payment/method-renderer/cmiecom-method'
    });

    return Component.extend({});
});
