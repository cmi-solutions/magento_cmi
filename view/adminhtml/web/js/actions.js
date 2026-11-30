/**
 * CMI payment module for Magento 2: runs a CMI action of the orders grid or of the order's CMI tab.
 * Check CMI is posted at once; Confirm and Void after a confirmation; Refund opens a window with
 * the amount to refund (its form comes from cmi/transaction/refund, which also works as a page).
 *
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */
define([
    'jquery',
    'Magento_Ui/js/modal/confirm',
    'Magento_Ui/js/modal/modal'
], function ($, confirm) {
    'use strict';

    /**
     * Posts to an admin address with the form key, as a form of the page would.
     *
     * @param {String} url
     */
    function post(url) {
        var form = $('<form method="post"></form>').attr('action', url);

        $('<input type="hidden" name="form_key">').val(window.FORM_KEY).appendTo(form);
        form.appendTo(document.body).submit();
    }

    /**
     * Opens the refund window of an order.
     *
     * @param {Object} action
     */
    function refund(action) {
        $.ajax({
            url: action.href,
            type: 'GET',
            data: {isAjax: 'true', form_key: window.FORM_KEY},
            dataType: 'html',
            showLoader: true
        }).done(function (html) {
            var box;

            if (!/cmi-refund-form|cmi-refund-done/.test(html)) {
                // Not the form (e.g. the admin session expired): open the refund page itself.
                window.location.href = action.href;

                return;
            }
            box = $('<div class="cmi-refund-window"></div>').html(html);
            box.on('click', '.cmi-refund-cancel', function () {
                box.modal('closeModal');

                return false;
            });
            box.modal({
                title: action.title || action.label,
                type: 'popup',
                modalClass: 'cmi-refund-modal',
                buttons: [],
                closed: function () {
                    box.remove();
                }
            });
            box.modal('openModal');
            box.find('#cmi-refund-amount').trigger('focus');
        }).fail(function () {
            window.location.href = action.href;
        });
    }

    return {
        /**
         * @param {Object} action href, label, and confirm {title, message} or refund (true)
         */
        run: function (action) {
            if (action.refund) {
                refund(action);

                return;
            }
            if (action.confirm) {
                confirm({
                    title: action.confirm.title,
                    content: action.confirm.message,
                    actions: {
                        confirm: function () {
                            post(action.href);
                        }
                    }
                });

                return;
            }
            post(action.href);
        }
    };
});
