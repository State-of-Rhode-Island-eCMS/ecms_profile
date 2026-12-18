<?php

declare(strict_types=1);

namespace Drupal\Tests\ecms_search_settings\Unit\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Site\Settings;
use Drupal\ecms_search_settings\EventSubscriber\SearchFailureCacheSubscriber;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\Query;
use Drupal\search_api\Query\QueryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Unit tests for SearchFailureCacheSubscriber.
 *
 * @package Drupal\Tests\ecms_search_settings\Unit\EventSubscriber
 */
#[Group('ecms_search_settings')]
#[Group('ecms')]
#[CoversClass(SearchFailureCacheSubscriber::class)]
class SearchFailureCacheSubscriberTest extends UnitTestCase {

  /**
   * The fixed request time used in tests.
   */
  const REQUEST_TIME = 1794268800;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * The page cache policy result for the current request.
   *
   * @var string|null
   */
  protected ?string $policyResult = RequestPolicyInterface::ALLOW;

  /**
   * The subscriber under test.
   *
   * @var \Drupal\ecms_search_settings\EventSubscriber\SearchFailureCacheSubscriber
   */
  protected SearchFailureCacheSubscriber $subscriber;

  /**
   * The page cache kill switch.
   *
   * @var \Drupal\Core\PageCache\ResponsePolicy\KillSwitch
   */
  protected KillSwitch $killSwitch;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::REQUEST_TIME);

    $policy = $this->createMock(RequestPolicyInterface::class);
    $policy->method('check')->willReturnCallback(fn () => $this->policyResult);

    $this->requestStack = new RequestStack();
    $this->pushRequest();

    $this->killSwitch = new KillSwitch();
    $this->subscriber = new SearchFailureCacheSubscriber($time, $this->requestStack, $policy, $this->killSwitch);
    $this->setSettings([]);
  }

  /**
   * Replace the site settings for a test.
   *
   * @param array $settings
   *   The settings to use.
   */
  private function setSettings(array $settings): void {
    new Settings($settings);
  }

  /**
   * Replace the main request.
   *
   * @param string $method
   *   The request method.
   */
  private function pushRequest(string $method = 'GET'): void {
    while ($this->requestStack->pop()) {
      // Empty the stack.
    }
    $this->requestStack->push(Request::create('/search?keys=test', $method));
  }

  /**
   * Notify the subscriber that a Search API query is about to run.
   *
   * @param bool $aborted
   *   Whether the query reports that it was aborted.
   * @param int $maxAge
   *   The query's max-age after it ran.
   *
   * @return \Drupal\search_api\Query\Query
   *   The query.
   */
  private function addQuery(bool $aborted, int $maxAge = 0): Query {
    $query = $this->getMockBuilder(Query::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['wasAborted', 'getIndex'])
      ->getMock();
    $query->method('wasAborted')->willReturn($aborted);
    $index = $this->createMock(IndexInterface::class);
    $index->method('getCacheTagsToInvalidate')->willReturn([]);
    $query->method('getIndex')->willReturn($index);
    $query->mergeCacheMaxAge($maxAge);
    $this->subscriber->onQueryPreExecute(new QueryPreExecuteEvent($query));
    return $query;
  }

  /**
   * Build a ResponseEvent.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   * @param bool $mainRequest
   *   Whether to simulate a main request (TRUE) or sub-request (FALSE).
   *
   * @return \Symfony\Component\HttpKernel\Event\ResponseEvent
   *   The configured event.
   */
  private function buildEvent(Response $response, bool $mainRequest = TRUE): ResponseEvent {
    $kernel = $this->createMock(HttpKernelInterface::class);
    $requestType = $mainRequest ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST;

    return new ResponseEvent($kernel, $this->requestStack->getMainRequest(), $requestType, $response);
  }

  /**
   * Build a public response as FinishResponseSubscriber leaves it.
   *
   * @param int $status
   *   The HTTP status code.
   * @param int $maxAge
   *   The max-age of the response's cacheability metadata.
   * @param bool $failed
   *   Whether the response was built from a failed search.
   * @param bool $public
   *   Whether Cache-Control is public.
   *
   * @return \Drupal\Core\Cache\CacheableResponse
   *   The response.
   */
  private function buildResponse(int $status = 200, int $maxAge = 60, bool $failed = TRUE, bool $public = TRUE): CacheableResponse {
    $response = new CacheableResponse('', $status);
    $response->getCacheableMetadata()->setCacheMaxAge($maxAge);
    if ($failed) {
      $response->addCacheableDependency((new CacheableMetadata())
        ->setCacheTags([SearchFailureCacheSubscriber::FAILURE_TAG])
        ->setCacheMaxAge($maxAge));
    }
    $response->headers->set('Cache-Control', $public ? "max-age=$maxAge, public" : 'no-cache, private');
    return $response;
  }

  /**
   * Assert that the response headers were left as they were.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   */
  private function assertHeadersUnchanged(Response $response): void {
    $this->assertFalse($response->headers->has('Expires'));
    $this->assertFalse($response->headers->has('X-Ecms-Search-Failed'));
  }

  /**
   * Test that getSubscribedEvents returns the expected event mapping.
   */
  public function testGetSubscribedEvents(): void {
    $events = SearchFailureCacheSubscriber::getSubscribedEvents();
    $this->assertEquals('onQueryPreExecute', $events[SearchApiEvents::QUERY_PRE_EXECUTE]);
    $this->assertEquals(['onRequest', 1000], $events[KernelEvents::REQUEST]);
    // Before Dynamic Page Cache (7), and after placeholder rendering and
    // FinishResponseSubscriber (0).
    $this->assertEquals([['onResponseBeforeCache', 8], ['onResponse', -10]], $events[KernelEvents::RESPONSE]);
  }

  /**
   * Test that only the failed query gets the failure TTL.
   *
   * @param array $settings
   *   The site settings.
   * @param int $expectedMaxAge
   *   The expected max-age.
   */
  #[DataProvider('dataProviderForFailedSearch')]
  public function testFailedQueryGetsTtl(array $settings, int $expectedMaxAge): void {
    $this->setSettings($settings);
    $succeeded = $this->addQuery(FALSE, 0);
    $failed = $this->addQuery(TRUE);

    $this->subscriber->applyFailureMaxAge();

    $this->assertSame($expectedMaxAge, $failed->getCacheMaxAge());
    $this->assertSame([
      SearchFailureCacheSubscriber::FAILURE_TAG,
      SearchFailureCacheSubscriber::DEADLINE_TAG_PREFIX . (self::REQUEST_TIME + $expectedMaxAge),
    ], $failed->getCacheTags());
    // A query that did not fail is left alone.
    $this->assertSame(0, $succeeded->getCacheMaxAge());
    $this->assertSame([], $succeeded->getCacheTags());
  }

  /**
   * Data provider for testFailedQueryGetsTtl().
   *
   * @return array[]
   *   Keyed test cases.
   */
  public static function dataProviderForFailedSearch(): array {
    return [
      'default lifetime' => [
        [], SearchFailureCacheSubscriber::DEFAULT_MAX_AGE,
      ],
      'lifetime from settings' => [
        ['ecms_search_failure_max_age' => 300], 300,
      ],
    ];
  }

  /**
   * Test that a failed query keeps a lower non-zero max-age of its own.
   */
  public function testFailedQueryWithMaxAgeIsUnchanged(): void {
    $query = $this->addQuery(TRUE, 30);
    $this->subscriber->applyFailureMaxAge();
    $this->assertSame(30, $query->getCacheMaxAge());
  }

  /**
   * Test that other QueryInterface implementations are left alone.
   */
  public function testOtherQueryImplementationIsIgnored(): void {
    $query = $this->createMock(QueryInterface::class);
    $query->expects($this->never())->method('wasAborted');
    $this->subscriber->onQueryPreExecute(new QueryPreExecuteEvent($query));
    $this->subscriber->applyFailureMaxAge();
  }

  /**
   * Test the cases where the failed query must not be changed.
   *
   * @param array $settings
   *   The site settings.
   * @param string $method
   *   The request method.
   * @param string|null $policyResult
   *   The page cache request policy result.
   */
  #[DataProvider('dataProviderForQueryUnchanged')]
  public function testQueryUnchanged(array $settings, string $method, ?string $policyResult): void {
    $this->setSettings($settings);
    $this->pushRequest($method);
    $this->policyResult = $policyResult;
    $query = $this->addQuery(TRUE);

    $this->subscriber->applyFailureMaxAge();
    $this->assertSame(0, $query->getCacheMaxAge());
    $this->assertSame([], $query->getCacheTags());
  }

  /**
   * Data provider for testQueryUnchanged().
   *
   * @return array[]
   *   Keyed test cases.
   */
  public static function dataProviderForQueryUnchanged(): array {
    return [
      'logged-in or session request' => [
        [], 'GET', NULL,
      ],
      'page cache denied' => [
        [], 'GET', RequestPolicyInterface::DENY,
      ],
      'POST is not cacheable' => [
        [], 'POST', RequestPolicyInterface::ALLOW,
      ],
      'turned off in settings' => [
        ['ecms_search_failure_max_age' => 0], 'GET', RequestPolicyInterface::ALLOW,
      ],
    ];
  }

  /**
   * Test that a page whose search failed gets a matching Expires header.
   */
  public function testFailedSearchResponseGetsExpires(): void {
    // Something else on the page lowered the max-age below the TTL.
    $response = $this->buildResponse(200, 45);
    // FinishResponseSubscriber's "already expired" date must be replaced.
    $response->setExpires(new \DateTime('1978-11-19 05:00:00 UTC'));
    $this->subscriber->onResponse($this->buildEvent($response));

    $this->assertSame(45, $response->getCacheableMetadata()->getCacheMaxAge());
    $this->assertSame(self::REQUEST_TIME + 45, $response->getExpires()->getTimestamp());
    $this->assertSame('1', $response->headers->get('X-Ecms-Search-Failed'));
  }

  /**
   * Test that a failure reused from a cache keeps its original deadline.
   */
  public function testReusedFailureKeepsDeadline(): void {
    // Built 59 seconds ago, so 1 second is left.
    $response = $this->buildResponse();
    $response->getCacheableMetadata()->addCacheTags([SearchFailureCacheSubscriber::DEADLINE_TAG_PREFIX . (self::REQUEST_TIME + 1)]);

    $this->subscriber->onResponseBeforeCache($this->buildEvent($response));
    $this->assertSame(1, $response->getCacheableMetadata()->getCacheMaxAge());

    $this->subscriber->onResponse($this->buildEvent($response));
    $this->assertSame(1, $response->getMaxAge());
    $this->assertSame(self::REQUEST_TIME + 1, $response->getExpires()->getTimestamp());
    $this->assertNull($this->killSwitch->check($response, new Request()));

    // At the deadline, the page must not be cached at all.
    $response = $this->buildResponse();
    $response->getCacheableMetadata()->addCacheTags([SearchFailureCacheSubscriber::DEADLINE_TAG_PREFIX . self::REQUEST_TIME]);
    $this->subscriber->onResponse($this->buildEvent($response));
    $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
    $this->assertSame('must-revalidate, no-cache, private', $response->headers->get('Cache-Control'));
    $this->assertSame(ResponsePolicyInterface::DENY, $this->killSwitch->check($response, new Request()));
  }

  /**
   * Test that a HEAD request is treated like GET.
   */
  public function testHeadRequest(): void {
    $this->pushRequest('HEAD');
    $query = $this->addQuery(TRUE);
    $this->subscriber->applyFailureMaxAge();

    $this->assertSame(SearchFailureCacheSubscriber::DEFAULT_MAX_AGE, $query->getCacheMaxAge());
  }

  /**
   * Test the cases where the response must not be changed.
   *
   * @param bool $failed
   *   Whether the response was built from a failed search.
   * @param bool $mainRequest
   *   Whether this is a main request.
   * @param int $status
   *   The response status code.
   * @param int $maxAge
   *   The page max-age.
   * @param bool $public
   *   Whether Cache-Control is public.
   */
  #[DataProvider('dataProviderForResponseUnchanged')]
  public function testResponseUnchanged(bool $failed, bool $mainRequest, int $status, int $maxAge, bool $public): void {
    $response = $this->buildResponse($status, $maxAge, $failed, $public);
    $this->subscriber->onResponse($this->buildEvent($response, $mainRequest));
    $this->assertHeadersUnchanged($response);
  }

  /**
   * Data provider for testResponseUnchanged().
   *
   * @return array[]
   *   Keyed test cases.
   */
  public static function dataProviderForResponseUnchanged(): array {
    return [
      'search did not fail' => [FALSE, TRUE, 200, 60, TRUE],
      'sub-request is ignored' => [TRUE, FALSE, 200, 60, TRUE],
      'server error' => [TRUE, TRUE, 500, 60, TRUE],
      'redirect' => [TRUE, TRUE, 302, 60, TRUE],
      'private response' => [TRUE, TRUE, 200, 60, FALSE],
      'other content keeps the page uncacheable' => [TRUE, TRUE, 200, 0, TRUE],
    ];
  }

  /**
   * Test that a new main request forgets the queries of the previous one.
   */
  public function testStateIsResetPerRequest(): void {
    $kernel = $this->createMock(HttpKernelInterface::class);
    $request = $this->requestStack->getMainRequest();

    // A sub-request keeps the queries of its main request.
    $query = $this->addQuery(TRUE);
    $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
    $this->subscriber->applyFailureMaxAge();
    $this->assertSame(SearchFailureCacheSubscriber::DEFAULT_MAX_AGE, $query->getCacheMaxAge());

    $query = $this->addQuery(TRUE);
    $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $this->subscriber->applyFailureMaxAge();
    $this->assertSame(0, $query->getCacheMaxAge());
  }

  /**
   * Test that the request being handled is checked, not the stack's first.
   *
   * When a container handles several requests (e.g. kernel tests), the
   * request stack's main request can be an earlier, cacheable request.
   */
  public function testHandledRequestIsChecked(): void {
    // The stack's main request is a cacheable GET; the handled one is a POST.
    $kernel = $this->createMock(HttpKernelInterface::class);
    $handled = Request::create('/search?keys=test', 'POST');
    $this->subscriber->onRequest(new RequestEvent($kernel, $handled, HttpKernelInterface::MAIN_REQUEST));

    $query = $this->addQuery(TRUE);
    $this->subscriber->applyFailureMaxAge();
    $this->assertSame(0, $query->getCacheMaxAge());
  }

  /**
   * Test that a response without cacheability metadata is ignored.
   */
  public function testNonCacheableResponse(): void {
    $response = new Response();
    $response->headers->set('Cache-Control', 'max-age=60, public');
    $this->subscriber->onResponse($this->buildEvent($response));

    $this->assertHeadersUnchanged($response);
  }

}
