/**
 * CMI payment module for Magento 2: posts the signed payment form to CMI's page.
 */
(function () {
    'use strict';
    var form = document.getElementById('cmi-payment-form');
    if (form) {
        form.submit();
    }
}());
