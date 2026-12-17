<?php

namespace Drupal\urbanstyle;

use Drupal\commerce_product\Entity\ProductVariationInterface;

final class Offer {

  public static function details(ProductVariationInterface $variation): ?array {
    $list = $variation->getListPrice();
    $price = $variation->getPrice();
    if (!$list || !$price || !$list->isPositive() || $list->getCurrencyCode() !== $price->getCurrencyCode() || !$list->greaterThan($price)) {
      return NULL;
    }
    $formatter = \Drupal::service('commerce_price.currency_formatter');
    $saving = $list->subtract($price);
    return [
      'precio_lista' => $formatter->format($list->getNumber(), $list->getCurrencyCode()),
      'ahorro' => $formatter->format($saving->getNumber(), $list->getCurrencyCode()),
      'porcentaje' => round(100 * $saving->getNumber() / $list->getNumber(), 2),
    ];
  }

}
