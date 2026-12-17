<?php

namespace Drupal\urbanstyle_requests\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\urbanstyle_requests\Cases;

final class Customer extends FormBase {

  public function getFormId(): string {
    return 'us_request_customer';
  }

  public static function summary($r, array $lines): array {
    $items = [];
    foreach (json_decode($r->items, TRUE) as $id => $qty) {
      $items[] = $qty . ' × ' . ($lines[$id]['label'] ?? 'Variante ' . $id);
    }
    return [
      '#type' => 'fieldset',
      '#title' => Cases::TYPES[$r->kind] . ' #' . $r->id . ' · ' . Cases::STATES[$r->status],
      'date' => ['#plain_text' => \Drupal::service('date.formatter')->format($r->created, 'short')],
      'items' => ['#prefix' => '<p>', '#plain_text' => implode(' · ', $items) . ($r->amount ? ' · ' . $r->amount : ''), '#suffix' => '</p>'],
      'reason' => ['#prefix' => '<p>', '#plain_text' => 'Motivo del cliente — ' . $r->reason, '#suffix' => '</p>'],
      'reply' => ['#prefix' => '<p>', '#plain_text' => $r->reply ? 'Respuesta de la tienda — ' . $r->reply : '', '#suffix' => '</p>'],
    ];
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?OrderInterface $commerce_order = NULL): array {
    $o = $commerce_order;
    $form['back'] = ['#type' => 'link', '#title' => '‹ Mis pedidos', '#url' => Url::fromRoute('view.commerce_user_orders.order_page', ['user' => $o->getCustomerId()])];
    $form['title'] = ['#markup' => $this->t('<h2>Pedido @number</h2>', ['@number' => $o->getOrderNumber()])];
    $lines = Cases::lines($o);
    $pending = FALSE;
    foreach (Cases::history($o->id()) as $r) {
      if ($r->uid == $this->currentUser()->id()) {
        $form['case_' . $r->id] = self::summary($r, $lines);
      }
      $pending = $pending || $r->status === 'pending';
    }
    if ($pending) {
      $form['note'] = ['#markup' => '<p>La tienda está revisando la solicitud. Aquí aparecerá la respuesta.</p>'];
      return $form;
    }
    $types = [];
    $paid = Cases::payments($o);
    foreach ($lines as $line) {
      foreach (Cases::TYPES as $key => $label) {
        if ($line['units'] > $line[$key] && ($paid || ($key === 'returned' && $o->getData('paid_event_dispatched')))) {
          $types[$key] = $label;
        }
      }
    }
    if (!$types) {
      $form['note'] = ['#markup' => '<p>No hay unidades disponibles para una nueva solicitud.</p>'];
      return $form;
    }
    $form['order'] = ['#type' => 'value', '#value' => $o->id()];
    $form['kind'] = ['#type' => 'select', '#title' => '¿Qué necesitas?', '#options' => $types, '#required' => TRUE,
      '#description' => 'La devolución registra la entrega del artículo. El reembolso devuelve el importe simulado. Al reembolsar el último artículo se incluye el saldo del envío.'];
    $form['items'] = ['#type' => 'fieldset', '#title' => 'Unidades que solicitas ahora', '#tree' => TRUE];
    foreach ($lines as $id => $line) {
      $left = $line['units'] - $line['returned'];
      $credit = $paid ? $line['units'] - $line['refunded'] : 0;
      if (max($left, $credit) > 0) {
        $form['items'][$id] = [
          '#type' => 'number', '#title' => $line['label'], '#min' => 0, '#max' => max($left, $credit),
          '#default_value' => 0, '#step' => 1,
          '#description' => "Disponibles para devolución $left · Para reembolso $credit",
        ];
      }
    }
    $form['reason'] = ['#type' => 'textarea', '#title' => 'Motivo de la solicitud', '#rows' => 3, '#maxlength' => 800, '#required' => TRUE];
    $form['send'] = ['#type' => 'submit', '#value' => 'Enviar solicitud'];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $state): void {
    if ($state->hasAnyErrors()) {
      return;
    }
    $items = array_filter(array_map('intval', $state->getValue('items', [])));
    $state->set('quantities', $items);
    try {
      Cases::plan(\Drupal::entityTypeManager()->getStorage('commerce_order')->load($state->getValue('order')), $state->getValue('kind'), $items);
    }
    catch (\DomainException $e) {
      $state->setErrorByName('items', $e->getMessage());
    }
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    try {
      $id = Cases::create($state->getValue('order'), $state->getValue('kind'), $state->get('quantities'), $state->getValue('reason'));
      $this->messenger()->addStatus($this->t('Solicitud #@id enviada. Está pendiente de revisión.', ['@id' => $id]));
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
