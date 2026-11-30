/**
 * CMI payment module for Magento 2: a button of the order's CMI tab that runs a CMI action
 * (data-mage-init with the action: href, label, refund or confirm).
 *
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
define([
    'jquery',
    'CMI_Payment/js/actions'
], function ($, cmiActions) {
    'use strict';

    return function (config, element) {
        $(element).on('click', function (event) {
            event.preventDefault();
            cmiActions.run(config);
        });
    };
});
