<?php

declare(strict_types=1);

namespace Drupal\ecms_search_settings\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\Site\Settings;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Query\Query;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes a failed search cacheable for a short time on anonymous pages.
 *
 * Without this, a Solr failure makes the page uncacheable, so every request
 * waits for the Solr timeout again.
 *
 * TTL: $settings['ecms_search_failure_max_age'] (seconds, default 60, 0 = off).
 */
class SearchFailureCacheSubscriber implements EventSubscriberInterface {

  /**
   * Default lifetime of a failed-search response, in seconds.
   */
  const DEFAULT_MAX_AGE = 60;

  /**
   * Cache tag that marks content built from a failed search.
   *
   * The tag survives render caching and placeholders, so the response can be
   * recognized even when the search did not run in this request.
   */
  const FAILURE_TAG = 'ecms_search_settings:search_failed';

  /**
   * Prefix of the cache tag that holds the failure's expiry timestamp.
   *
   * Max-age is relative, so a cached failure reused later would get a new
   * full TTL. The tag keeps the original deadline.
   */
  const DEADLINE_TAG_PREFIX = self::FAILURE_TAG . ':';

  /**
   * Search API queries executed during this request.
   *
   * @var \Drupal\search_api\Query\QueryInterface[]
   */
  protected array $queries = [];

  /**
   * The main request being handled.
   *
   * With several requests per container (kernel tests), the request stack's
   * main request is the first one, not this one.
   */
  protected ?Request $request = NULL;

  public function __construct(
    protected TimeInterface $time,
    protected RequestStack $requestStack,
    protected RequestPolicyInterface $pageCacheRequestPolicy,
    protected KillSwitch $pageCacheKillSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'search_api.query_pre_execute' => 'onQueryPreExecute',
      KernelEvents::REQUEST => ['onRequest', 1000],
      KernelEvents::RESPONSE => [
        // Before Dynamic Page Cache (7) stores the response.
        ['onResponseBeforeCache', 8],
        // After placeholders are rendered and the final Cache-Control is set.
        ['onResponse', -10],
      ],
    ];
  }

  /**
   * Notes the main request and forgets the queries of a previous one.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->isMainRequest()) {
      $this->request = $event->getRequest();
      $this->queries = [];
    }
  }

  /**
   * Notes a Search API query so its outcome can be checked later.
   *
   * @param \Drupal\search_api\Event\QueryPreExecuteEvent $event
   *   The query pre-execute event.
   */
  public function onQueryPreExecute(QueryPreExecuteEvent $event): void {
    $this->queries[] = $event->getQuery();
  }

  /**
   * Gives each aborted query with max-age 0 the failure TTL instead.
   *
   * Must run before the query's cacheability is read into a render array;
   * for Views that is hook_views_post_execute().
   */
  public function applyFailureMaxAge(): void {
    $max_age = $this->getMaxAge();
    if ($max_age <= 0 || !$this->queries || !$this->isRequestCacheable()) {
      return;
    }

    $deadline = $this->time->getRequestTime() + $max_age;
    foreach ($this->queries as $query) {
      if ($query instanceof Query
        && $query->wasAborted()
        && $query->getCacheMaxAge() === 0
        && $this->setQueryMaxAge($query, $max_age)) {
        $query->addCacheTags([self::FAILURE_TAG, self::DEADLINE_TAG_PREFIX . $deadline]);
      }
    }
  }

  /**
   * Limits a failed-search page to its remaining lifetime before caching.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponseBeforeCache(ResponseEvent $event): void {
    $response = $event->getResponse();
    if ($event->isMainRequest() && $response instanceof CacheableResponseInterface) {
      $this->capMaxAge($response);
    }
  }

  /**
   * Adds an Expires header to a public page built from a failed search.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$event->isMainRequest()
      || !$response instanceof CacheableResponseInterface
      || !$response->isSuccessful()
      || !$response->headers->hasCacheControlDirective('public')) {
      return;
    }

    if (!in_array(self::FAILURE_TAG, $response->getCacheableMetadata()->getCacheTags(), TRUE)) {
      return;
    }

    // Placeholders can add a failure with an earlier deadline.
    $max_age = $this->capMaxAge($response);
    if ($max_age === 0) {
      $response->headers->set('Cache-Control', 'must-revalidate, no-cache, private');
      return;
    }
    if ($max_age < 0) {
      return;
    }

    $response->setMaxAge($max_age);
    // The internal page cache ignores max-age and reads Expires instead.
    $response->setExpires(new \DateTime('@' . ($this->time->getRequestTime() + $max_age)));
    $response->headers->set('X-Ecms-Search-Failed', '1');
  }

  /**
   * Lowers the response max-age to the earliest failure deadline.
   *
   * @param \Drupal\Core\Cache\CacheableResponseInterface $response
   *   The response.
   *
   * @return int
   *   The resulting max-age.
   */
  protected function capMaxAge(CacheableResponseInterface $response): int {
    $metadata = $response->getCacheableMetadata();
    $deadlines = [];
    foreach ($metadata->getCacheTags() as $tag) {
      if (str_starts_with($tag, self::DEADLINE_TAG_PREFIX)) {
        $deadlines[] = (int) substr($tag, strlen(self::DEADLINE_TAG_PREFIX));
      }
    }
    if (!$deadlines) {
      return $metadata->getCacheMaxAge();
    }

    $remaining = max(0, min($deadlines) - $this->time->getRequestTime());
    $metadata->setCacheMaxAge(Cache::mergeMaxAges($metadata->getCacheMaxAge(), $remaining));
    if ($remaining === 0) {
      // An Expires date in the past makes the page cache keep the page forever.
      $this->pageCacheKillSwitch->trigger();
    }
    return $metadata->getCacheMaxAge();
  }

  /**
   * Gets the configured failure TTL.
   *
   * @return int
   *   The TTL in seconds; 0 or less means turned off.
   */
  protected function getMaxAge(): int {
    return (int) Settings::get('ecms_search_failure_max_age', self::DEFAULT_MAX_AGE);
  }

  /**
   * Checks whether the current request may be served from the page cache.
   *
   * @return bool
   *   TRUE for anonymous GET/HEAD requests without a session.
   */
  protected function isRequestCacheable(): bool {
    $request = $this->request ?? $this->requestStack->getMainRequest();
    return $request
      && $request->isMethodCacheable()
      && $this->pageCacheRequestPolicy->check($request) === RequestPolicyInterface::ALLOW;
  }

  /**
   * Replaces the max-age of a Search API query.
   *
   * Query::mergeCacheMaxAge() can only lower the max-age.
   *
   * @param \Drupal\search_api\Query\Query $query
   *   The query.
   * @param int $max_age
   *   The new max-age.
   *
   * @return bool
   *   FALSE if search_api no longer has the property; the page then stays
   *   uncacheable. SearchFailureCacheSubscriberTest fails in that case.
   */
  protected function setQueryMaxAge(Query $query, int $max_age): bool {
    try {
      (new \ReflectionProperty(Query::class, 'cacheMaxAge'))->setValue($query, $max_age);
    }
    catch (\ReflectionException) {
      return FALSE;
    }
    return $query->getCacheMaxAge() === $max_age;
  }

}
