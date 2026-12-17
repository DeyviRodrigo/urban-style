<?php

namespace Drupal\urbanstyle_stock;

use Drupal\Core\Cache\Cache;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;

final class Stock {

  public static function units(int $id): int {
    return (int) \Drupal::database()->select('us_stock', 's')->fields('s', ['units'])
      ->condition('variation_id', $id)->execute()->fetchField();
  }

  public static function quantities(OrderInterface $order): array {
    $items = [];
    foreach ($order->getItems() as $item) {
      $v = $item->getPurchasedEntity();
      if ($v instanceof ProductVariationInterface) {
        $qty = (float) $item->getQuantity();
        if ($qty <= 0 || $qty != floor($qty)) {
          throw new \InvalidArgumentException('Cantidad de inventario inválida.');
        }
        $items[$v->id()] = ($items[$v->id()] ?? 0) + (int) $qty;
      }
    }
    ksort($items, SORT_NUMERIC);
    return $items;
  }

  public static function invalidate(array $ids): void {
    Cache::invalidateTags(array_map(fn($id) => 'us_stock:' . $id, $ids));
  }

  // Payment presave runs inside the SQL entity save transaction. A failure
  // rolls back the payment and all of its stock changes together.
  public static function confirm(PaymentInterface $payment): void {
    if ($payment->getState()->getId() !== 'completed' || $payment->getOriginal()?->isCompleted()) {
      return;
    }
    $order = $payment->getOrder();
    if (!$order || !$order->getTotalPrice()?->isPositive()) {
      return;
    }
    $db = \Drupal::database();
    $id = $order->id();
    $db->select('commerce_order', 'o')->fields('o', ['order_id'])->condition('order_id', $id)->forUpdate()->execute()->fetchField();
    if ($db->select('us_stock_sale', 's')->fields('s', ['order_id'])->condition('order_id', $id)->forUpdate()->execute()->fetchField()) {
      return;
    }
    $paid = $payment->getBalance();
    foreach (\Drupal::entityTypeManager()->getStorage('commerce_payment')->loadMultipleByOrder($order) as $other) {
      if ($other->id() != $payment->id() && $other->isCompleted()) {
        $paid = $paid->add($other->getBalance());
      }
    }
    if ($paid->lessThan($order->getTotalPrice()) || $order->getData('paid_event_dispatched') === TRUE) {
      return;
    }
    $items = self::quantities($order);
    foreach ($items as $vid => $qty) {
      $changed = $db->update('us_stock')->expression('units', 'units - :qty', [':qty' => $qty])
        ->condition('variation_id', $vid)->condition('units', $qty, '>=')->execute();
      if (!$changed) {
        throw new \RuntimeException('Stock insuficiente para la variante ' . $vid);
      }
      $db->insert('us_stock_sale')->fields([
        'order_id' => $id, 'variation_id' => $vid, 'units' => $qty,
        'created' => \Drupal::time()->getRequestTime(),
      ])->execute();
    }
    self::invalidate(array_keys($items));
  }

}
