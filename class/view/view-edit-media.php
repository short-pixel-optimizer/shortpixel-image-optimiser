<?php
namespace ShortPixel;
use ShortPixel\ShortPixelLogger\ShortPixelLogger as Log;

if ( ! defined( 'ABSPATH' ) ) {
 exit; // Exit if accessed directly.
}
?>
<div id='shortpixel-data-<?php echo esc_attr($view->id); ?>' class='column-wp-shortPixel view-edit-media'
  data-imagewidth="<?php echo esc_attr($view->image['width']); ?>" data-imageheight="<?php echo esc_attr($view->image['height']); ?>"
  data-extension="<?php echo esc_attr($view->image['extension']); ?>"
>
<?php // Debug Data
if (! is_null($view->debugInfo) && is_array($view->debugInfo) && count($view->debugInfo) > 0 ):  ?>
      <div class='debugInfo' id='debugInfo'>

        <a class='debugModal' data-modal="debugInfo" ><?php esc_html_e('Debug Window', 'shortpixel-image-optimiser') ?></a>
        <div class='content wrapper'>

          <?php
          // Array / object rows fold by default (<details>, no JS needed); the keys of
          // unfolded rows come from the spio_debug_open cookie, written by res/js/shortpixel-debug.js.
          $debugOpen = (property_exists($view, 'debugOpen') && is_array($view->debugOpen)) ? $view->debugOpen : [];
          foreach($view->debugInfo as $index => $item):
            $debugKey = sanitize_key($index);

            if (is_array($item[1]) || is_object($item[1])):
          ?>
          <details class="debug-<?php echo esc_attr($debugKey) ?> debug-collapsible" data-debug-key="<?php echo esc_attr($debugKey) ?>" <?php echo in_array($debugKey, $debugOpen, true) ? 'open' : ''; ?>>
            <summary>
              <span class="debug-title"><?php echo esc_html(trim($item[0])); ?></span>
              <?php if (! empty($item[2])): ?>
              <span class="debug-source"><?php echo esc_html($item[2]); ?></span>
              <?php endif; ?>
            </summary>
            <pre><?php echo esc_html(print_r($item[1], true)); ?></pre>
          </details>
          <?php else: ?>
          <ul class="debug-<?php echo esc_attr($debugKey) ?>">
            <li><strong><?php echo $item[0]; ?></strong>
              <?php echo $item[1]; ?>
            </li>
          </ul>
          <?php endif; ?>
          <?php endforeach; ?>

          <?php
          // Actions that change the image: kept apart at the bottom, with a confirm.
          // Inline onclick, because the debug modal copies this markup as HTML.
          if (property_exists($view, 'debugActions') && is_array($view->debugActions) && count($view->debugActions) > 0): ?>
          <div class="debug-actions">
            <h4><?php esc_html_e('Debug actions', 'shortpixel-image-optimiser'); ?></h4>
            <?php foreach($view->debugActions as $actionKey => $action):
              $onclick = 'if (window.confirm(' . wp_json_encode($action['confirm']) . ')) { ' . $action['onclick'] . ' } return false;';
            ?>
            <button type="button" class="button button-secondary debug-action-<?php echo esc_attr(sanitize_key($actionKey)); ?>" onclick="<?php echo esc_attr($onclick); ?>"><?php echo esc_html($action['label']); ?></button>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
          <p>&nbsp;</p>
       </div>
    </div>
  <?php endif; ?>

  <?php if (property_exists($this->view, 'text')): ?>
  <div class='sp-column-info'>
		<?php
			    // burger if needed.
			    echo '<p>' . $this->view->list_actions . '</p>'; ?>
<p><?php 
// Here no escape, this has javascript links in them via UiHelper - actions 
echo $this->view->text;

?></p></div>

<?php endif; ?>


  <div class='sp-column-stats'>
    <?php
    // single actions
    if (isset($this->view->actions)):
       $this->loadView('snippets/part-single-actions', false);

    endif;

    ?>

    <?php if (property_exists($view, 'stats') && count($view->stats) > 0): ?>
    <ul class='edit-media-stats'>
    <?php foreach($view->stats as $index => $data)
    { ?>
       <li><span><?php echo wp_kses_post($data[0]); ?></span> <span><?php echo wp_kses_post($data[1]); ?></span></li>
    <?php } ?>
    </ul>
    <?php endif; ?>
  </div>

</div>

  <div id="sp-message-<?php echo( esc_attr($this->view->id) ); ?>" class='spio-message'>
  <?php if (! is_null($view->status_message)): ?>
  <?php echo wp_kses_post($view->status_message); ?>
  <?php endif; ?>
  </div>

  <div id='shortpixel-errorbox' class="errorbox">&nbsp;</div>

<?php $this->loadView('snippets/part-comparer'); ?>
