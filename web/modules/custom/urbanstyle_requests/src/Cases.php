<?php

namespace Drupal\urbanstyle_requests;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\urbanstyle_stock\Restock;

final class Cases {

  public const TYPES = ['returned' => 'Devolución', 'refunded' => 'Reembolso'];
  public const STATES = ['pending' => 'Pendiente', 'approved' => 'Aprobada', 'rejected' => 'Rechazada'];

  public static function owner(OrderInterface $commerce_order, AccountInterface $account) {
    return AccessResult::allowedIf($account->isAuthenticated()
      && (int) $commerce_order->getCustomerId() === (int) $account->id()
      && $commerce_order->getPlacedTime() && !in_array($commerce_order->getState()->getId(), ['draft', 'canceled'], TRUE))
      ->cachePerUser()->addCacheableDependency($commerce_order);
  }

  public static function history(int $id): array {
    return \Drupal::database()->select('us_request', 'r')->fields('r')->condition('order_id', $id)
      ->orderBy('id', 'DESC')->execute()->fetchAll();
  }

  public static function find(int $number, bool $lock = FALSE) {
    return \Drupal::database()->select('us_request', 'r')->fields('r')->condition('id', $number)
      ->forUpdate($lock)->execute()->fetchObject();
  }

  public static function link(OrderInterface $order): array {
    $last = self::history($order->id())[0] ?? NULL;
    if ($last && $last->uid != $order->getCustomerId()) {
      $last = NULL;
    }
    return [
      '#type' => 'link',
      '#title' => $last ? self::TYPES[$last->kind] . ' · ' . self::STATES[$last->status] : 'Solicitar devolución o reembolso',
      '#url' => Url::fromRoute('urbanstyle_requests.customer', ['commerce_order' => $order->id()]),
      '#cache' => ['max-age' => 0, 'contexts' => ['user']],
    ];
  }

  public static function listing(): array {
    $q = \Drupal::database()->select('us_request', 'r')->extend(\Drupal\Core\Database\Query\PagerSelectExtender::class);
    $q->fields('r');
    $q->addExpression("CASE WHEN status = 'pending' THEN 0 ELSE 1 END", 'priority');
    $q->orderBy('priority')->orderBy('id', 'DESC');
    $rows = [];
    foreach ($q->limit(30)->execute() as $r) {
      $o = \Drupal::entityTypeManager()->getStorage('commerce_order')->load($r->order_id);
      if (!$o || !$o->access('view')) {
        continue;
      }
      $rows[] = [
        Link::createFromRoute('Solicitud #' . $r->id, 'urbanstyle_requests.review', ['number' => $r->id]),
        $o->getOrderNumber(), self::TYPES[$r->kind], self::STATES[$r->status],
        \Drupal::service('date.formatter')->format($r->created, 'short'),
      ];
    }
    return [
      'table' => ['#type' => 'table', '#header' => ['Solicitud', 'Pedido', 'Tipo', 'Estado', 'Fecha'],
        '#rows' => $rows, '#empty' => 'Todavía no hay solicitudes.'],
      'pager' => ['#type' => 'pager'], '#cache' => ['max-age' => 0],
    ];
  }

  public static function lines(OrderInterface $order): array {
    $lines = [];
    foreach ($order->getItems() as $item) {
      $id = $item->getPurchasedEntityId();
      if (!$id) {
        continue;
      }
      $lines[$id] ??= ['label' => $item->getTitle(), 'units' => 0, 'returned' => 0, 'refunded' => 0, 'total' => NULL];
      $lines[$id]['units'] += (int) $item->getQuantity();
      $price = $item->getAdjustedTotalPrice();
      $lines[$id]['total'] = $lines[$id]['total']?->add($price) ?? $price;
    }
    foreach (self::history($order->id()) as $r) {
      if ($r->status === 'approved') {
        foreach (json_decode($r->items, TRUE) as $id => $qty) {
          if (isset($lines[$id])) {
            $lines[$id][$r->kind] += $qty;
          }
        }
      }
    }
    foreach (Restock::lines($order->id()) as $id => $sale) {
      if (isset($lines[$id])) {
        $lines[$id]['units'] = min($lines[$id]['units'], $sale->units);
        foreach (self::TYPES as $key => $_) {
          $lines[$id][$key] = max($lines[$id][$key], (int) $sale->$key);
        }
      }
    }
    return $lines;
  }

  public static function payments(OrderInterface $order): array {
    $payments = \Drupal::entityTypeManager()->getStorage('commerce_payment')->loadMultipleByOrder($order);
    return array_filter($payments, fn($p) => $p->isCompleted() && $p->getBalance()->isPositive());
  }

  public static function plan(OrderInterface $o, string $kind, array $items): array {
    if (!$items || !isset(self::TYPES[$kind])) {
      throw new \DomainException('Selecciona al menos una unidad.');
    }
    $lines = self::lines($o);
    $sales = Restock::lines($o->id());
    $targets = [];
    $amount = NULL;
    $remaining = 0;
    foreach ($lines as $line) {
      $remaining += $line['units'] - $line[$kind];
    }
    foreach ($items as $id => $qty) {
      $line = $lines[$id] ?? NULL;
      if (!$line || !is_int($qty) || $qty <= 0 || $qty + $line[$kind] > $line['units']) {
        throw new \DomainException('Revisa las cantidades disponibles para esta solicitud.');
      }
      if (isset($sales[$id])) {
        $targets[$id] = $qty + $line[$kind];
      }
      $part = $line['total']->multiply((string) $qty)->divide((string) $line['units']);
      $amount = $amount?->add($part) ?? $part;
    }
    $payments = self::payments($o);
    if (!$payments && ($kind === 'refunded' || !$o->getData('paid_event_dispatched'))) {
      throw new \DomainException('No hay un pago confirmado disponible para esta operación.');
    }
    if ($kind === 'returned') {
      return [$targets, NULL];
    }
    $balance = NULL;
    foreach ($payments as $p) {
      if (!in_array($p->getPaymentGateway()->getPluginId(), ['manual', 'urbanstyle_demo'], TRUE)) {
        throw new \DomainException('Este medio de pago requiere revisión manual.');
      }
      $balance = $balance?->add($p->getBalance()) ?? $p->getBalance();
    }
    $amount = \Drupal::service('commerce_price.rounder')->round($amount);
    if ($remaining === array_sum($items)) {
      $amount = $balance;
    }
    elseif (!$amount->isPositive() || !$amount->lessThan($balance)) {
      throw new \DomainException('El saldo requiere revisión manual en Pagos.');
    }
    return [$targets, $amount];
  }

  private static function lock(int $id): OrderInterface {
    \Drupal::database()->select('commerce_order', 'o')->fields('o', ['order_id'])
      ->condition('order_id', $id)->forUpdate()->execute()->fetchField();
    return \Drupal::entityTypeManager()->getStorage('commerce_order')->loadUnchanged($id);
  }

  public static function create(int $orderId, string $kind, array $items, string $reason): int {
    $db = \Drupal::database();
    $tx = $db->startTransaction();
    $o = self::lock($orderId);
    if (!self::owner($o, \Drupal::currentUser())->isAllowed() || trim($reason) === '') {
      throw new \DomainException('Verifica el pedido y el motivo.');
    }
    if ($db->select('us_request', 'r')->fields('r', ['id'])->condition('order_id', $orderId)
      ->condition('status', 'pending')->forUpdate()->execute()->fetchField()) {
      throw new \DomainException('Ya hay una solicitud pendiente para este pedido.');
    }
    [, $amount] = self::plan($o, $kind, $items);
    $number = (int) $db->insert('us_request')->fields([
      'order_id' => $orderId, 'uid' => $o->getCustomerId(), 'kind' => $kind, 'status' => 'pending',
      'items' => json_encode($items), 'reason' => trim($reason), 'reply' => '',
      'created' => time(), 'reviewer' => 0, 'decided' => 0, 'amount' => (string) $amount,
    ])->execute();
    unset($tx);
    Cache::invalidateTags($o->getCacheTags());
    return $number;
  }

  public static function decide(int $number, bool $approve, string $reply): void {
    $user = \Drupal::currentUser();
    if (!$user->hasPermission('administer commerce_payment') || (!$approve && trim($reply) === '')) {
      throw new \DomainException('Para rechazar, explica el motivo.');
    }
    $db = \Drupal::database();
    $tx = $db->startTransaction();
    try {
      $o = self::lock(self::find($number)->order_id);
      $r = self::find($number, TRUE);
      if (!$o->access('view') || $r->status !== 'pending') {
        throw new \DomainException('Solicitud no disponible o ya resuelta.');
      }
      if ($approve) {
        if ($o->getCustomerId() != $r->uid || in_array($o->getState()->getId(), ['draft', 'canceled'], TRUE)) {
          throw new \DomainException('El pedido cambió. Revisa la solicitud.');
        }
        [$targets, $amount] = self::plan($o, $r->kind, json_decode($r->items, TRUE));
        if ((string) $amount !== $r->amount) {
          throw new \DomainException('Cambió el importe. Rechaza la solicitud para que se vuelva a calcular.');
        }
        if ($r->kind === 'returned') {
          Restock::apply($o->id(), 'returned', $targets);
        }
        else {
          foreach (self::payments($o) as $p) {
            $part = $amount->lessThan($p->getBalance()) ? $amount : $p->getBalance();
            Restock::select($p, $targets);
            try {
              $p->getPaymentGateway()->getPlugin()->refundPayment($p, $part);
            }
            finally {
              Restock::select($p, []);
            }
            $amount = $amount->subtract($part);
            if ($amount->isZero()) {
              break;
            }
          }
          \Drupal::service('commerce_payment.order_updater')->updateOrder($o, TRUE);
        }
      }
      $db->update('us_request')->fields([
        'status' => $approve ? 'approved' : 'rejected', 'reply' => trim($reply),
        'reviewer' => $user->id(), 'decided' => time(),
      ])->condition('id', $number)->execute();
    }
    catch (\Throwable $e) {
      $tx->rollBack();
      throw $e;
    }
    unset($tx);
    Cache::invalidateTags($o->getCacheTags());
  }

}
