<?php

declare(strict_types=1);

namespace Drupal\ecms_search_settings\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\ecms_search_settings\EventSubscriber\SearchFailureCacheSubscriber;
use Drupal\views\ViewExecutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for the ecms_search_settings module.
 */
class EcmsSearchSettingsHooks {

  public function __construct(
    #[Autowire(service: 'ecms_search_settings.search_failure_cache_subscriber')]
    private readonly SearchFailureCacheSubscriber $searchFailureCache,
  ) {}

  /**
   * Implements hook_views_post_execute().
   */
  #[Hook('views_post_execute')]
  public function viewsPostExecute(ViewExecutable $view): void {
    // Before the view's cacheability is added to its render array.
    $this->searchFailureCache->applyFailureMaxAge();

    // Views takes cache contexts from the display config only. Keep logged-in
    // users off the anonymous failure in the render cache.
    if (in_array(SearchFailureCacheSubscriber::FAILURE_TAG, $view->getQuery()->getCacheTags(), TRUE)) {
      $view->element['#cache']['contexts'][] = 'user.roles:anonymous';
    }
  }

}
