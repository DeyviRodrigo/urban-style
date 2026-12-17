<?php
// Run once with Drush php:script on the UrbanStyle store.
$storage = \Drupal::entityTypeManager()->getStorage('commerce_product');
$exclude = [
  8 => 'Casaca de abrigo para mujer',
  11 => 'Pantalón cargo infantil',
  13 => 'Zapatillas urbanas Ultra Zero',
  16 => 'Zapatillas New Balance unisex',
];
foreach ($exclude as $id => $name) {
  if ($storage->load($id)?->label() !== $name) {
    throw new RuntimeException("Revisa el producto $id antes de continuar.");
  }
}
foreach ($storage->loadMultiple(array_keys($exclude)) as $product) {
  if ($product->isPublished()) {
    $product->setUnpublished()->save();
  }
}
$config = \Drupal::configFactory()->getEditable('views.view.commerce_user_orders');
$path = 'display.default.display_options.empty.area.content.value';
if ($config->get($path) === 'You have not placed any orders with us yet.') {
  $config->set($path, 'Aún no tienes pedidos.')->save();
}
$locale = \Drupal::service('locale.storage');
foreach ([
  'Your shopping cart is empty.' => 'Tu carrito está vacío.',
  'Your shopping cart has been updated.' => 'Actualizamos tu carrito.',
  'Your shopping cart has been emptied.' => 'Tu carrito está vacío.',
  '@entity added to <a href=":url">your cart</a>.' => 'Agregaste @entity a <a href=":url">tu carrito</a>.',
] as $source => $text) {
  $translation = $locale->findTranslation(['source' => $source, 'language' => 'es', 'context' => '']);
  if ($translation) {
    $translation->setString($text)->setCustomized(TRUE)->save();
  }
}

foreach (['Completed' => 'Completado', 'Canceled' => 'Cancelado', 'Draft' => 'Borrador', 'Fulfillment' => 'En preparación', 'Validation' => 'En revisión'] as $source => $text) {
  $original = $locale->findString(['source' => $source, 'context' => 'workflow state']);
  if ($original) {
    $keys = ['lid' => $original->getId(), 'language' => 'es'];
    $translation = $locale->findTranslation($keys);
    if (!$translation || !$translation->isTranslation()) {
      $translation = $locale->createTranslation($keys);
    }
    $translation->setString($text)->setCustomized(TRUE)->save();
  }
}
