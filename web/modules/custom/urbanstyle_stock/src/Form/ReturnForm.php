<?php

namespace Drupal\urbanstyle_stock\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\urbanstyle_stock\Restock;

final class ReturnForm extends FormBase {

  public function getFormId(): string {
    return 'urbanstyle_stock_return';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?OrderInterface $commerce_order = NULL): array {
    $id = $commerce_order->id();
    $form['payments'] = [
      '#type' => 'link', '#title' => $this->t('Ir a pagos para reembolsar'),
      '#url' => Url::fromRoute('entity.commerce_payment.collection', ['commerce_order' => $id]),
    ];
    $fields = Restock::fields($id, 'returned');
    if (!$fields) {
      $form['empty'] = ['#markup' => '<p>Este pedido no tiene salidas de inventario registradas.</p>'];
      return $form;
    }
    $form['order'] = ['#type' => 'value', '#value' => $id];
    $form['units'] = [
      '#type' => 'fieldset', '#tree' => TRUE,
      '#title' => $this->t('Pedido @id · Total de unidades recibidas por talla', ['@id' => $commerce_order->getOrderNumber()]),
      '#description' => $this->t('Incluye las devoluciones anteriores. El inventario solo aumenta por las unidades aún no repuestas. Este registro no devuelve dinero.'),
    ] + $fields;
    $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Registrar devolución')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $n = Restock::apply($form_state->getValue('order'), 'returned', $form_state->getValue('units'));
    $this->messenger()->addStatus($this->t('Devolución registrada. Unidades añadidas al inventario: @n.', ['@n' => $n]));
  }

}
