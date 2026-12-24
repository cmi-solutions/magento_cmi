/**
 * CMI payment module for Magento 2: CMI at checkout. Place Order creates the order, then the
 * customer is sent to CMI's secure payment page.
 *
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
define([
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/action/redirect-on-success',
    'mage/url'
], function (Component, redirectOnSuccessAction, url) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'CMI_Payment/payment/cmiecom'
        },
        redirectAfterPlaceOrder: false,

        cmiConfig: function () {
            return (window.checkoutConfig.payment || {}).cmiecom || {};
        },

        getDescription: function () {
            return this.cmiConfig().description || '';
        },

        isTestMode: function () {
            return !!this.cmiConfig().testMode;
        },

        getTitle: function () {
            var title = this._super();

            return this.isTestMode() ? title + ' (TEST)' : title;
        },

        getCardsUrl: function () {
            return this.cmiConfig().cardsUrl || '';
        },

        afterPlaceOrder: function () {
            redirectOnSuccessAction.redirectUrl = this.cmiConfig().redirectUrl || url.build('cmi/payment/redirect');
            redirectOnSuccessAction.execute();
        }
    });
});
