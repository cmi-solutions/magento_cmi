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
     * A text as HTML: Magento's windows print their title, message and button labels as HTML, and
     * these texts hold the order number, which another extension or an import may have set.
     *
     * @param {*} value
     * @returns {String}
     */
    function escape(value) {
        return $('<div></div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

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
            var box, submit, cancel, buttons;

            if (!/cmi-refund-form|cmi-refund-done/.test(html)) {
                // Not the form (e.g. the admin session expired): open the refund page itself.
                window.location.href = action.href;

                return;
            }
            box = $('<div class="cmi-refund-window"></div>').html(html);
            // The form's own buttons (for the page without JavaScript) become the window's footer.
            submit = box.find('#cmi-refund-submit');
            cancel = box.find('.cmi-refund-cancel');
            box.find('.cmi-refund-buttons').hide();
            buttons = [{
                text: escape($.trim(cancel.text()) || 'Cancel'),
                'class': 'action-secondary',
                click: function () {
                    this.closeModal();
                }
            }];
            if (submit.length) {
                buttons.push({
                    text: escape($.trim(submit.text())),
                    'class': 'action-primary',
                    click: function () {
                        // The form's submit button: the browser checks the amount, then the form asks to confirm.
                        submit[0].click();
                    }
                });
            }
            box.modal({
                title: escape(action.title || action.label),
                type: 'popup',
                modalClass: 'cmi-refund-modal',
                buttons: buttons,
                closed: function () {
                    box.remove();
                }
            });
            // A window the size of its form, centred (Magento's popups are 75% of the page wide).
            box.closest('.modal-inner-wrap').css({
                width: '600px',
                maxWidth: 'calc(100% - 40px)',
                left: 0,
                right: 0,
                marginLeft: 'auto',
                marginRight: 'auto'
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
                    title: escape(action.confirm.title),
                    content: escape(action.confirm.message),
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
