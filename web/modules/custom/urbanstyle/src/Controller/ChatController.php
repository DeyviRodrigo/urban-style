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
      return $this->error('El formato del mensaje debe ser JSON.', 415);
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

  private const KNOWLEDGE_LINKS = [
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
    $formatter = \Drupal::service('commerce_price.currency_formatter');
    foreach ($storage->loadMultiple($ids) as $product) {
      if (!$product->access('view', $visitor)) {
        continue;
      }

      $prices = [];
      foreach ($product->getVariations() as $variation) {
        $price = $variation->getPrice();
        if (!$variation->isPublished() || !$price || !$variation->access('view', $visitor)) {
          continue;
        }
        $amount = $formatter->format($price->getNumber(), $price->getCurrencyCode());
        $prices[$amount] ??= [];
        $size = $variation->hasField('attribute_talla') ? $variation->get('attribute_talla')->entity : NULL;
        if ($size) {
          $prices[$amount][] = $size->label();
        }
      }
      if ($prices) {
        $catalog[] = ['producto' => $product->label(), 'categoría' => $product->get('field_us_category')->value, 'precios_y_tallas' => $prices];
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
      if ($gateway->status() && ($gateway->getPluginId() === 'manual' || $gateway->getPlugin()->getMode() === 'live')) {
        $paymentMethods[] = (string) $gateway->label();
      }
    }

    $sources = [
      ['id' => 'catalogo', 'title' => 'Catálogo y tallas', 'terms' => 'ropa zapatos zapatillas casaca talla tallas color colores productos precio precios stock disponibilidad', 'text' => 'Las tallas y precios visibles se consultan en el catálogo. La disponibilidad de stock se confirma por separado.'],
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
      'estado' => 'Los precios y tallas que figuran en el catálogo son referenciales. El stock, los pagos y las entregas se confirman por separado.',
      'opciones_de_pago' => $paymentMethods,
      'fuentes' => $sources,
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


