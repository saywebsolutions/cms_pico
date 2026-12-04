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

namespace OCA\CMSPico\Tests\Unit\Pico;

use OCA\CMSPico\Files\FileInterface;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\StorageFolder;
use OCA\CMSPico\Files\StorageScanner;
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteRequest;
use OCA\CMSPico\Pico;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\ContentCacheService;
use OCA\CMSPico\Service\FileService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\PicoService;
use OCP\Files\File as OCFile;
use OCP\Files\Folder as OCFolder;
use OCP\Files\Node as OCNode;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Renders websites on temporary local directories through Pico with an in-memory content cache and checks
 * that unchanged content files are neither read through Nextcloud nor purified again, that every change
 * is noticed, that websites never share entries and that visibility is decided on every request.
 */
class ContentCacheTest extends TestCase
{
	private const SITE_URL = 'https://cloud.example.org/index.php/apps/cms_pico/pico/my_site/';
	private const TIMEZONE = 'Europe/Berlin';
	private const OWNER = 'admin';

	/** @var string[] root directories of the test websites */
	private $rootDirs = [];

	/** @var string */
	private $timezone;

	/** @var array<string, mixed> contents of the in-memory cache */
	private $cacheData = [];

	/** @var bool whether the cache factory reports a memory cache */
	private $cacheAvailable = true;

	/** @var string[] content files read through the (mocked) Nextcloud file layer, relative to the website */
	private $reads = [];

	/** @var int calls of Pico::purifyFileMeta() for a file's meta (nested arrays not counted) */
	private $purifications = 0;

	/** @var int the time the tests run at: 2026-12-05 12:00 in Berlin */
	private $now;

	/** @var int how many of the next attempts to look up the content folder fail */
	private $contentLookupFailures = 0;

	/** @var callable|null called with the path of a content file right before it is read */
	private $beforeRead;

	/**
	 * @var bool whether the content folder is served through (mocked) Nextcloud file nodes, like storage that
	 *           isn't local, instead of the local disk
	 */
	private $storage = false;

	/** @var array<string, array{etag?: string, mtime?: int, size?: int}> Nextcloud's file cache data by content path */
	private $storageMeta = [];

	/** @var bool whether this test put its stand-in server container in place */
	private $serverReplaced = false;

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();
		$this->now = (new \DateTimeImmutable('2026-12-05 12:00:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();
	}

	protected function tearDown(): void
	{
		foreach ($this->rootDirs as $rootDir) {
			$this->removeDir($rootDir);
		}
		date_default_timezone_set($this->timezone);

		if ($this->serverReplaced) {
			\OC::$server = null;
			$this->serverReplaced = false;
		}
	}

	private function createSite(array $files): string
	{
		$rootDir = sys_get_temp_dir() . '/cms_pico_content_cache_' . bin2hex(random_bytes(6));
		$this->rootDirs[] = $rootDir;

		$this->writeFile($rootDir, 'config/.keep', '');
		$this->writeFile($rootDir, 'plugins/.keep', '');
		$this->writeFile($rootDir, 'themes/test/pico-theme.yml', "api_version: 3\n");
		$this->writeFile(
			$rootDir,
			'themes/test/index.twig',
			"{% for page in pages %}[{{ page.id }}:{{ page.title }}]{% endfor %}\n"
			. "<main>{{ meta.title }}|{{ content }}</main>\n"
		);

		$this->writeFile($rootDir, 'content/404.md', "---\nTitle: Not found\n---\nThis page does not exist.\n");
		foreach ($files as $path => $content) {
			$this->writeFile($rootDir, 'content/' . $path, $content);
		}

		return $rootDir;
	}

	private function writeFile(string $rootDir, string $path, string $content): void
	{
		$file = $rootDir . '/' . $path;
		if (!is_dir(dirname($file))) {
			mkdir(dirname($file), 0777, true);
		}
		file_put_contents($file, $content);
	}

	private function removeDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		foreach (scandir($dir) as $name) {
			if (($name === '.') || ($name === '..')) {
				continue;
			}
			$path = $dir . '/' . $name;
			is_dir($path) ? $this->removeDir($path) : unlink($path);
		}
		rmdir($dir);
	}

	/**
	 * Returns the website folder as Nextcloud's file layer serves it for storage that isn't local: real
	 * StorageFolder/StorageFile nodes on mocked Nextcloud nodes, mapped to the files on the disk. The etag,
	 * mtime and size come from $storageMeta (like Nextcloud's file cache), not from the disk.
	 */
	private function createStorageFolder(string $rootDir): StorageFolder
	{
		$this->setUpServer();
		return new StorageFolder($this->createOCNode($rootDir, ''));
	}

	private function createOCNode(string $rootDir, string $path): OCNode
	{
		$localPath = $rootDir . $path;
		$ocPath = '/' . self::OWNER . '/files/site' . $path;

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(false);

		if (is_dir($localPath)) {
			$node = $this->createMock(OCFolder::class);
			$node->method('getDirectoryListing')->willReturnCallback(function () use ($rootDir, $path, $localPath): array {
				$nodes = [];
				foreach (scandir($localPath) as $name) {
					if (($name !== '.') && ($name !== '..')) {
						$nodes[] = $this->createOCNode($rootDir, $path . '/' . $name);
					}
				}
				return $nodes;
			});
			$node->method('get')->willReturnCallback(function (string $subPath) use ($rootDir, $path): OCNode {
				$subPath = $path . '/' . trim($subPath, '/');
				if (!file_exists($rootDir . $subPath)) {
					throw new NotFoundException();
				}
				return $this->createOCNode($rootDir, $subPath);
			});
		} else {
			$meta = $this->storageMeta[ltrim($path, '/')] ?? [];

			$node = $this->createMock(OCFile::class);
			$node->method('getExtension')->willReturn(pathinfo($path, PATHINFO_EXTENSION));
			$node->method('getContent')->willReturnCallback(function () use ($path, $localPath): string {
				$this->reads[] = ltrim($path, '/');
				return (string) file_get_contents($localPath);
			});
			$node->method('getEtag')->willReturn($meta['etag'] ?? 'etag' . $path);
			$node->method('getMTime')->willReturn($meta['mtime'] ?? 1764590400);
			$node->method('getSize')->willReturn($meta['size'] ?? 100);
		}

		$node->method('getPath')->willReturn(rtrim($ocPath, '/'));
		$node->method('getName')->willReturn(basename($ocPath));
		$node->method('getStorage')->willReturn($storage);
		$node->method('getParent')->willReturnCallback(function () use ($rootDir, $path): OCNode {
			return $this->createOCNode($rootDir, rtrim(dirname($path), '/'));
		});

		return $node;
	}

	/**
	 * The storage nodes look up services through \OC::$server; without a running server, a stand-in is used.
	 */
	private function setUpServer(): void
	{
		if (!class_exists('OC')) {
			class_alias(ContentCacheTestServerStandIn::class, 'OC');
		}
		if (\OC::$server !== null) {
			return;
		}

		$services = [
			MiscService::class => new MiscService(
				$this->createMock(IL10N::class),
				$this->createMock(ConfigService::class),
				$this->createMock(FileService::class)
			),
			ITempManager::class => $this->createMock(ITempManager::class),
			StorageScanner::class => $this->createMock(StorageScanner::class),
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

		\OC::$server = $container;
		$this->serverReplaced = true;
	}

	private function createContentCache(): ContentCacheService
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
		$cacheFactory->method('isAvailable')->willReturnCallback(function (): bool {
			return $this->cacheAvailable;
		});
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(function (string $app, string $key, $default = '') {
			return ($key === 'installed_version') ? '2.0.0-test' : $default;
		});

		return new ContentCacheService($cacheFactory, new ConfigService($config, new NullLogger()));
	}

	/**
	 * Runs Pico for a request of the given page of the website in the given directory and returns the output.
	 */
	private function runPico(
		string $rootDir,
		string $page,
		int $websiteId = 1,
		?string $viewer = null,
		?int $now = null
	): string {
		$picoService = $this->createMock(PicoService::class);
		$picoService->method('getRelativePath')->willReturnCallback(
			function (Website $website, string $absolutePath) use ($rootDir): array {
				$relativePath = substr($absolutePath, strlen($rootDir) + 1);
				if (strncmp($relativePath . '/', 'content/', 8) === 0) {
					if ($this->contentLookupFailures > 0) {
						$this->contentLookupFailures--;
						throw new NotPermittedException();
					}

					if ($this->storage) {
						return [ $this->createStorageFolder($rootDir), $rootDir, $relativePath ];
					}
				}

				$folder = $this->createMock(FolderInterface::class);
				$folder->method('isLocal')->willReturn(true);
				$folder->method('getFile')->willReturnCallback(function (string $path) use ($rootDir) {
					if (strncmp($path, 'content/', 8) === 0) {
						if ($this->beforeRead !== null) {
							($this->beforeRead)($path);
						}
						$this->reads[] = $path;
					}

					$file = $this->createMock(FileInterface::class);
					$file->method('getContent')->willReturn((string) file_get_contents($rootDir . '/' . $path));
					return $file;
				});

				return [ $folder, $rootDir, $relativePath ];
			}
		);

		$website = $this->createMock(Website::class);
		$website->method('getId')->willReturn($websiteId);
		$website->method('getWebsitePath')->willReturn($rootDir . '/');
		$website->method('getUserId')->willReturn(self::OWNER);

		$websiteRequest = $this->createMock(WebsiteRequest::class);
		$websiteRequest->method('getWebsite')->willReturn($website);
		$websiteRequest->method('getPage')->willReturn($page);
		$websiteRequest->method('getViewer')->willReturn($viewer);

		$pico = new class (
			$rootDir,
			$rootDir . '/config/',
			$rootDir . '/plugins/',
			$rootDir . '/themes/',
			false,
			$picoService
		) extends Pico {
			/** @var callable|null */
			public $onPurify;

			/** @var int */
			private $depth = 0;

			protected function purifyFileMeta(array $meta): array
			{
				if (($this->depth === 0) && ($this->onPurify !== null)) {
					($this->onPurify)();
				}

				$this->depth++;
				try {
					return parent::purifyFileMeta($meta);
				} finally {
					$this->depth--;
				}
			}
		};
		$pico->onPurify = function (): void {
			$this->purifications++;
		};

		$pico->setRequestUrl($page);
		$pico->setNextcloudWebsite($websiteRequest);
		$pico->setContentCache($this->createContentCache());
		$pico->setCurrentTime($now ?? $this->now);
		$pico->setConfig([
			'site_title' => 'My Site',
			'base_url' => self::SITE_URL,
			'rewrite_url' => true,
			'debug' => false,
			'timezone' => self::TIMEZONE,
			'theme' => 'test',
			'themes_url' => 'https://cloud.example.org/themes/',
			'content_dir' => $rootDir . '/content/',
			'content_ext' => '.md',
			'assets_dir' => $rootDir . '/assets/',
			'assets_url' => self::SITE_URL . 'assets/',
			'plugins_url' => 'https://cloud.example.org/plugins/',
		]);

		$this->reads = [];
		$this->purifications = 0;

		return $pico->run();
	}

	private function createBlog(): string
	{
		return $this->createSite([
			'index.md' => "---\nTitle: Home\n---\nHome\n",
			'blog/alpha.md' => "---\nTitle: Alpha <script>x</script>\nDate: 2026-11-01\n---\nAlpha body\n",
			'blog/beta.md' => "---\nTitle: Beta\nDate: 2026-11-02\n---\nBeta body\n",
			'blog/gamma.md' => "---\nTitle: Gamma\nDate: 2026-11-03\n---\nGamma body\n",
		]);
	}

	public function testUnchangedFilesAreNotReadOrPurifiedAgain(): void
	{
		$rootDir = $this->createBlog();

		$first = $this->runPico($rootDir, 'blog/beta');
		$this->assertCount(4, $this->reads);
		$this->assertGreaterThanOrEqual(4, $this->purifications);
		$this->assertStringContainsString('[blog/alpha:Alpha ]', $first);
		$this->assertStringContainsString('<main>Beta|<p>Beta body</p>', $first);

		$second = $this->runPico($rootDir, 'blog/beta');
		$this->assertSame([], $this->reads);
		$this->assertSame(0, $this->purifications);
		$this->assertSame($first, $second);

		// another page of the same website uses the same entries
		$home = $this->runPico($rootDir, 'index');
		$this->assertSame([], $this->reads);
		$this->assertSame(0, $this->purifications);
		$this->assertStringContainsString('<main>Home|<p>Home</p>', $home);
		$this->assertStringContainsString('[blog/gamma:Gamma]', $home);
	}

	public function testChangedAddedAndRemovedFilesAreNoticed(): void
	{
		$rootDir = $this->createBlog();
		$this->runPico($rootDir, 'index');

		// same size, written within the same second: only the bytes tell the change
		$this->writeFile($rootDir, 'content/blog/beta.md', "---\nTitle: Bxta\nDate: 2026-11-02\n---\nBxta body\n");
		$this->writeFile($rootDir, 'content/blog/delta.md', "---\nTitle: Delta\nDate: 2026-11-04\n---\nDelta body\n");
		unlink($rootDir . '/content/blog/gamma.md');

		$output = $this->runPico($rootDir, 'index');
		$this->assertEqualsCanonicalizing([ 'content/blog/beta.md', 'content/blog/delta.md' ], $this->reads);
		$this->assertStringContainsString('[blog/beta:Bxta]', $output);
		$this->assertStringNotContainsString(':Beta]', $output);
		$this->assertStringContainsString('[blog/delta:Delta]', $output);
		$this->assertStringNotContainsString('blog/gamma', $output);
		$this->assertStringContainsString('[blog/alpha:Alpha ]', $output);

		// the changed page itself
		$output = $this->runPico($rootDir, 'blog/beta');
		$this->assertSame([], $this->reads);
		$this->assertStringContainsString('<main>Bxta|<p>Bxta body</p>', $output);

		// the removed page is gone
		$output = $this->runPico($rootDir, 'blog/gamma');
		$this->assertStringContainsString('<main>Not found|', $output);
		$this->assertStringNotContainsString('Gamma', $output);

		// changed back: the old entry is right again
		$this->writeFile($rootDir, 'content/blog/beta.md', "---\nTitle: Beta\nDate: 2026-11-02\n---\nBeta body\n");
		$output = $this->runPico($rootDir, 'index');
		$this->assertSame([], $this->reads);
		$this->assertStringContainsString('[blog/beta:Beta]', $output);
	}

	public function testWebsitesNeverShareEntries(): void
	{
		$files = [
			'index.md' => "---\nTitle: Home of A\n---\nA\n",
			'post.md' => "---\nTitle: Post of A\n---\nA\n",
		];
		$siteA = $this->createSite($files);
		$siteB = $this->createSite(str_replace('of A', 'of B', $files));

		$outputA = $this->runPico($siteA, 'post', 1);
		$this->assertStringContainsString('[post:Post of A]', $outputA);

		$outputB = $this->runPico($siteB, 'post', 2);
		$this->assertCount(2, $this->reads);
		$this->assertStringContainsString('[post:Post of B]', $outputB);
		$this->assertStringContainsString('<main>Post of B|', $outputB);
		$this->assertStringNotContainsString('of A', $outputB);

		// both are cached, each under its own key
		$this->assertSame($outputA, $this->runPico($siteA, 'post', 1));
		$this->assertSame([], $this->reads);
		$this->assertSame($outputB, $this->runPico($siteB, 'post', 2));
		$this->assertSame([], $this->reads);

		// the same files of the same folder under another website id aren't shared either
		$this->runPico($siteA, 'post', 3);
		$this->assertCount(2, $this->reads);
	}

	public function testVisibilityIsDecidedOnEveryRequest(): void
	{
		$rootDir = $this->createSite([
			'index.md' => "---\nTitle: Home\n---\nHome\n",
			'published.md' => "---\nTitle: Published\nDate: 2026-11-01\n---\nPublished body\n",
			'draft.md' => "---\nTitle: Draft\nDraft: true\n---\nDraft body\n",
			'scheduled.md' => "---\nTitle: Scheduled\nDate: '2026-12-10 09:30'\n---\nScheduled body\n",
			'_hidden.md' => "---\nTitle: Hidden\n---\nHidden body\n",
		]);

		// the owner's preview fills the cache
		$output = $this->runPico($rootDir, 'draft', 1, self::OWNER);
		$this->assertStringContainsString('<main>Draft|<p>Draft body</p>', $output);
		$this->runPico($rootDir, 'missing');

		foreach ([ null, 'bob' ] as $viewer) {
			$output = $this->runPico($rootDir, 'draft', 1, $viewer);
			$this->assertSame([], $this->reads);
			$this->assertStringContainsString('<main>Not found|', $output);
			$this->assertStringNotContainsString('Draft', $output);
			$this->assertStringNotContainsString('Scheduled', $output);
			$this->assertStringContainsString('[published:Published]', $output);

			$output = $this->runPico($rootDir, 'scheduled', 1, $viewer);
			$this->assertStringContainsString('<main>Not found|', $output);
		}

		// the scheduled post is published once its time passed, from the cached meta
		$later = (new \DateTimeImmutable('2026-12-10 09:31:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();
		$output = $this->runPico($rootDir, 'scheduled', 1, null, $later);
		$this->assertSame([], $this->reads);
		$this->assertStringContainsString('<main>Scheduled|<p>Scheduled body</p>', $output);
		$this->assertStringContainsString('[scheduled:Scheduled]', $output);
		$this->assertStringNotContainsString('[draft:', $output);
	}

	public function testAnErrorWhileListingFallsBackToReadingEveryFile(): void
	{
		$rootDir = $this->createBlog();
		$this->runPico($rootDir, 'index');

		// the content folder can't be looked up once: Pico lists and reads the files like without the cache
		$this->contentLookupFailures = 1;
		$cacheData = $this->cacheData;
		$output = $this->runPico($rootDir, 'blog/beta');
		$this->assertSame(0, $this->contentLookupFailures);
		$this->assertStringContainsString('<main>Beta|<p>Beta body</p>', $output);
		$this->assertStringNotContainsString('Not found', $output);
		$this->assertStringContainsString('[blog/alpha:Alpha ]', $output);
		$this->assertStringContainsString('[blog/gamma:Gamma]', $output);
		$this->assertCount(4, $this->reads);
		$this->assertSame($cacheData, $this->cacheData);

		// the next request uses the cache again
		$this->assertSame($output, $this->runPico($rootDir, 'blog/beta'));
		$this->assertSame([], $this->reads);
	}

	public function testAFileChangedAfterListingIsNotStoredUnderTheOldVersion(): void
	{
		$rootDir = $this->createBlog();
		$old = "---\nTitle: Beta\nDate: 2026-11-02\n---\nBeta body\n";
		$new = "---\nTitle: Bxta\nDate: 2026-11-02\n---\nBxta body\n";

		// beta.md is listed with its old bytes, but written again before it is read
		$this->beforeRead = function (string $path) use ($rootDir, $new): void {
			if ($path === 'content/blog/beta.md') {
				$this->writeFile($rootDir, $path, $new);
				$this->beforeRead = null;
			}
		};
		$output = $this->runPico($rootDir, 'index');
		$this->assertStringContainsString('[blog/beta:Bxta]', $output);

		// back to the old bytes: the new bytes mustn't come back from the cache under the old version
		$this->writeFile($rootDir, 'content/blog/beta.md', $old);
		$output = $this->runPico($rootDir, 'index');
		$this->assertSame([ 'content/blog/beta.md' ], $this->reads);
		$this->assertStringContainsString('[blog/beta:Beta]', $output);
		$this->assertStringNotContainsString('Bxta', $output);

		$output = $this->runPico($rootDir, 'blog/beta');
		$this->assertSame([], $this->reads);
		$this->assertStringContainsString('<main>Beta|<p>Beta body</p>', $output);
	}

	public function testStorageThatIsNotLocalUsesEtagMtimeAndSize(): void
	{
		$this->storage = true;
		$rootDir = $this->createBlog();
		$this->storageMeta['content/blog/beta.md'] = [ 'etag' => 'a1', 'mtime' => 1764590400, 'size' => 52 ];

		$first = $this->runPico($rootDir, 'blog/beta');
		$this->assertCount(4, $this->reads);
		$this->assertStringContainsString('[index:Home][blog/alpha:Alpha ][blog/beta:Beta][blog/gamma:Gamma]', $first);
		$this->assertStringContainsString('<main>Beta|<p>Beta body</p>', $first);

		// the files are listed under their paths in the content folder, so the entries are found
		$this->assertSame($first, $this->runPico($rootDir, 'blog/beta'));
		$this->assertSame([], $this->reads);
		$this->assertSame(0, $this->purifications);

		// Nextcloud's file cache doesn't know about the change yet: the cached entry is still used
		$this->writeFile($rootDir, 'content/blog/beta.md', "---\nTitle: Beta 2\nDate: 2026-11-02\n---\nBeta body\n");
		$this->assertSame($first, $this->runPico($rootDir, 'blog/beta'));
		$this->assertSame([], $this->reads);

		// each of a new etag, mtime or size is noticed
		$changes = [
			'etag' => [ 'etag' => 'a2', 'mtime' => 1764590400, 'size' => 52 ],
			'mtime' => [ 'etag' => 'a2', 'mtime' => 1764590401, 'size' => 52 ],
			'size' => [ 'etag' => 'a2', 'mtime' => 1764590401, 'size' => 54 ],
		];
		foreach ($changes as $change => $meta) {
			$title = 'Beta ' . $change;
			$this->writeFile($rootDir, 'content/blog/beta.md', "---\nTitle: $title\nDate: 2026-11-02\n---\nBeta body\n");
			$this->storageMeta['content/blog/beta.md'] = $meta;

			$output = $this->runPico($rootDir, 'index');
			$this->assertSame([ 'content/blog/beta.md' ], $this->reads, $change);
			$this->assertStringContainsString('[blog/beta:' . $title . ']', $output, $change);

			$output = $this->runPico($rootDir, 'blog/beta');
			$this->assertSame([], $this->reads, $change);
			$this->assertStringContainsString('<main>' . $title . '|', $output, $change);
		}
	}

	public function testWithoutAMemoryCacheEveryFileIsReadLikeBefore(): void
	{
		$this->cacheAvailable = false;
		$rootDir = $this->createBlog();

		$first = $this->runPico($rootDir, 'blog/beta');
		$this->assertCount(4, $this->reads);

		$second = $this->runPico($rootDir, 'blog/beta');
		$this->assertCount(4, $this->reads);
		$this->assertGreaterThanOrEqual(4, $this->purifications);
		$this->assertSame($first, $second);
		$this->assertSame([], $this->cacheData);
	}
}

/**
 * Stand-in for Nextcloud's \OC class (aliased to it in ContentCacheTest::setUpServer()) when no server is loaded.
 */
class ContentCacheTestServerStandIn
{
	/** @var ContainerInterface|null */
	public static $server;
}
