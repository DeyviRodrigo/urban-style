<?php

namespace Drupal\urbanstyle_stock\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\commerce_payment\PluginForm\PaymentRefundForm;
use Drupal\urbanstyle_stock\Restock;

final class RefundForm extends PaymentRefundForm {

  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    $fields = Restock::fields($this->entity->getOrderId(), 'refunded');
    if ($fields) {
      $form['restock'] = [
        '#type' => 'fieldset', '#tree' => TRUE,
        '#title' => $this->t('Unidades reembolsadas en total por talla'),
        '#description' => $this->t('Para un reembolso parcial, indica el total acumulado por talla. Si solo ajustas el precio o el envío, conserva los valores actuales. Al reembolsar todo el pedido se repondrán todas las unidades pendientes.'),
      ] + $fields;
    }
    return $form;
  }

  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValue($form['#parents']);
    Restock::select($this->entity, $values['restock'] ?? []);
    try {
      parent::submitConfigurationForm($form, $form_state);
    }
    finally {
      Restock::select($this->entity, []);
    }
  }

}
