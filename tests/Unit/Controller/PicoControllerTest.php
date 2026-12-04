<?php
/**
 * CMS Pico - Create websites using Pico CMS for Nextcloud.
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace OCA\CMSPico\Tests\Unit\Controller;

use OC\Security\CSP\ContentSecurityPolicyNonceManager;
use OCA\CMSPico\Controller\PicoController;
use OCA\CMSPico\Exceptions\AssetNotFoundException;
use OCA\CMSPico\Exceptions\WebsiteNotFoundException;
use OCA\CMSPico\Exceptions\WebsiteNotPermittedException;
use OCA\CMSPico\Http\NotFoundResponse;
use OCA\CMSPico\Http\PicoAssetResponse;
use OCA\CMSPico\Model\PicoAsset;
use OCA\CMSPico\Model\PicoPage;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\HttpCacheService;
use OCA\CMSPico\Service\PageCacheService;
use OCA\CMSPico\Service\WebsitesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class PicoControllerTest extends TestCase
{
	/** @var WebsitesService|MockObject */
	private $websitesService;

	/** @var PageCacheService|MockObject */
	private $pageCacheService;

	/** @var int[] waits (in milliseconds) the controller asked for between render attempts */
	private $waits = [];

	/** @var bool whether this test put its stand-in server container in place */
	private $serverReplaced = false;

	/** @var string method of the request the controller answers */
	private $requestMethod = 'GET';

	/** @var array<string,string> headers of the request the controller answers */
	private $requestHeaders = [];

	/** @var string|null user the request is made by, null for an anonymous visitor */
	private $userId = null;

	/** @var string value of the http_cache_max_age app setting */
	private $httpCacheMaxAge = '60';

	/** @var int current time */
	private $now = 1796000000;

	protected function setUp(): void
	{
		$this->websitesService = $this->createMock(WebsitesService::class);

		$this->pageCacheService = $this->createMock(PageCacheService::class);
		$this->pageCacheService->method('get')->willReturn(null);

		$this->waits = [];
		$this->requestMethod = 'GET';
		$this->requestHeaders = [];
		$this->userId = null;
		$this->httpCacheMaxAge = '60';

		// Nextcloud's responses read their default headers and the CSP nonce from
		// \OC::$server; without a running server, these tests provide a stand-in
		if (!class_exists('OC')) {
			class_alias(NextcloudServerStandIn::class, 'OC');
		}
		if (\OC::$server === null) {
			\OC::$server = $this->createServerContainer();
			$this->serverReplaced = true;
		}
	}

	protected function tearDown(): void
	{
		if ($this->serverReplaced) {
			\OC::$server = null;
			$this->serverReplaced = false;
		}
	}

	private function createServerContainer(): ContainerInterface
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getId')->willReturn('test-request');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$nonceManager = $this->createMock(ContentSecurityPolicyNonceManager::class);
		$nonceManager->method('getNonce')->willReturn('test-nonce');

		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')->willReturn('');

		$services = [
			IRequest::class => $request,
			IUserSession::class => $userSession,
			ContentSecurityPolicyNonceManager::class => $nonceManager,
			ConfigService::class => $configService,
		];

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(function (string $id) use ($services): bool {
			return isset($services[$id]);
		});
		$container->method('get')->willReturnCallback(function (string $id) use ($services) {
			if (!isset($services[$id])) {
				throw new \RuntimeException('Unexpected service in test: ' . $id);
			}
			return $services[$id];
		});

		return $container;
	}

	private function createController(): PicoController
	{
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturnCallback(function (string $route, array $parameters) {
			return '/index.php/login?redirect_url=' . urlencode($parameters['redirect_url'] ?? '');
		});

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('isLoggedIn')->willReturn($this->userId !== null);
		if ($this->userId !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->userId);
			$userSession->method('getUser')->willReturn($user);
		}

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$request = $this->createRequest();

		// records the waits between render attempts instead of really waiting
		$waits = &$this->waits;
		return new class (
			$request,
			$urlGenerator,
			$userSession,
			$l10n,
			$this->websitesService,
			$this->pageCacheService,
			$this->createHttpCacheService($request),
			$waits
		) extends PicoController {
			/** @var int[] */
			private $waits;

			public function __construct($request, $urlGenerator, $userSession, $l10n, $websitesService, $pageCacheService, $httpCacheService, array &$waits)
			{
				parent::__construct($request, $urlGenerator, $userSession, $l10n, $websitesService, $pageCacheService, $httpCacheService);
				$this->waits = &$waits;
			}

			protected function waitBeforeRetry(int $milliseconds): void
			{
				$this->waits[] = $milliseconds;
			}
		};
	}

	private function createRequest(): IRequest
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturnCallback(function (): string {
			return $this->requestMethod;
		});
		$request->method('getHeader')->willReturnCallback(function (string $name): string {
			return $this->requestHeaders[$name] ?? '';
		});
		$request->method('getRequestUri')->willReturn('/apps/cms_pico/pico/test_site/');
		return $request;
	}

	private function createHttpCacheService(IRequest $request): HttpCacheService
	{
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getAppValue')->willReturnCallback(function (string $app, string $key, string $default = '') {
			return ($key === ConfigService::HTTP_CACHE_MAX_AGE) ? $this->httpCacheMaxAge : $default;
		});
		$configService = new ConfigService($config, new \Psr\Log\NullLogger());

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(function (): int {
			return $this->now;
		});

		return new HttpCacheService($configService, $request, $timeFactory);
	}

	public function testLockedContentFileOnceIsRetriedAndServed(): void
	{
		// ticket #14: a content file is locked for a moment while many pages render at once
		$picoPage = $this->createMock(PicoPage::class);
		$picoPage->method('render')->willReturn('<html>page</html>');
		$picoPage->method('is404Content')->willReturn(false);

		$calls = 0;
		$this->websitesService->method('getPage')->willReturnCallback(
			function () use (&$calls, $picoPage) {
				if ($calls++ === 0) {
					throw new LockedException('content/index.md');
				}
				return $picoPage;
			}
		);

		$response = $this->createController()->getPage('test_site', '');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('MISS', $response->getHeaders()['X-Pico-Cache'] ?? null);
		$this->assertSame('<html>page</html>', $response->render());
	}

	public function testStillLockedContentFileAnswers503AndIsNotCached(): void
	{
		$this->websitesService->method('getPage')->willThrowException(new LockedException('content/index.md'));

		$this->pageCacheService->expects($this->never())->method('set');

		$response = $this->createController()->getPage('test_site', '');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertArrayHasKey('Retry-After', $response->getHeaders());
	}

	public function testStillLockedWaitsAboutOneSecondInAllBeforeAnswering503(): void
	{
		$this->websitesService->expects($this->exactly(4))->method('getPage')
			->willThrowException(new LockedException('content/index.md'));
		$this->pageCacheService->expects($this->never())->method('set');

		$response = $this->createController()->getPage('test_site', '');

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('5', $response->getHeaders()['Retry-After'] ?? null);
		$this->assertCount(3, $this->waits);
		$this->assertGreaterThanOrEqual(800, array_sum($this->waits));
		$this->assertLessThanOrEqual(1200, array_sum($this->waits));
	}

	public function testBuiltinDocumentsAreAnsweredWithTheirContentType(): void
	{
		$documents = [
			'sitemap.xml' => [ '<?xml version="1.0" encoding="UTF-8"?><urlset/>', 'application/xml; charset=utf-8' ],
			'robots.txt' => [ "User-agent: *\n", 'text/plain; charset=utf-8' ],
			'about' => [ '<html>about</html>', 'text/html; charset=utf-8' ],
		];

		$this->websitesService->method('getPage')->willReturnCallback(
			function (string $site, string $page) use ($documents) {
				$picoPage = $this->createMock(PicoPage::class);
				$picoPage->method('render')->willReturn($documents[$page][0]);
				$picoPage->method('is404Content')->willReturn(false);
				$picoPage->method('getContentType')->willReturn($documents[$page][1]);
				return $picoPage;
			}
		);

		$stored = [];
		$this->pageCacheService->method('set')->willReturnCallback(
			function ($site, $page, $viewer, $proxyRequest, $html, $notFound, $contentType) use (&$stored) {
				$stored[$page] = $contentType;
			}
		);

		foreach ([ false, true ] as $proxyRequest) {
			foreach ($documents as $page => [ $output, $contentType ]) {
				$response = $this->createController()->getPage('test_site', $page, $proxyRequest);

				$this->assertSame(Http::STATUS_OK, $response->getStatus());
				$this->assertSame($contentType, $response->getHeaders()['Content-Type'] ?? null);
				$this->assertSame($output, $response->render());
				$this->assertSame($contentType, $stored[$page]);
			}
		}
	}

	public function testCacheHitKeepsTheContentType(): void
	{
		$this->pageCacheService = $this->createMock(PageCacheService::class);
		$this->pageCacheService->method('get')->willReturn([
			'html' => '<?xml version="1.0" encoding="UTF-8"?><urlset/>',
			'notFound' => false,
			'contentType' => 'application/xml; charset=utf-8',
		]);
		$this->websitesService->expects($this->never())->method('getPage');

		$response = $this->createController()->getPage('test_site', 'sitemap.xml', true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('HIT', $response->getHeaders()['X-Pico-Cache'] ?? null);
		$this->assertSame('application/xml; charset=utf-8', $response->getHeaders()['Content-Type'] ?? null);
	}

	public function testUnpublishedPageIsNotFoundAndCachedUntilTheNextPublishTime(): void
	{
		$publishTime = 1796000000;
		$this->websitesService->method('getPage')->willReturnCallback(function () use ($publishTime) {
			// Pico answers an unpublished page with the website's 404 page
			$picoPage = $this->createMock(PicoPage::class);
			$picoPage->method('render')->willReturn('<html>not found</html>');
			$picoPage->method('is404Content')->willReturn(true);
			$picoPage->method('getContentType')->willReturn('text/html; charset=utf-8');
			$picoPage->method('getNextPublishTime')->willReturn($publishTime);
			return $picoPage;
		});

		$this->pageCacheService->expects($this->once())->method('set')->with(
			'test_site',
			'blog/later',
			null,
			false,
			'<html>not found</html>',
			true,
			'text/html; charset=utf-8',
			$publishTime,
			false
		);

		$response = $this->createController()->getPage('test_site', 'blog/later');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('<html>not found</html>', $response->render());
	}

	private function createAsset(string $name, string $mimeType, string $content): PicoAsset
	{
		$asset = $this->createMock(PicoAsset::class);
		$asset->method('getName')->willReturn($name);
		$asset->method('getMimeType')->willReturn($mimeType);
		$asset->method('getSecureMimeType')->willReturn($mimeType);
		$asset->method('getETag')->willReturn('etag-' . $name);
		$asset->method('getLastModified')->willReturn(new \DateTime('2026-12-03 12:00:00'));
		$asset->method('isPublicAsset')->willReturn(true);
		$asset->method('getContent')->willReturn($content);
		return $asset;
	}

	/**
	 * Lets the mocked websites service answer assets from the given list (name => PicoAsset), or not found.
	 *
	 * @param PicoAsset[] $assets
	 * @param string[]    $requested receives the asset names asked for
	 */
	private function serveAssets(array $assets, ?array &$requested = null): void
	{
		$requested = [];
		$this->websitesService->method('getAsset')->willReturnCallback(
			function (string $site, string $asset) use ($assets, &$requested) {
				$requested[] = $asset;
				if (!isset($assets[$asset])) {
					throw new AssetNotFoundException($site, $asset);
				}
				return $assets[$asset];
			}
		);
	}

	private function expectNoPageAndNoCache(): void
	{
		$this->pageCacheService = $this->createMock(PageCacheService::class);
		$this->pageCacheService->expects($this->never())->method('get');
		$this->pageCacheService->expects($this->never())->method('set');
		$this->websitesService->expects($this->never())->method('getPage');
	}

	public function testFaviconIcoIsAnsweredWithTheIcoAsset(): void
	{
		$this->expectNoPageAndNoCache();
		$this->serveAssets([
			'favicon.ico' => $this->createAsset('favicon.ico', 'image/x-icon', 'ICO'),
			'favicon.png' => $this->createAsset('favicon.png', 'image/png', 'PNG'),
		], $requested);

		foreach ([ false, true ] as $proxyRequest) {
			$response = $this->createController()->getPage('test_site', 'favicon.ico', $proxyRequest);

			$this->assertInstanceOf(PicoAssetResponse::class, $response);
			$this->assertSame(Http::STATUS_OK, $response->getStatus());
			$this->assertSame('image/x-icon', $response->getHeaders()['Content-Type'] ?? null);
			$this->assertSame('ICO', $response->render());
		}
		$this->assertSame([ 'favicon.ico', 'favicon.ico' ], $requested);
	}

	public function testFaviconIcoFallsBackToThePngAsset(): void
	{
		$this->expectNoPageAndNoCache();
		$this->serveAssets([
			'favicon.png' => $this->createAsset('favicon.png', 'image/png', 'PNG'),
		], $requested);

		foreach ([ false, true ] as $proxyRequest) {
			$response = $this->createController()->getPage('test_site', 'favicon.ico', $proxyRequest);

			$this->assertInstanceOf(PicoAssetResponse::class, $response);
			$this->assertSame('image/png', $response->getHeaders()['Content-Type'] ?? null);
			$this->assertSame('PNG', $response->render());
		}
		$this->assertSame([ 'favicon.ico', 'favicon.png', 'favicon.ico', 'favicon.png' ], $requested);
	}

	public function testFaviconIcoWithoutIconIsAnEmptyNotFoundWithoutPage(): void
	{
		$this->expectNoPageAndNoCache();
		$this->serveAssets([], $requested);

		foreach ([ false, true ] as $proxyRequest) {
			$response = $this->createController()->getPage('test_site', 'favicon.ico', $proxyRequest);

			$this->assertNotInstanceOf(NotFoundResponse::class, $response);
			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
			$this->assertSame('', $response->render());
			$contentType = $response->getHeaders()['Content-Type'] ?? '';
			$this->assertStringNotContainsString('html', $contentType);
			$this->assertArrayNotHasKey('X-Pico-Cache', $response->getHeaders());
		}
		$this->assertSame([ 'favicon.ico', 'favicon.png', 'favicon.ico', 'favicon.png' ], $requested);
	}

	public function testFaviconIcoAnswersAFreshIconAs304(): void
	{
		$this->serveAssets([ 'favicon.ico' => $this->createAsset('favicon.ico', 'image/x-icon', 'ICO') ]);

		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(function (string $name) {
			return ($name === 'If-None-Match') ? '"etag-favicon.ico"' : '';
		});
		$controller = new PicoController(
			$request,
			$this->createMock(IURLGenerator::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IL10N::class),
			$this->websitesService,
			$this->pageCacheService,
			$this->createHttpCacheService($request)
		);

		$response = $controller->getPage('test_site', 'favicon.ico');

		$this->assertSame(Http::STATUS_NOT_MODIFIED, $response->getStatus());
	}

	public function testFaviconIcoOfAPrivateWebsiteRequiresLogin(): void
	{
		$this->expectNoPageAndNoCache();
		$this->websitesService->method('getAsset')->willThrowException(new WebsiteNotPermittedException('test_site'));

		foreach ([ false, true ] as $proxyRequest) {
			$response = $this->createController()->getPage('test_site', 'favicon.ico', $proxyRequest);

			$this->assertInstanceOf(RedirectResponse::class, $response);
			$this->assertStringStartsWith('/index.php/login', $response->getRedirectURL());
		}
	}

	public function testOtherAssetsStillAnswerNotFoundPages(): void
	{
		$this->serveAssets([]);

		$response = $this->createController()->getAsset('test_site', 'missing.png');

		$this->assertInstanceOf(NotFoundResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testOtherErrorsAreNotRetried(): void
	{
		$this->websitesService->expects($this->once())->method('getPage')
			->willThrowException(new WebsiteNotFoundException('test_site'));
		$this->pageCacheService->expects($this->never())->method('set');

		$response = $this->createController()->getPage('test_site', '');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame([], $this->waits);
	}

	/* HTTP caching (ticket #43) */

	private const NO_STORE = 'no-cache, no-store, must-revalidate';

	/**
	 * Lets the mocked websites service render the given page.
	 */
	private function servePage(string $output, bool $httpCacheable = true, bool $notFound = false, ?int $nextPublishTime = null, string $contentType = 'text/html; charset=utf-8'): void
	{
		$this->websitesService->method('getPage')->willReturnCallback(
			function () use ($output, $httpCacheable, $notFound, $nextPublishTime, $contentType) {
				$picoPage = $this->createMock(PicoPage::class);
				$picoPage->method('render')->willReturn($output);
				$picoPage->method('is404Content')->willReturn($notFound);
				$picoPage->method('getContentType')->willReturn($contentType);
				$picoPage->method('getNextPublishTime')->willReturn($nextPublishTime);
				$picoPage->method('isHttpCacheable')->willReturn($httpCacheable);
				return $picoPage;
			}
		);
	}

	/**
	 * Lets the mocked page cache answer with a stored entry.
	 */
	private function hitPage(string $html, bool $httpCacheable = true, bool $notFound = false, ?int $expires = null): void
	{
		$this->pageCacheService = $this->createMock(PageCacheService::class);
		$this->pageCacheService->method('get')->willReturn([
			'html' => $html,
			'notFound' => $notFound,
			'contentType' => 'text/html; charset=utf-8',
			'httpCacheable' => $httpCacheable,
			'expires' => $expires,
		]);
		$this->websitesService->expects($this->never())->method('getPage');
	}

	private function assertCacheable(Response $response, string $body, int $maxAge = 60): void
	{
		$headers = $response->getHeaders();
		$this->assertSame('public, max-age=' . $maxAge . ', must-revalidate', $headers['Cache-Control'] ?? null);
		$this->assertSame('"' . sha1($body) . '"', $headers['ETag'] ?? null);
		$this->assertSame(gmdate('D, d M Y H:i:s', $this->now + $maxAge) . ' GMT', $headers['Expires'] ?? null);
	}

	private function assertNotCacheable(Response $response): void
	{
		$headers = $response->getHeaders();
		$this->assertSame(self::NO_STORE, $headers['Cache-Control'] ?? null);
		$this->assertArrayNotHasKey('ETag', $headers);
		$this->assertArrayNotHasKey('Last-Modified', $headers);
	}

	public function testAnonymousPublicPageIsCacheableOnMiss(): void
	{
		$this->servePage('<html>page</html>');
		$this->pageCacheService->expects($this->once())->method('set')->with(
			'test_site', 'about', null, false, '<html>page</html>', false, 'text/html; charset=utf-8', null, true
		);

		$response = $this->createController()->getPage('test_site', 'about');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('MISS', $response->getHeaders()['X-Pico-Cache'] ?? null);
		$this->assertSame('<html>page</html>', $response->render());
		$this->assertCacheable($response, '<html>page</html>');
	}

	public function testHitAndMissGiveTheSameBodyAndETag(): void
	{
		$this->servePage('<html>page</html>');
		$miss = $this->createController()->getPage('test_site', 'about');

		$this->hitPage('<html>page</html>');
		$hit = $this->createController()->getPage('test_site', 'about');

		$this->assertSame('HIT', $hit->getHeaders()['X-Pico-Cache'] ?? null);
		$this->assertSame($miss->render(), $hit->render());
		$this->assertCacheable($hit, '<html>page</html>');
		$this->assertSame($miss->getHeaders()['ETag'], $hit->getHeaders()['ETag']);
	}

	public function testPublicDocumentsAreCacheable(): void
	{
		$documents = [
			'feed.xml' => [ '<feed/>', 'application/atom+xml; charset=utf-8' ],
			'sitemap.xml' => [ '<urlset/>', 'application/xml; charset=utf-8' ],
			'robots.txt' => [ "User-agent: *\n", 'text/plain; charset=utf-8' ],
			'search.json' => [ '{"posts":[]}', 'application/json; charset=utf-8' ],
		];
		foreach ($documents as $page => [ $output, $contentType ]) {
			$this->websitesService = $this->createMock(WebsitesService::class);
			$this->servePage($output, true, false, null, $contentType);

			$response = $this->createController()->getPage('test_site', $page, true);

			$this->assertSame($contentType, $response->getHeaders()['Content-Type'] ?? null, $page);
			$this->assertCacheable($response, $output);
		}
	}

	public static function matchingValidatorProvider(): array
	{
		$etag = sha1('<html>page</html>');
		return [
			'strong' => [ '"' . $etag . '"' ],
			'weak' => [ 'W/"' . $etag . '"' ],
			'list' => [ '"other", W/"' . $etag . '"' ],
			'apache gzip' => [ '"' . $etag . '-gzip"' ],
			'apache brotli' => [ '"' . $etag . '-br"' ],
			'any' => [ '*' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('matchingValidatorProvider')]
	public function testMatchingValidatorIsAnswered304(string $ifNoneMatch): void
	{
		$this->requestHeaders = [ 'If-None-Match' => $ifNoneMatch ];

		foreach ([ 'miss', 'hit' ] as $path) {
			if ($path === 'miss') {
				$this->servePage('<html>page</html>');
			} else {
				$this->hitPage('<html>page</html>');
			}

			$response = $this->createController()->getPage('test_site', 'about');

			$this->assertSame(Http::STATUS_NOT_MODIFIED, $response->getStatus(), $path);
			$this->assertSame('', $response->render(), $path);
			$this->assertCacheable($response, '<html>page</html>');
		}
	}

	public function testOtherValidatorIsAnsweredWithThePage(): void
	{
		$this->requestHeaders = [ 'If-None-Match' => '"' . sha1('<html>old</html>') . '"' ];
		$this->servePage('<html>page</html>');

		$response = $this->createController()->getPage('test_site', 'about');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('<html>page</html>', $response->render());
		$this->assertCacheable($response, '<html>page</html>');
	}

	public static function disabledMaxAgeProvider(): array
	{
		return [ 'zero' => [ '0' ], 'negative' => [ '-60' ], 'not a number' => [ 'soon' ], 'fraction' => [ '1.5' ], 'empty' => [ '' ] ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('disabledMaxAgeProvider')]
	public function testMaxAgeZeroOrInvalidKeepsTodaysHeaders(string $maxAge): void
	{
		$this->httpCacheMaxAge = $maxAge;
		$this->requestHeaders = [ 'If-None-Match' => '"' . sha1('<html>page</html>') . '"' ];
		$this->servePage('<html>page</html>');

		$response = $this->createController()->getPage('test_site', 'about');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertNotCacheable($response);

		$this->hitPage('<html>page</html>');
		$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));
	}

	public function testDefaultMaxAgeIsSixtySeconds(): void
	{
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getAppValue')->willReturnArgument(2);
		$configService = new ConfigService($config, new \Psr\Log\NullLogger());

		$this->assertSame('60', $configService->getAppValue(ConfigService::HTTP_CACHE_MAX_AGE));
		$this->assertSame(60, $configService->getHttpCacheMaxAge());
	}

	public function testLoggedInViewerIsNeverCacheable(): void
	{
		$this->userId = 'admin';
		$this->servePage('<html>page</html>');
		$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));

		$this->hitPage('<html>page</html>');
		$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));
	}

	public function testPageThatIsNotHttpCacheableIsNeverCacheable(): void
	{
		// a private website, a page with an access rule, a draft or scheduled preview (see PicoPageTest)
		$this->servePage('<html>page</html>', false);
		$this->pageCacheService->expects($this->once())->method('set')->with(
			'test_site', 'about', null, false, '<html>page</html>', false, 'text/html; charset=utf-8', null, false
		);
		$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));

		$this->hitPage('<html>page</html>', false);
		$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));
	}

	public function testNotFoundIsNeverCacheable(): void
	{
		$this->servePage('<html>404</html>', true, true);
		$response = $this->createController()->getPage('test_site', 'missing');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertNotCacheable($response);

		$this->hitPage('<html>404</html>', true, true);
		$response = $this->createController()->getPage('test_site', 'missing');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertNotCacheable($response);
	}

	public function testOnlyGetRequestsAreCacheable(): void
	{
		foreach ([ 'HEAD', 'POST' ] as $method) {
			$this->requestMethod = $method;
			$this->websitesService = $this->createMock(WebsitesService::class);
			$this->servePage('<html>page</html>');

			$this->assertNotCacheable($this->createController()->getPage('test_site', 'about'));
		}
	}

	public function testScheduledPageLimitsTheFreshness(): void
	{
		$this->servePage('<html>blog</html>', true, false, $this->now + 25);
		$this->assertCacheable($this->createController()->getPage('test_site', 'blog'), '<html>blog</html>', 25);

		$this->hitPage('<html>blog</html>', true, false, $this->now + 10);
		$this->assertCacheable($this->createController()->getPage('test_site', 'blog'), '<html>blog</html>', 10);

		// a later publish time than the max-age changes nothing
		$this->hitPage('<html>blog</html>', true, false, $this->now + 3600);
		$this->assertCacheable($this->createController()->getPage('test_site', 'blog'), '<html>blog</html>', 60);
	}

	public function testPageThatIsAlreadyDueIsNotCacheable(): void
	{
		foreach ([ 0, -5 ] as $offset) {
			$this->websitesService = $this->createMock(WebsitesService::class);
			$this->servePage('<html>blog</html>', true, false, $this->now + $offset);

			$this->assertNotCacheable($this->createController()->getPage('test_site', 'blog'));
		}
	}

	public function testErrorsAndRedirectsAreNeverCacheable(): void
	{
		$this->websitesService->method('getPage')->willThrowException(new WebsiteNotPermittedException('test_site'));
		$response = $this->createController()->getPage('test_site', 'about');
		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertNotCacheable($response);

		$this->websitesService = $this->createMock(WebsitesService::class);
		$this->websitesService->method('getPage')->willThrowException(new WebsiteNotFoundException('test_site'));
		$response = $this->createController()->getPage('test_site', 'about');
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertNotCacheable($response);

		$this->websitesService = $this->createMock(WebsitesService::class);
		$this->websitesService->method('getPage')->willThrowException(new LockedException('content/index.md'));
		$response = $this->createController()->getPage('test_site', 'about');
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertNotCacheable($response);
	}

	public function testAssetsKeepTheirOwnCacheHeaders(): void
	{
		$this->serveAssets([ 'logo.png' => $this->createAsset('logo.png', 'image/png', 'PNG') ]);

		$response = $this->createController()->getAsset('test_site', 'logo.png', 'assets-etag');

		$this->assertSame('public, max-age=2592000', $response->getHeaders()['Cache-Control'] ?? null);
		$this->assertSame('"etag-logo.png"', $response->getHeaders()['ETag'] ?? null);
	}
}

/**
 * Stand-in for Nextcloud's \OC class (aliased to it in PicoControllerTest::setUp()) when no server is loaded.
 */
class NextcloudServerStandIn
{
	/** @var ContainerInterface|null */
	public static $server;
}
