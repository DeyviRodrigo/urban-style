(function (Drupal, $, once) {
  Drupal.behaviors.urbanstyleCheckout = {
    attach() {
      once('urbanstyle-checkout', 'body').forEach(() => {
        const lockNextButton = () => {
          const button = document.querySelector('form.commerce-checkout-flow [data-drupal-selector="edit-actions-next"]');
          if (button && !button.disabled) {
            button.disabled = true;
            button.dataset.urbanstylePending = 'true';
          }
        };
        const unlockNextButton = () => {
          const button = document.querySelector('form.commerce-checkout-flow [data-urbanstyle-pending]');
          if (button) {
            button.disabled = false;
            delete button.dataset.urbanstylePending;
          }
        };

        $(document).on('ajaxStart.urbanstyleCheckout', lockNextButton);
        $(document).on('ajaxStop.urbanstyleCheckout', unlockNextButton);
      });
    },
  };
})(Drupal, jQuery, once);
