<?php

use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Core\File\FileExists;

$items = [
  ['bomber-oliva', 'Casaca bomber verde oliva', 'casacas', 160, 128, 'Cierre frontal, bolsillos laterales y puños acanalados. Combínala con un pantalón recto.'],
  ['camisa-celeste', 'Camisa celeste de manga larga', 'camisas', 100, 75, 'Cuello clásico y botones blancos. Llévala cerrada o abierta sobre un polo.'],
  ['chino-arena', 'Pantalón chino arena', 'pantalones', 120, 102, 'Corte recto y bolsillos laterales. Combina con camisas claras y zapatillas.'],
  ['cargo-marino', 'Pantalón cargo azul marino', 'pantalones', 140, 112, 'Bolsillos con solapa en los muslos y pierna recta para un estilo urbano.'],
];
$db = \Drupal::database();
$em = \Drupal::entityTypeManager();
$sizes = [];
foreach ($em->getStorage('commerce_product_attribute_value')->loadByProperties(['attribute' => 'talla']) as $size) {
  $sizes[$size->label()] = $size->id();
}
$stock = ['S' => 8, 'M' => 12, 'L' => 10, 'XL' => 6];
if (array_diff_key($stock, $sizes)) {
  throw new RuntimeException('Faltan tallas');
}
$tx = $db->startTransaction();
try {
  foreach ($items as $i => [$slug, $name, $category, $list, $final, $body]) {
    $alias = '/producto/' . $slug;
    if ($em->getStorage('path_alias')->loadByProperties(['alias' => $alias])) {
      throw new RuntimeException("Ya existe $alias");
    }
    $file = \Drupal::service('file.repository')->writeData(file_get_contents(__DIR__ . "/$i.jpg"), "public://tienda/us-$slug.jpg", FileExists::Error);
    $variations = [];
    foreach ($stock as $label => $units) {
      $v = ProductVariation::create([
        'type' => 'default', 'langcode' => 'es', 'status' => 1, 'uid' => 1,
        'sku' => strtoupper("US-$slug-$label"), 'attribute_talla' => $sizes[$label],
        'weight' => ['number' => 500, 'unit' => 'g'],
        'price' => ['number' => (string) $final, 'currency_code' => 'PEN'],
        'list_price' => ['number' => (string) $list, 'currency_code' => 'PEN'],
      ]);
      $v->save();
      if (!$db->update('us_stock')->fields(['units' => $units])->condition('variation_id', $v->id())->execute()) {
        throw new RuntimeException('Sin inventario');
      }
      $variations[] = $v;
    }
    $p = Product::create([
      'type' => 'default', 'langcode' => 'es', 'status' => 1, 'uid' => 1,
      'title' => $name, 'stores' => [1], 'field_us_category' => $category,
      'field_us_image' => ['target_id' => $file->id(), 'alt' => $name],
      'body' => ['value' => $body, 'format' => 'plain_text'],
    ]);
    $p->setVariations($variations)->save();
    PathAlias::create(['path' => '/product/' . $p->id(), 'alias' => $alias, 'langcode' => 'es'])->save();
    echo $p->id() . " $name\n";
  }
}
catch (\Throwable $e) {
  $tx->rollBack();
  throw $e;
}
unset($tx);
