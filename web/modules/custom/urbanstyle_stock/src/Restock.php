<?php

namespace Drupal\urbanstyle_stock;

use Drupal\commerce_payment\Entity\PaymentInterface;

final class Restock {

  // Partial refunds supply the exact variants through the Commerce refund form.
  private static ?\WeakMap $selection = NULL;

  public static function select(PaymentInterface $payment, array $totals): void {
    self::$selection ??= new \WeakMap();
    self::$selection[$payment] = $totals;
  }

  public static function lines(int $order, bool $lock = FALSE): array {
    $query = \Drupal::database()->select('us_stock_sale', 's')->fields('s')
      ->condition('order_id', $order)->orderBy('variation_id');
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAllAssoc('variation_id');
  }

  public static function onRefund(PaymentInterface $payment): void {
    if (!in_array($payment->getState()->getId(), ['refunded', 'partially_refunded'], TRUE)
      || !$payment->getRefundedAmount()?->isPositive()) {
      return;
    }
    $order = $payment->getOrderId();
    $db = \Drupal::database();
    $db->select('commerce_order', 'o')->fields('o', ['order_id'])->condition('order_id', $order)
      ->forUpdate()->execute()->fetchField();
    $full = $payment->getBalance()->isZero();
    if ($full) {
      // A completely refunded instalment is not necessarily the whole order.
      $others = $db->select('commerce_payment', 'p')->fields('p', ['payment_id'])
        ->condition('order_id', $order)->condition('payment_id', $payment->id(), '<>')
        ->isNotNull('completed')->where('amount__number > COALESCE(refunded_amount__number, 0)')
        ->forUpdate()->execute()->fetchField();
      $full = !$others;
    }
    $totals = self::$selection[$payment] ?? [];
    if ($full || $totals) {
      self::apply($order, 'refunded', $totals, $full);
    }
  }

  // Cumulative counts make a repeated submission harmless. A returned and
  // refunded unit represents one physical item, irrespective of event order.
  public static function apply(int $order, string $kind, array $totals, bool $full = FALSE): int {
    if (!in_array($kind, ['returned', 'refunded'], TRUE)) {
      throw new \InvalidArgumentException();
    }
    $db = \Drupal::database();
    $tx = $db->startTransaction();
    $changed = [];
    try {
      $lines = self::lines($order, TRUE);
      if (array_diff_key($totals, $lines)) {
        throw new \InvalidArgumentException('Variante ajena a la venta.');
      }
      foreach ($lines as $id => $line) {
        $target = $full ? (int) $line->units : (int) ($totals[$id] ?? $line->$kind);
        if ($target < 0 || $target > $line->units) {
          throw new \InvalidArgumentException('Cantidad fuera de la venta.');
        }
        if ($target <= $line->$kind) {
          continue;
        }
        $delta = $target - max($line->returned, $line->refunded);
        if ($delta > 0) {
          if (!$db->update('us_stock')->expression('units', 'units + :qty', [':qty' => $delta])
            ->condition('variation_id', $id)->execute()) {
            throw new \RuntimeException('No existe el inventario de la variante ' . $id);
          }
          $changed[$id] = $delta;
        }
        $db->update('us_stock_sale')->fields([$kind => $target])
          ->condition('order_id', $order)->condition('variation_id', $id)->execute();
      }
    }
    catch (\Throwable $e) {
      $tx->rollBack();
      throw $e;
    }
    unset($tx);
    Stock::invalidate(array_keys($changed));
    return array_sum($changed);
  }

  public static function fields(int $order, string $kind): array {
    $fields = [];
    foreach (self::lines($order) as $id => $line) {
      $v = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->load($id);
      $fields[$id] = [
        '#type' => 'number', '#title' => $v ? $v->label() . ' · ' . $v->getSku() : 'Variante ' . $id,
        '#description' => t('Vendidas @n · Devueltas @d · Reembolsadas @r · Repuestas @s', [
          '@n' => $line->units, '@d' => $line->returned, '@r' => $line->refunded,
          '@s' => max($line->returned, $line->refunded),
        ]),
        '#min' => (int) $line->$kind, '#max' => (int) $line->units,
        '#default_value' => (int) $line->$kind, '#required' => TRUE, '#step' => 1,
      ];
    }
    return $fields;
  }

}
