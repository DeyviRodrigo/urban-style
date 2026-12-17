<?php

namespace Drupal\urbanstyle\Controller;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Answers customer order questions and forwards store questions to n8n.
 */
final class ChatController extends ControllerBase {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly FloodInterface $flood,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('http_client'), $container->get('flood'));
  }

  public function send(Request $request): JsonResponse {
    $origin = $request->headers->get('Origin');
    if ($origin !== NULL && $origin !== $request->getSchemeAndHttpHost()) {
      return $this->error('No se pudo enviar el mensaje desde este sitio.', 403);
    }
    if ($request->getContentTypeFormat() !== 'json') {
      return $this->error('Vuelve a abrir el chat e inténtalo de nuevo.', 415);
    }
    $body = $request->getContent();
    if (strlen($body) > 8192) {
      return $this->error('El mensaje es demasiado largo.', 413);
    }
    $input = json_decode($body, TRUE, 8);
    $message = is_string($input['message'] ?? NULL) ? trim($input['message']) : '';
    if ($message === '' || mb_strlen($message) > 650) {
      return $this->error('Escribe un mensaje de hasta 650 caracteres.', 400);
    }

    $customer = (int) $this->currentUser()->id();
    if (!$this->flood->isAllowed('urbanstyle.chat.client', 25, 600, (string) $customer)) {
      return $this->error('El chat recibió muchas consultas. Inténtalo más tarde.', 429);
    }
    $this->flood->register('urbanstyle.chat.client', 600, (string) $customer);

    $messageKey = mb_strtolower($message);
    $normalized = strtr($messageKey, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    $hasOrderWord = preg_match('/\b(?:pedidos?|orden(?:es)?|compras?|envios?|paquetes?)\b/u', $normalized);
    $personalOrder = preg_match('/\bmis?\s+(?:(?:ultimo|ultima)\s+)?(?:pedidos?|orden(?:es)?|compras?|envios?|paquetes?)\b/u', $normalized);
    $hasTrackingWord = preg_match('/\b(?:estado|seguimiento|rastre\w*|donde esta|cuando llega|ya (?:enviaron|salio|llego))\b/u', $normalized);
    $hasOrderNumber = preg_match('/(?:#\s*|\b(?:pedido|orden)\s+(?:n(?:[.º°]|[uú]mero)?\s*)?)([\p{L}-]*\d[\p{L}\d-]{0,63})(?![\p{L}\d-])/iu', $message, $number);
    if (($hasOrderNumber && ($hasOrderWord || $hasTrackingWord || str_starts_with($message, '#'))) || ($hasOrderWord && ($personalOrder || $hasTrackingWord))) {
      return $this->orderReply($customer, $number[1] ?? NULL);
    }

    if (!$this->flood->isAllowed('urbanstyle.chat.store', 150, 3600, 'urbanstyle')) {
      return $this->error('El chat recibió muchas consultas. Inténtalo más tarde.', 429);
    }

    $config = json_decode((string) @file_get_contents('/etc/urbanstyle/chat.json'), TRUE);
    if (!is_string($config['endpoint'] ?? NULL) || !is_string($config['token'] ?? NULL)) {
      return $this->error('El chat no está disponible en este momento.', 503);
    }

    $this->flood->register('urbanstyle.chat.store', 3600, 'urbanstyle');
    $session = $request->getSession();
    $sessionKey = 'urbanstyle_chat_session.' . $customer;
    if (!$session->has($sessionKey)) {
      $session->set($sessionKey, bin2hex(random_bytes(24)));
    }

    $helpLinks = [];
    $context = $this->storeContext($helpLinks);
    $asksOffer = preg_match('/\b(descuentos?|ofertas?|promos?|promocion(?:es)?|rebajas?|ahorr\w*|cupon(?:es)?|precio de lista)\b/u', $normalized);
    if (!$asksOffer && preg_match('/\b(stock|unidades|quedan?|disponibilidad|disponibles?|hay|existencias)\b/u', $normalized)) {
      $inventory = $this->inventoryReply($normalized, $context['catálogo']);
      if ($inventory !== NULL) {
        return $inventory;
      }
    }
    try {
      $response = $this->httpClient->post($config['endpoint'], [
        'allow_redirects' => FALSE,
        'connect_timeout' => 3,
        'timeout' => 45,
        'http_errors' => FALSE,
        'headers' => [
          'Accept' => 'application/json',
          'X-UrbanStyle-Bridge' => $config['token'],
        ],
        'json' => [
          'message' => $message,
          'sessionId' => $session->get($sessionKey),
          'storeContext' => $context,
        ],
      ]);
    }
    catch (GuzzleException) {
      $this->getLogger('urbanstyle')->warning('No se pudo contactar al flujo de chat de n8n.');
      return $this->error('El chat no respondió. Puedes intentar de nuevo.', 503);
    }

    $payload = json_decode((string) $response->getBody(), TRUE, 12);
    $reply = is_string($payload['reply'] ?? NULL) ? trim($payload['reply']) : '';
    if ($response->getStatusCode() !== 200 || $reply === '') {
      $this->getLogger('urbanstyle')->warning('El flujo de chat no devolvió una respuesta utilizable. Código HTTP: @code.', ['@code' => $response->getStatusCode()]);
      return $this->error('El chat no respondió. Puedes intentar de nuevo.', 502);
    }
    $links = [];
    foreach (array_slice((array) ($payload['sources'] ?? []), 0, 3) as $source) {
      $key = is_string($source) ? $source : '';
      if (isset(self::KNOWLEDGE_LINKS[$key])) {
        [$label, $route, $parameters, $options] = self::KNOWLEDGE_LINKS[$key];
        $links[] = ['label' => $label, 'url' => Url::fromRoute($route, $parameters, $options)->toString()];
      }
      elseif (isset($helpLinks[$key])) {
        $links[] = $helpLinks[$key];
      }
    }
    return $this->reply(mb_substr($reply, 0, 4500), $links);
  }

  /**
   * Reads placed orders that belong to the current authenticated customer.
   */
  private function orderReply(int $customer, ?string $number): JsonResponse {
    $storage = $this->entityTypeManager()->getStorage('commerce_order');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('uid', $customer)
      ->exists('placed')
      ->condition('state', 'draft', '<>')
      ->sort('placed', 'DESC')
      ->range(0, 1);
    if ($number !== NULL) {
      $query->condition('order_number', $number);
    }
    $ids = $query->execute();
    $order = $ids ? $storage->load(reset($ids)) : NULL;
    $account = $this->currentUser();
    $links = [[
      'label' => 'Ver mis pedidos',
      'url' => Url::fromRoute('view.commerce_user_orders.order_page', ['user' => $customer])->toString(),
    ]];
    if (!$order || (int) $order->getCustomerId() !== $customer || !$order->access('view', $account)) {
      return $this->reply(
        $number !== NULL ? 'No encontré ese número entre tus pedidos.' : 'Todavía no tienes pedidos confirmados en esta cuenta.',
        $links,
      );
    }

    $orderState = $order->getState();
    $state = match ($orderState->getId()) {
      'completed' => 'Completado',
      'fulfillment' => 'En preparación',
      'validation' => 'En revisión',
      'canceled' => 'Cancelado',
      default => (string) $orderState->getLabel(),
    };
    $reply = sprintf('Pedido %s · Estado: %s.', $order->getOrderNumber(), $state);
    if ($order->hasField('payment_gateway') && $order->get('payment_gateway')->entity?->getPluginId() === 'urbanstyle_demo') {
      array_unshift($links, [
        'label' => 'Ver detalle del pedido',
        'url' => Url::fromRoute('entity.commerce_order.user_view', ['user' => $customer, 'commerce_order' => $order->id()])->toString(),
      ]);
      $reply .= $order->isPaid() ? ' Pago confirmado.' : ' Pago pendiente de confirmación.';
      return $this->reply($reply, $links);
    }
    if ($orderState->getId() !== 'canceled') {
      $reply .= $order->isPaid() ? ' Pago confirmado.' : ' Pago pendiente de confirmación.';
    }
    if ($order->hasField('shipments')) {
      foreach ($order->get('shipments')->referencedEntities() as $shipment) {
        $shippingState = $shipment->getState();
        $label = match ($shippingState->getId()) {
          'draft' => 'En preparación',
          'ready' => 'Listo',
          'shipped' => 'Enviado',
          'canceled' => 'Cancelado',
          default => (string) $shippingState->getLabel(),
        };
        $reply .= ' Envío: ' . $label . '.';
      }
    }
    array_unshift($links, [
      'label' => 'Ver detalle del pedido',
      'url' => Url::fromRoute('entity.commerce_order.user_view', [
        'user' => $customer,
        'commerce_order' => $order->id(),
      ])->toString(),
    ]);
    return $this->reply($reply, $links);
  }

  /**
   * Use the live quantities when a question identifies one published model.
   */
  private function inventoryReply(string $question, array $catalog): ?JsonResponse {
    $plain = static fn (string $value) => strtr(mb_strtolower($value), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    $tokens = preg_split('/[^\p{L}\d]+/u', $question, -1, PREG_SPLIT_NO_EMPTY);
    $matches = [];
    foreach ($catalog as $item) {
      $name = $plain($item['producto']);
      $words = array_filter(explode(' ', $name), static fn ($word) => mb_strlen($word) > 2);
      if (!empty($item['unidades_por_talla']) && (str_contains($question, $name) || count(array_intersect($words, $tokens)) >= 2)) {
        $matches[] = $item;
      }
    }
    if (count($matches) !== 1) {
      return NULL;
    }
    $item = reset($matches);
    $lines = [];
    foreach ($item['descuentos'] as $offer) {
      $lines[] = $offer['porcentaje'] . '% de descuento · Lista ' . $offer['precio_lista'] . ' · Final ' . $offer['precio_final'];
    }
    foreach ($item['precios_y_tallas'] as $amount => $sizes) {
      $available = [];
      foreach ($sizes as $size) {
        $n = $item['unidades_por_talla'][$size];
        $available[] = $size . ' (' . ($n === 0 ? 'agotada' : $n . ($n === 1 ? ' unidad' : ' unidades')) . ')';
      }
      $lines[] = $amount . ' · ' . implode(', ', $available);
    }
    return $this->reply($item['producto'] . ' · Disponibilidad por talla' . "\n" . implode("\n", $lines), [
      ['label' => 'Ver catálogo', 'url' => Url::fromRoute('urbanstyle.catalog', [], ['fragment' => 'catalogo'])->toString()],
    ]);
  }

  private const KNOWLEDGE_LINKS = [
    'descuentos' => ['Ver descuentos', 'urbanstyle.catalog', [], ['query' => ['categoria' => 'descuentos'], 'fragment' => 'catalogo']],
    'catalogo' => ['Ver catálogo', 'urbanstyle.catalog', [], ['fragment' => 'catalogo']],
    'compra' => ['Cómo comprar', 'urbanstyle.catalog', [], ['fragment' => 'como-comprar']],
    'carrito' => ['Abrir carrito', 'commerce_cart.page', [], []],
  ];

  /**
   * Returns only information already available to a storefront visitor.
   */
  private function storeContext(array &$helpLinks): array {
    $storage = $this->entityTypeManager()->getStorage('commerce_product');
    $visitor = new AnonymousUserSession();
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'default')
      ->condition('status', 1)
      ->exists('field_us_category')
      ->sort('product_id')
      ->execute();
    $catalog = [];
    $inventory = \Drupal::moduleHandler()->moduleExists('urbanstyle_stock')
      ? \Drupal::database()->select('us_stock', 's')->fields('s', ['variation_id', 'units'])->execute()->fetchAllKeyed()
      : NULL;
    $formatter = \Drupal::service('commerce_price.currency_formatter');
    foreach ($storage->loadMultiple($ids) as $product) {
      if (!$product->access('view', $visitor)) {
        continue;
      }

      $prices = [];
      $units = [];
      $offers = [];
      foreach ($product->getVariations() as $variation) {
        $price = $variation->getPrice();
        if (!$variation->isPublished() || !$price || !$variation->access('view', $visitor)) {
          continue;
        }
        $amount = $formatter->format($price->getNumber(), $price->getCurrencyCode());
        $prices[$amount] ??= [];
        $size = $variation->hasField('attribute_talla') ? $variation->get('attribute_talla')->entity : NULL;
        if ($offer = \Drupal\urbanstyle\Offer::details($variation)) {
          $key = $amount . '/' . $offer['precio_lista'];
          $offers[$key] ??= $offer + ['precio_final' => $amount, 'tallas' => []];
          if ($size) {
            $offers[$key]['tallas'][] = $size->label();
          }
        }
        if ($size) {
          $prices[$amount][] = $size->label();
          if ($inventory !== NULL) {
            $units[$size->label()] = (int) ($inventory[$variation->id()] ?? 0);
          }
        }
      }
      if ($prices) {
        $catalog[] = ['producto' => $product->label(), 'categoría' => $product->get('field_us_category')->value, 'precios_y_tallas' => $prices, 'unidades_por_talla' => $units, 'descuentos' => array_values($offers)];
      }
    }

    $shippingMethods = [];
    foreach ($this->entityTypeManager()->getStorage('commerce_shipping_method')->loadMultiple() as $method) {
      $configuration = $method->getPlugin()->getConfiguration();
      if ($method->isEnabled() && isset($configuration['rate_amount']['number'], $configuration['rate_amount']['currency_code'])) {
        $price = $configuration['rate_amount'];
        $shippingMethods[] = $method->label() . ': ' . $formatter->format($price['number'], $price['currency_code']);
      }
    }

    $paymentMethods = [];
    foreach ($this->entityTypeManager()->getStorage('commerce_payment_gateway')->loadMultiple() as $gateway) {
      if ($gateway->status() && (in_array($gateway->getPluginId(), ['manual', 'urbanstyle_demo'], TRUE) || $gateway->getPlugin()->getMode() === 'live')) {
        $paymentMethods[] = (string) $gateway->label();
      }
    }

    $promotions = [];
    $discountedCount = 0;
    foreach ($catalog as $item) {
      if ($item['descuentos']) {
        $discountedCount++;
      }
      foreach ($item['descuentos'] as $offer) {
        $promotions[] = sprintf('%s (%s) · lista %s · %s%% · final %s · ahorro %s',
          $item['producto'], implode(', ', $offer['tallas']), $offer['precio_lista'],
          $offer['porcentaje'], $offer['precio_final'], $offer['ahorro']);
      }
    }
    $rules = 'Los precios por talla ya incluyen la rebaja automática sin cupón. Usa solo los descuentos del catálogo actual, incluso si la conversación menciona otros. No vuelvas a descontar el porcentaje. Una lista de descuentos vacía indica precio regular.';
    $sources = [
      ['id' => 'descuentos', 'title' => 'Descuentos y ofertas', 'terms' => 'descuento descuentos oferta ofertas promociones rebajas ahorro cupón precio de lista precio final', 'text' => $rules . "\n" . ($promotions ? implode("\n", $promotions) : 'No hay descuentos vigentes.')],
      ['id' => 'catalogo', 'title' => 'Catálogo y tallas', 'terms' => 'ropa zapatos zapatillas casaca talla tallas color colores productos precio precios stock disponibilidad', 'text' => 'Solo vendemos ropa y calzado para hombre. No ofrecemos productos de mujer, infantiles ni unisex. Consulta las tallas y precios del catálogo actual. Consulta las unidades por talla en cada ficha.'],
      ['id' => 'compra', 'title' => 'Compra y medios de pago', 'terms' => 'comprar compra pagar pago yape plin transferencia tarjeta cobro', 'text' => 'Elige tu talla, añade el producto al carrito, indica cómo deseas recibirlo y selecciona un medio de pago habilitado en el proceso de compra.'],
      ['id' => 'carrito', 'title' => 'Tarifas de entrega y recojo', 'terms' => 'envio entrega domicilio despacho recojo recoger retiro retirar tarifa tarifas cuesta costo delivery', 'text' => 'Tarifas base configuradas: ' . implode(', ', $shippingMethods) . '. El importe aplicable al pedido se confirma al comprar.'],
    ];
    $help = $this->entityTypeManager()->getStorage('node');
    $helpIds = $help->getQuery()->accessCheck(TRUE)
      ->condition('type', 'urbanstyle_ayuda')
      ->condition('status', 1)
      ->sort('changed', 'DESC')
      ->sort('nid', 'ASC')
      ->range(0, 12)
      ->execute();
    foreach ($help->loadMultiple($helpIds) as $article) {
      if (!$article->access('view', $visitor) || $article->get('body')->isEmpty()) {
        continue;
      }
      $description = trim(PlainTextOutput::renderFromHtml((string) $article->get('body')->processed));
      if ($description === '') {
        continue;
      }
      $key = 'ayuda-' . $article->id();
      $title = mb_substr($article->label(), 0, 150);
      $sources[] = ['id' => $key, 'title' => $title, 'terms' => '', 'text' => mb_substr($description, 0, 1800)];
      $helpLinks[$key] = ['label' => $title, 'url' => $article->toUrl()->toString()];
    }

    return [
      'tienda' => 'UrbanStyle',
      'estado' => 'Tienda de ropa y calzado para hombre. Consulta el inventario por talla. Los métodos manuales requieren confirmación. No solicites datos bancarios ni códigos de pago.',
      'opciones_de_pago' => $paymentMethods,
      'fuentes' => $sources,
      'total_productos' => count($catalog),
      'productos_con_descuento' => $discountedCount,
      'reglas_de_descuento' => $rules,
      'catálogo' => $catalog,
    ];
  }

  private function reply(string $text, array $links = []): JsonResponse {
    return new JsonResponse(['reply' => $text, 'links' => $links], 200, ['Cache-Control' => 'private, no-store']);
  }

  private function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => $message], $status, ['Cache-Control' => 'no-store']);
  }

}


