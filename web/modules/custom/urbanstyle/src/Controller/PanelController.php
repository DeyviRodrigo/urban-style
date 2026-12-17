<?php

namespace Drupal\urbanstyle\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Provides a sign-in entry point and shortcuts for store administrators.
 */
final class PanelController extends ControllerBase {

  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($account->isAnonymous())
      ->addCacheContexts(['user.roles:anonymous'])
      ->orIf(AccessResult::allowedIfHasPermission($account, 'access commerce administration pages'));
  }

  public function show(): array|RedirectResponse {
    $account = $this->currentUser();
    if ($account->isAnonymous()) {
      return $this->redirect('user.login', [], [
        'query' => ['destination' => Url::fromRoute('urbanstyle.panel')->toString()],
      ]);
    }

    $sections = [
      ['entity.commerce_product.collection', 'Productos', 'Edita fotos, precios, categorías y variantes.'],
      ['entity.commerce_order.collection', 'Pedidos', 'Revisa los pedidos y actualiza su estado.'],
      ['entity.commerce_payment_gateway.collection', 'Métodos de pago', 'Configura las opciones de cobro de la tienda.'],
      ['entity.commerce_shipping_method.collection', 'Envío y recojo', 'Administra las modalidades y tarifas de entrega.'],
      ['entity.commerce_store.collection', 'Datos de la tienda', 'Gestiona el nombre, correo y moneda de la tienda.'],
      ['entity.commerce_checkout_flow.collection', 'Proceso de compra', 'Ajusta los pasos que sigue el cliente para hacer un pedido.'],
    ];
    $cards = [];
    foreach ($sections as [$route, $label, $description]) {
      $url = Url::fromRoute($route);
      if ($url->access($account)) {
        $cards[] = ['title' => $label, 'description' => $description, 'url' => $url->toString()];
      }
    }

    $addProduct = Url::fromRoute('entity.commerce_product.add_form', ['commerce_product_type' => 'default']);
    return [
      '#theme' => 'urbanstyle_panel',
      '#cards' => $cards,
      '#storefront' => Url::fromRoute('urbanstyle.catalog')->toString(),
      '#add_product' => $addProduct->access($account) ? $addProduct->toString() : '',
      '#attached' => ['library' => ['urbanstyle/panel']],
      '#cache' => ['max-age' => 0],
    ];
  }

}
