<?php

namespace Drupal\urbanstyle_stock;

use Drupal\commerce\Context;
use Drupal\commerce_order\AvailabilityCheckerInterface;
use Drupal\commerce_order\AvailabilityResult;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;

final class Checker implements AvailabilityCheckerInterface {

  public function applies(OrderItemInterface $order_item) {
    return $order_item->getPurchasedEntity() instanceof ProductVariationInterface;
  }

  public function check(OrderItemInterface $order_item, Context $context) {
    $v = $order_item->getPurchasedEntity();
    $count = Stock::units($v->id());
    $qty = (float) $order_item->getQuantity();
    if ($qty <= 0 || floor($qty) != $qty || $qty > $count) {
      return AvailabilityResult::unavailable(t('@item tiene @n unidades disponibles. Elige una cantidad entera dentro del stock.', [
        '@item' => $v->label(), '@n' => $count,
      ]));
    }
    return AvailabilityResult::neutral();
  }

}
