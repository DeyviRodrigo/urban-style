<?php

namespace Drupal\urbanstyle_requests\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\urbanstyle_requests\Cases;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class Review extends FormBase {

  public function getFormId(): string {
    return 'us_request_review';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $number = NULL): array {
    $r = Cases::find($number);
    $o = $r ? \Drupal::entityTypeManager()->getStorage('commerce_order')->load($r->order_id) : NULL;
    if (!$o || !$o->access('view')) {
      throw new NotFoundHttpException();
    }
    $form['back'] = ['#type' => 'link', '#title' => '‹ Solicitudes', '#url' => Url::fromRoute('urbanstyle_requests.list')];
    $form['order'] = ['#type' => 'link', '#title' => 'Ver pedido ' . $o->getOrderNumber(), '#url' => $o->toUrl(), '#prefix' => '<p>', '#suffix' => '</p>'];
    $form['summary'] = Customer::summary($r, Cases::lines($o));
    if ($r->status === 'pending') {
      $form['number'] = ['#type' => 'value', '#value' => $number];
      $form['info'] = ['#markup' => $r->kind === 'returned'
        ? '<p>Aprueba cuando recibas los artículos. Se registrará la devolución sin devolver dinero.</p>'
        : '<p>Al aprobar se registrará el reembolso simulado y se repondrán las unidades pendientes.</p>'];
      $form['reply'] = ['#type' => 'textarea', '#title' => 'Respuesta al cliente', '#description' => 'Obligatoria para rechazar.', '#maxlength' => 800, '#rows' => 3];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['approve'] = ['#type' => 'submit', '#name' => 'approve', '#value' => 'Aprobar solicitud', '#button_type' => 'primary'];
      $form['actions']['reject'] = ['#type' => 'submit', '#name' => 'reject', '#value' => 'Rechazar solicitud'];
    }
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $state): void {
    $action = $state->getTriggeringElement()['#name'] ?? '';
    if (!in_array($action, ['approve', 'reject'], TRUE) || !isset($state->getUserInput()[$action])) {
      $state->setErrorByName('reply', 'Selecciona una acción.');
    }
    elseif ($action === 'reject' && trim((string) $state->getValue('reply')) === '') {
      $state->setErrorByName('reply', 'Explica el motivo del rechazo.');
    }
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    $approve = $state->getTriggeringElement()['#name'] === 'approve';
    try {
      Cases::decide($state->getValue('number'), $approve, (string) $state->getValue('reply'));
      $this->messenger()->addStatus($approve ? 'Solicitud aprobada.' : 'Solicitud rechazada.');
      $state->setRedirect('urbanstyle_requests.list');
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
