/**
 * CMI payment module for Magento 2: the "CMI actions" column of the orders grid, one button per
 * action of the order (Check CMI, Confirm, Void, Refund) instead of a menu.
 *
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
define([
    'Magento_Ui/js/grid/columns/actions',
    'CMI_Payment/js/actions'
], function (Actions, cmiActions) {
    'use strict';

    return Actions.extend({
        defaults: {
            bodyTmpl: 'CMI_Payment/grid/cells/cmi-actions'
        },

        /**
         * Runs the action of a button (the order itself is not opened).
         *
         * @param {Object} action
         * @returns {Boolean}
         */
        runCmiAction: function (action) {
            cmiActions.run(action);

            return false;
        },

        /**
         * Button style of an action: Confirm stands out, Check CMI is the lightest.
         *
         * @param {Object} action
         * @returns {String}
         */
        cmiButtonClass: function (action) {
            if (action.index === 'confirm') {
                return 'action-primary';
            }

            return action.index === 'check' ? 'action-default' : 'action-secondary';
        }
    });
});
