<?php

/**
 * Actualiza los nombres de los medios de pago de UrbanStyle.
 */
function urbanstyle_demo_post_update_payment_labels(): void {
  $factory = \Drupal::configFactory();
  foreach (['demo_tarjeta', 'demo_yape', 'demo_deposito'] as $id) {
    $config = $factory->getEditable('commerce_payment.commerce_payment_gateway.' . $id);
    if ($config->get('plugin') !== 'urbanstyle_demo') {
      continue;
    }
    $changed = FALSE;
    foreach (['label', 'configuration.display_label'] as $key) {
      $label = $config->get($key);
      if (is_string($label) && str_ends_with($label, ' (simulación)')) {
        $changed = TRUE;
        $config->set($key, substr($label, 0, -strlen(' (simulación)')));
      }
    }
    if ($changed) {
      $config->save(TRUE);
    }
  }
}
