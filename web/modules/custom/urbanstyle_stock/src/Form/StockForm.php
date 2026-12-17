<?php

namespace Drupal\urbanstyle_stock\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\urbanstyle_stock\Stock;

final class StockForm extends FormBase {

  public function getFormId(): string {
    return 'urbanstyle_stock_manage';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $all = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->loadMultiple();
    $units = \Drupal::database()->select('us_stock', 's')->fields('s', ['variation_id', 'units'])->execute()->fetchAllKeyed();
    $form['intro'] = ['#markup' => $this->t('@n variantes · @total unidades. El pago completo descuenta las unidades. Las nuevas tallas empiezan en cero.', [
      '@n' => count($all), '@total' => array_sum($units),
    ])];
    $form['rows'] = [
      '#type' => 'table', '#tree' => TRUE,
      '#header' => ['Producto', 'Talla', 'SKU', 'Unidades'],
      '#empty' => $this->t('Sin variantes.'),
    ];
    foreach ($all as $id => $v) {
      if (!isset($units[$id]) || !$v->access('update')) {
        continue;
      }
      $size = $v->hasField('attribute_talla') ? $v->get('attribute_talla')->entity?->label() : NULL;
      $form['rows'][$id] = [
        'product' => ['#plain_text' => $v->getProduct()?->label() ?? $v->label()],
        'size' => ['#plain_text' => $size ?? '—'],
        'sku' => ['#plain_text' => $v->getSku()],
        'stock' => [
          'old' => ['#type' => 'hidden', '#default_value' => $units[$id]],
          'units' => ['#type' => 'number', '#title' => $v->label(), '#title_display' => 'invisible',
            '#required' => TRUE, '#min' => 0, '#max' => 999999, '#step' => 1, '#default_value' => $units[$id]],
        ],
      ];
    }
    $form['save'] = ['#type' => 'submit', '#value' => $this->t('Guardar inventario')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $db = \Drupal::database();
    $changed = [];
    $tx = $db->startTransaction();
    foreach ($form_state->getValue('rows', []) as $id => $row) {
      $s = $row['stock'];
      if ((int) $s['units'] === (int) $s['old']) {
        continue;
      }
      if (!$db->update('us_stock')->fields(['units' => (int) $s['units']])
        ->condition('variation_id', $id)->condition('units', (int) $s['old'])->execute()) {
        $tx->rollBack();
        $this->messenger()->addError($this->t('El stock cambió mientras editabas. No se guardó ningún ajuste. Revisa los valores actuales.'));
        return;
      }
      $changed[] = $id;
    }
    unset($tx);
    Stock::invalidate($changed);
    $this->messenger()->addStatus($this->t('Variantes actualizadas: @n.', ['@n' => count($changed)]));
  }

}
