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

use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\ContentCacheService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ContentCacheServiceTest extends TestCase
{
	/** @var array<string, mixed> */
	private $cacheData = [];

	private function createService(string $appVersion, bool $available = true): ContentCacheService
	{
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(function (string $key) {
			return $this->cacheData[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(function (string $key, $value, int $ttl = 0) {
			$this->cacheData[$key] = $value;
			return true;
		});

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn($available);
		$cacheFactory->method('createDistributed')->with('cms_pico.content')->willReturn($cache);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(function (string $app, string $key, $default = '') use ($appVersion) {
			return ($key === 'installed_version') ? $appVersion : $default;
		});

		return new ContentCacheService($cacheFactory, new ConfigService($config, new NullLogger()));
	}

	public function testRoundtrip(): void
	{
		$service = $this->createService('1.0.0');
		$this->assertTrue($service->isEnabled());

		$entry = [ 'content' => "---\nTitle: A\n---\n", 'metaKey' => 'k', 'meta' => [ 'title' => 'A', 'time' => 5 ] ];
		$service->set([ 1, '/site/', 'a.md', 'v1' ], $entry);

		$this->assertSame($entry, $service->get([ 1, '/site/', 'a.md', 'v1' ]));
		$this->assertNull($service->get([ 1, '/site/', 'a.md', 'v2' ]));
		$this->assertNull($service->get([ 2, '/site/', 'a.md', 'v1' ]));
		$this->assertNull($service->get([ 1, '/other/', 'a.md', 'v1' ]));
	}

	public function testAnAppUpdateInvalidatesEveryEntry(): void
	{
		$this->createService('1.0.0')->set([ 1, '/site/', 'a.md', 'v1' ], [ 'content' => 'A' ]);

		$this->assertNull($this->createService('1.0.1')->get([ 1, '/site/', 'a.md', 'v1' ]));
	}

	public function testEntriesTheCacheCantStoreAreLeftOut(): void
	{
		$service = $this->createService('1.0.0');
		$service->set([ 1, '/site/', 'a.md', 'v1' ], [ 'content' => "invalid \xff UTF-8" ]);

		$this->assertSame([], $this->cacheData);
	}

	public function testWithoutAMemoryCacheNothingIsCached(): void
	{
		$service = $this->createService('1.0.0', false);
		$this->assertFalse($service->isEnabled());

		$service->set([ 1, '/site/', 'a.md', 'v1' ], [ 'content' => 'A' ]);
		$this->assertNull($service->get([ 1, '/site/', 'a.md', 'v1' ]));
		$this->assertSame([], $this->cacheData);
	}
}
