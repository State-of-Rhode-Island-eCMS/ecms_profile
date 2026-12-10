<?php

declare(strict_types=1);

namespace Drupal\ecms_search_settings_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for the ecms_search_settings_test module.
 */
class EcmsSearchSettingsTestHooks {

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Implements hook_page_top().
   *
   * With ?uncacheable=1, adds content that must never be cached. Also shows
   * who is logged in.
   */
  #[Hook('page_top')]
  public function pageTop(array &$page_top): void {
    if ($this->requestStack->getCurrentRequest()?->query->get('uncacheable')) {
      $page_top['ecms_search_settings_test_uncacheable'] = [
        '#markup' => 'Uncacheable content',
        '#cache' => ['max-age' => 0],
      ];
    }
    if ($this->currentUser->isAuthenticated()) {
      $page_top['ecms_search_settings_test_user'] = [
        '#markup' => 'Logged in as ' . $this->currentUser->getAccountName(),
        '#cache' => ['contexts' => ['user']],
      ];
    }
  }

}
