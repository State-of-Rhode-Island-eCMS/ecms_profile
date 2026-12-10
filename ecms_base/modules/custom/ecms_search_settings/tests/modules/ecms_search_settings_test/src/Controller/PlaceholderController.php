<?php

declare(strict_types=1);

namespace Drupal\ecms_search_settings_test\Controller;

use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Renders the test search view in a placeholder.
 */
class PlaceholderController implements TrustedCallbackInterface {

  /**
   * Returns a page whose only content is the placeholdered search view.
   */
  public function page(): array {
    return [
      '#lazy_builder' => [static::class . '::search', []],
      '#create_placeholder' => TRUE,
    ];
  }

  /**
   * Lazy builder: renders the test search view.
   */
  public static function search(): array {
    return [
      '#type' => 'view',
      '#name' => 'ecms_search_settings_test',
      '#display_id' => 'page_1',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['search'];
  }

}
