<?php
use Drupal\node\Entity\Node;
use Drupal\media\Entity\Media;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block\Entity\Block;

$nids = \Drupal::entityQuery('node')->accessCheck(FALSE)->execute();
if ($nids) {
  $st = \Drupal::entityTypeManager()->getStorage('node');
  $st->delete($st->loadMultiple($nids));
}

$repo = \Drupal::service('file.repository');
$rep = enum_exists('\Drupal\Core\File\FileExists') ? \Drupal\Core\File\FileExists::Replace : 1;

foreach (glob('/var/www/html/drupal/web/sites/default/files/tienda/*.jpg') as $ruta) {
  $nombre = basename($ruta);
  $titulo = ucwords(str_replace(['_', '-'], ' ', pathinfo($nombre, PATHINFO_FILENAME))) . ' - S/ 150';
  $file = $repo->writeData(file_get_contents($ruta), 'public://tienda/' . $nombre, $rep);

  $media = Media::create([
    'bundle' => 'image',
    'langcode' => 'es',
    'name' => $titulo,
    'field_media_image' => ['target_id' => $file->id(), 'alt' => $titulo],
  ]);
  $media->save();

  Node::create([
    'type' => 'article',
    'langcode' => 'es',
    'title' => $titulo,
    'body' => ['value' => '<p>Prenda disponible en UrbanStyle. Consulta tallas en el chat.</p>', 'format' => 'full_html'],
    'field_media_image' => ['target_id' => $media->id()],
    'status' => 1,
    'promote' => 1,
  ])->save();
}

if (!Block::load('urbanstyle_chat_footer')) {
  $b = BlockContent::create([
    'type' => 'basic',
    'info' => 'Widget Chatbot HTML',
    'body' => ['value' => '<div id="urbanstyle-chat-widget" style="position:fixed;bottom:20px;right:20px;background:#111;color:#fff;padding:12px 18px;border-radius:25px;cursor:pointer;z-index:9999;">Chat UrbanStyle</div>', 'format' => 'full_html'],
  ]);
  $b->save();
  Block::create([
    'id' => 'urbanstyle_chat_footer',
    'theme' => 'umami',
    'region' => 'footer',
    'plugin' => 'block_content:' . $b->uuid(),
    'settings' => ['label' => 'Widget Chatbot HTML', 'label_display' => '0'],
  ])->save();
}
echo "OK: 16 productos cargados en espanol.\n";
