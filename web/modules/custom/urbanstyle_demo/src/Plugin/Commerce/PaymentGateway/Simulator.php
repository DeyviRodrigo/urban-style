<?php

namespace Drupal\urbanstyle_demo\Plugin\Commerce\PaymentGateway;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\Manual;

#[CommercePaymentGateway(
  id: 'urbanstyle_demo',
  label: new TranslatableMarkup('UrbanStyle • Simulador'),
  display_label: new TranslatableMarkup('Pago'),
  modes: ['test' => new TranslatableMarkup('Prueba')],
  payment_type: 'payment_manual',
  requires_billing_information: FALSE,
)]
final class Simulator extends Manual {

  public static function reference(string $uuid): string {
    return 'DEMO-' . strtoupper(substr(str_replace('-', '', $uuid), 0, 14));
  }

  public function createPayment(PaymentInterface $payment, $received = FALSE) {
    $order = $payment->getOrder();
    $ref = self::reference($order->uuid());
    if ($this->getMode() !== 'test' || $order->getState()->getId() !== 'draft'
      || $order->getData('demo_confirmation') !== [$payment->getPaymentGatewayId(), $ref]
      || !$payment->getAmount()->isPositive() || !$payment->getAmount()->equals($order->getBalance())) {
      throw new PaymentGatewayException('Revisa el medio de pago seleccionado.');
    }
    $payment->setRemoteId($ref);
    $payment->setRemoteState('simulated');
    parent::createPayment($payment, TRUE);
  }

  public function buildPaymentInstructions(PaymentInterface $payment) {
    return ['#plain_text' => 'Referencia de pago · ' . str_replace('DEMO-', 'US-', $payment->getRemoteId())];
  }

}
