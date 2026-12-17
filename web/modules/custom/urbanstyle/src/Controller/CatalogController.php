<?php

namespace Drupal\urbanstyle\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;

/**
 * Renders the storefront from published Commerce products.
 */
final class CatalogController extends ControllerBase {

  public function show(Request $request): array {
    $categories = [
      'descuentos' => 'Descuentos',
      'casacas' => 'Casacas',
      'camisas' => 'Camisas',
      'pantalones' => 'Pantalones',
      'zapatillas' => 'Zapatillas',
    ];
    $sortOptions = [
      'destacados' => 'Destacados',
      'menor-precio' => 'Menor precio',
      'mayor-precio' => 'Mayor precio',
      'nombre' => 'Nombre (A–Z)',
    ];
    $params = $request->query->all();
    $category = is_string($params['categoria'] ?? NULL) ? $params['categoria'] : '';
    $category = isset($categories[$category]) ? $category : '';
    $search = is_string($params['q'] ?? NULL) ? mb_substr(trim($params['q']), 0, 80) : '';
    $sort = is_string($params['orden'] ?? NULL) ? $params['orden'] : '';
    $sort = isset($sortOptions[$sort]) ? $sort : 'destacados';
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $query = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'default')
      ->condition('status', 1)
      ->exists('field_us_category')
      ->sort('product_id');
    if ($category !== '' && $category !== 'descuentos') {
      $query->condition('field_us_category', $category);
    }
    if ($search !== '') {
      $query->condition($query->orConditionGroup()
        ->condition('title', $search, 'CONTAINS')
        ->condition('body.value', $search, 'CONTAINS'));
    }

    $cache = (new CacheableMetadata())
      ->setCacheTags(['commerce_product_list', 'commerce_product_variation_list', 'file_list', 'config:field.storage.commerce_product.field_us_category'])
      ->setCacheContexts(['url.query_args:categoria', 'url.query_args:q', 'url.query_args:orden', 'languages:language_interface', 'user.permissions']);
    $products = [];
    $fileUrls = \Drupal::service('file_url_generator');
    $currencyFormatter = \Drupal::service('commerce_price.currency_formatter');
    foreach ($storage->loadMultiple($query->execute()) as $product) {
      $access = $product->access('view', NULL, TRUE);
      $cache->addCacheableDependency($product)->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }
      $variation = $product->getDefaultVariation();
      if (!$variation || !$variation->getPrice()) {
        continue;
      }
      $cache->addCacheableDependency($variation);
      $image = $product->get('field_us_image')->first();
      $file = $image?->entity;
      $price = $variation->getPrice();
      $offer = \Drupal\urbanstyle\Offer::details($variation);
      if ($category === 'descuentos' && !$offer) {
        continue;
      }
      $link = $product->toUrl()->toString(TRUE);
      $cache->addCacheableDependency($link);
      if ($file) {
        $cache->addCacheableDependency($file);
      }
      $products[] = [
        'title' => $product->label(),
        'category' => $categories[$product->get('field_us_category')->value] ?? '',
        'image' => $file ? $fileUrls->generateString($file->getFileUri()) : '',
        'alt' => $image?->alt ?? '',
        'price' => $currencyFormatter->format($price->getNumber(), $price->getCurrencyCode()),
        'offer' => $offer,
        'amount' => $price->getNumber(),
        'url' => $link->getGeneratedUrl(),
      ];
    }
    if ($sort === 'menor-precio' || $sort === 'mayor-precio') {
      usort($products, static function (array $a, array $b) use ($sort): int {
        $comparison = bccomp($a['amount'], $b['amount'], 2);
        return $sort === 'menor-precio' ? $comparison : -$comparison;
      });
    }
    elseif ($sort === 'nombre') {
      $collator = new \Collator('es_PE');
      usort($products, static fn (array $a, array $b): int => $collator->compare($a['title'], $b['title']));
    }

    $filters = [];
    foreach (['' => 'Todo'] + $categories as $key => $label) {
      $filterQuery = array_filter(['categoria' => $key, 'q' => $search, 'orden' => $sort === 'destacados' ? '' : $sort], static fn ($value) => $value !== '');
      $link = Url::fromRoute('urbanstyle.catalog', [], ['query' => $filterQuery, 'fragment' => 'catalogo'])->toString(TRUE);
      $cache->addCacheableDependency($link);
      $filters[] = ['label' => $label, 'selected' => $key === $category, 'url' => $link->getGeneratedUrl()];
    }
    $catalogUrl = Url::fromRoute('urbanstyle.catalog', [], ['fragment' => 'catalogo'])->toString(TRUE);
    $cache->addCacheableDependency($catalogUrl);
    $build = [
      '#theme' => 'urbanstyle_catalog',
      '#products' => $products,
      '#categories' => $filters,
      '#category' => $category,
      '#search' => $search,
      '#sort' => $sort,
      '#sort_options' => $sortOptions,
      '#catalog_url' => $catalogUrl->getGeneratedUrl(),
      '#hero_image' => $fileUrls->generateString('public://tienda/casaca impermeable hombre.jpg'),
    ];
    $cache->applyTo($build);
    return $build;
  }

}
