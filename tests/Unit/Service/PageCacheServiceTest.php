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

namespace OCA\CMSPico\Tests\Unit\Service;

use OCA\CMSPico\Files\StorageFolder;
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteCore;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\PageCacheService;
use OCA\CMSPico\Service\WebsitesService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PageCacheServiceTest extends TestCase
{
	/** @var array<string,mixed> */
	private array $cacheData = [];

	/** @var IRequest|MockObject */
	private $request;

	/** @var ConfigService|MockObject */
	private $configService;

	/** @var WebsitesService|MockObject */
	private $websitesService;

	/** @var string */
	private $websiteEtag = 'etag-1';

	/** @var string */
	private $customDomains = '';

	/** @var int */
	private $websiteType = WebsiteCore::TYPE_PUBLIC;

	/** @var array<string,int> TTLs the entries were stored with */
	private array $cacheTtls = [];

	/** @var int current time of the time factory */
	private int $now = 1796000000;

	protected function setUp(): void
	{
		$this->cacheData = [];
		$this->cacheTtls = [];

		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getMethod')->willReturn('GET');
		$this->request->method('getRequestUri')->willReturn('/sites/test_site/some/page');

		$this->configService = $this->createMock(ConfigService::class);
		$this->configService->method('getAppValue')->willReturnCallback(function (string $key) {
			if ($key === ConfigService::CUSTOM_DOMAINS) {
				return $this->customDomains;
			}
			return ($key === ConfigService::PAGE_CACHE) ? '1' : '';
		});

		$ocFolder = $this->createMock(Folder::class);
		$ocFolder->method('getEtag')->willReturnCallback(function () {
			return $this->websiteEtag;
		});

		$folder = $this->createMock(StorageFolder::class);
		$folder->method('getOCNode')->willReturn($ocFolder);

		$website = $this->createMock(Website::class);
		$website->method('getType')->willReturnCallback(function () {
			return $this->websiteType;
		});
		$website->method('getWebsiteFolder')->willReturn($folder);

		$this->websitesService = $this->createMock(WebsitesService::class);
		$this->websitesService->method('getWebsiteFromSite')->willReturn($website);
	}

	private function createPageCacheService(): PageCacheService
	{
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(function (string $key) {
			return $this->cacheData[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(function (string $key, $value, int $ttl = 0) {
			$this->cacheData[$key] = $value;
			$this->cacheTtls[$key] = $ttl;
			return true;
		});
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(function (): int {
			return $this->now;
		});

		return new PageCacheService(
			$cacheFactory,
			$this->request,
			$this->configService,
			$this->websitesService,
			$timeFactory
		);
	}

	public function testRoundtrip(): void
	{
		$service = $this->createPageCacheService();

		$this->assertNull($service->get('test_site', 'some/page', null, false));

		$service->set('test_site', 'some/page', null, false, '<html>content</html>', false);

		$this->assertSame(
			[
				'html' => '<html>content</html>',
				'notFound' => false,
				'contentType' => 'text/html; charset=utf-8',
				'httpCacheable' => false,
				'expires' => null,
			],
			$service->get('test_site', 'some/page', null, false)
		);
	}

	public function testHitReturnsTheStoredBodyUnchanged(): void
	{
		// ticket #43: no nonce is stored or swapped in, so every anonymous request gets the same bytes
		$html = '<script src="/t/theme-init.js"></script><script nonce="abc">x</script>' . "\n<p>\u{e9} &amp;</p>";
		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, $html, false);
		foreach ($this->cacheData as $data) {
			$this->assertArrayNotHasKey('nonce', $data);
		}

		$first = $this->createPageCacheService()->get('test_site', '', null, false);
		$second = $this->createPageCacheService()->get('test_site', '', null, false);
		$this->assertSame($html, $first['html']);
		$this->assertSame($first['html'], $second['html']);
	}

	public function testEntryWithANonceFromAnOlderVersionIsAMiss(): void
	{
		$service = $this->createPageCacheService();
		$service->set('test_site', '', null, false, '<script nonce="old">x</script>', false);
		foreach ($this->cacheData as $key => $data) {
			$this->cacheData[$key] = $data + [ 'nonce' => 'old' ];
		}

		$this->assertNull($service->get('test_site', '', null, false));
	}

	public function testHttpCacheabilityIsStoredWithTheEntry(): void
	{
		$service = $this->createPageCacheService();
		$publishTime = $this->now + 600;

		$service->set('test_site', 'a', null, false, '<html>a</html>', false, 'text/html; charset=utf-8', null, true);
		$service->set('test_site', 'b', null, false, '<html>b</html>', false, 'text/html; charset=utf-8', $publishTime);
		$service->set('test_site', 'c', null, false, '<html>c</html>', false, 'text/html; charset=utf-8', $publishTime, true);

		$this->assertTrue($service->get('test_site', 'a', null, false)['httpCacheable']);
		$this->assertNull($service->get('test_site', 'a', null, false)['expires']);
		$this->assertFalse($service->get('test_site', 'b', null, false)['httpCacheable']);
		$this->assertTrue($service->get('test_site', 'c', null, false)['httpCacheable']);
		$this->assertSame($publishTime, $service->get('test_site', 'c', null, false)['expires']);
	}

	public function testEntryWithoutHttpCacheabilityIsNotHttpCacheable(): void
	{
		$service = $this->createPageCacheService();
		$service->set('test_site', '', null, false, '<html>x</html>', false, 'text/html; charset=utf-8', null, true);
		foreach ($this->cacheData as $key => $data) {
			unset($data['httpCacheable']);
			$this->cacheData[$key] = $data;
		}

		$this->assertFalse($service->get('test_site', '', null, false)['httpCacheable']);
	}

	public function testNotFoundPagesAreCached(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', 'missing', null, false, '<html>404</html>', true);

		$cached = $service->get('test_site', 'missing', null, false);
		$this->assertSame('<html>404</html>', $cached['html']);
		$this->assertTrue($cached['notFound']);
		$this->assertFalse($cached['httpCacheable']);
	}

	public function testLoggedInViewerIsNotCached(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', '', 'admin', false, '<html>x</html>', false);

		$this->assertNull($service->get('test_site', '', 'admin', false));
		$this->assertSame([], $this->cacheData);
	}

	public function testDisabledCacheIsBypassed(): void
	{
		$this->configService = $this->createMock(ConfigService::class);
		$this->configService->method('getAppValue')->willReturn('0');

		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, '<html>x</html>', false);

		$this->assertNull($service->get('test_site', '', null, false));
		$this->assertSame([], $this->cacheData);
	}

	public function testNonGetRequestIsNotCached(): void
	{
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getMethod')->willReturn('POST');
		$this->request->method('getRequestUri')->willReturn('/sites/test_site/');

		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, '<html>x</html>', false);

		$this->assertNull($service->get('test_site', '', null, false));
	}

	public function testQueryStringIsNotCached(): void
	{
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getMethod')->willReturn('GET');
		$this->request->method('getRequestUri')->willReturn('/sites/test_site/?q=x');

		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, '<html>x</html>', false);

		$this->assertNull($service->get('test_site', '', null, false));
	}

	public function testPrivateWebsiteIsNotCached(): void
	{
		$this->websiteType = WebsiteCore::TYPE_PRIVATE;

		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, '<html>x</html>', false);

		$this->assertNull($service->get('test_site', '', null, false));
		$this->assertSame([], $this->cacheData);
	}

	public function testContentChangeInvalidates(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', '', null, false, '<html>old</html>', false);
		$this->assertNotNull($service->get('test_site', '', null, false));

		$this->websiteEtag = 'etag-2';

		$this->assertNull($service->get('test_site', '', null, false));
	}

	public function testContentChangeDuringRenderIsNotServed(): void
	{
		// ticket #12: one request looks up, renders, stores; the content changes while it renders
		$service = $this->createPageCacheService();

		$this->assertNull($service->get('test_site', 'fr', null, false));

		$this->websiteEtag = 'etag-2';

		$service->set('test_site', 'fr', null, false, '<html>404</html>', true);

		// the next request sees the new content's etag and must not get the page rendered from the old content
		$this->assertNull($service->get('test_site', 'fr', null, false));
	}

	public function testPagesAreCachedIndependently(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', 'a', null, false, '<html>a</html>', false);
		$service->set('test_site', 'b', null, false, '<html>b</html>', false);

		$this->assertSame('<html>a</html>', $service->get('test_site', 'a', null, false)['html']);
		$this->assertSame('<html>b</html>', $service->get('test_site', 'b', null, false)['html']);
		$this->assertNull($service->get('test_site', 'c', null, false));
	}

	public function testPagesOfTheBlogIndexNeverShareAnEntry(): void
	{
		$service = $this->createPageCacheService();

		foreach ([ false, true ] as $proxyRequest) {
			// a cached page 2 is no hit for page 1
			$service->set('test_site', 'blog/page/2', null, $proxyRequest, '<html>page 2</html>', false);
			$this->assertNull($service->get('test_site', 'blog', null, $proxyRequest));

			// and a cached page 1 none for page 2 or 3
			$service->set('test_site', 'blog', null, $proxyRequest, '<html>page 1</html>', false);
			$this->assertSame('<html>page 1</html>', $service->get('test_site', 'blog', null, $proxyRequest)['html']);
			$this->assertSame('<html>page 2</html>', $service->get('test_site', 'blog/page/2', null, $proxyRequest)['html']);
			$this->assertNull($service->get('test_site', 'blog/page/3', null, $proxyRequest));
		}

		$this->assertCount(4, $this->cacheData);
	}

	public function testCustomDomainChangeInvalidates(): void
	{
		// the canonical URL depends on the custom domains, so cached pages must not outlive a change
		$service = $this->createPageCacheService();

		$this->customDomains = '{"example.com": "test_site"}';
		$service->set('test_site', '', null, false, '<link rel="canonical" href="https://example.com/">', false);
		$this->assertNotNull($service->get('test_site', '', null, false));

		$this->customDomains = '{"example.org": "test_site"}';
		$this->assertNull($service->get('test_site', '', null, false));
	}

	public function testContentTypeIsStoredWithTheEntry(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', 'sitemap.xml', null, false, '<urlset/>', false, 'application/xml; charset=utf-8');
		$service->set('test_site', 'robots.txt', null, false, 'User-agent: *', false, 'text/plain; charset=utf-8');

		$this->assertSame('application/xml; charset=utf-8', $service->get('test_site', 'sitemap.xml', null, false)['contentType']);
		$this->assertSame('text/plain; charset=utf-8', $service->get('test_site', 'robots.txt', null, false)['contentType']);
	}

	public function testEntryWithoutContentTypeIsHtml(): void
	{
		$service = $this->createPageCacheService();

		// an entry stored before content types were cached
		$service->set('test_site', 'old', null, false, '<html>old</html>', false);
		foreach ($this->cacheData as $key => $data) {
			unset($data['contentType']);
			$this->cacheData[$key] = $data;
		}

		$cached = $service->get('test_site', 'old', null, false);
		$this->assertSame('<html>old</html>', $cached['html']);
		$this->assertSame('text/html; charset=utf-8', $cached['contentType']);
	}

	public function testWithoutScheduledPagesTheLifetimeIsADay(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', 'blog', null, false, '<html>blog</html>', false);

		$this->assertSame([ 86400 ], array_values($this->cacheTtls));
		$this->now += 86399;
		$this->assertNotNull($service->get('test_site', 'blog', null, false));
	}

	public function testEntryRenderedBeforeAScheduledTimeIsNotServedAfterIt(): void
	{
		$service = $this->createPageCacheService();
		$publishTime = $this->now + 3600;

		// the blog index without the scheduled post, and the scheduled post's 404
		$service->set('test_site', 'blog', null, false, '<html>blog</html>', false, 'text/html; charset=utf-8', $publishTime);
		$service->set('test_site', 'blog/later', null, false, '<html>404</html>', true, 'text/html; charset=utf-8', $publishTime);
		$this->assertSame([ 3600, 3600 ], array_values($this->cacheTtls));

		$this->now = $publishTime - 1;
		$this->assertSame('<html>blog</html>', $service->get('test_site', 'blog', null, false)['html']);
		$this->assertTrue($service->get('test_site', 'blog/later', null, false)['notFound']);

		$this->now = $publishTime;
		$this->assertNull($service->get('test_site', 'blog', null, false));
		$this->assertNull($service->get('test_site', 'blog/later', null, false));
	}

	public function testLifetimeStaysWithinBounds(): void
	{
		$service = $this->createPageCacheService();

		$service->set('test_site', 'far', null, false, 'far', false, 'text/html; charset=utf-8', $this->now + 7 * 86400);
		$service->set('test_site', 'past', null, false, 'past', false, 'text/html; charset=utf-8', $this->now - 5);

		$this->assertSame([ 86400, 1 ], array_values($this->cacheTtls));
		$this->assertNotNull($service->get('test_site', 'far', null, false));
		$this->assertNull($service->get('test_site', 'past', null, false));
	}
}
