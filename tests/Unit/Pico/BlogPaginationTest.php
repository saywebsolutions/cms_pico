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
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteRequest;
use OCA\CMSPico\Pico;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\PicoService;
use OCA\CMSPico\Service\ThemesService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Renders the blog index of a real website with the default theme through Pico (on a temporary local directory)
 * and checks its pages: blog, blog/page/2, …, their links, canonical URLs and the 404s of pages that don't exist.
 */
class BlogPaginationTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';
	private const DOMAIN_URL = 'https://example.com/';
	private const THEME_DIR = __DIR__ . '/../../../appdata/themes/default';
	private const TIMEZONE = 'Europe/Berlin';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	/** @var string output of the last runPico() */
	private $output = '';

	/** @var int the time the tests run at: 2026-12-05 12:00 in Berlin */
	private $now;

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();
		$this->now = (new \DateTimeImmutable('2026-12-05 12:00:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_pagination_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->copyDir(self::THEME_DIR, $this->rootDir . '/themes/default');

		$this->writeFile('content/index.md', "---\nTitle: Home\n---\nHome\n");
		$this->writeFile('content/404.md', "---\nTitle: Not found\n---\nThis page does not exist.\n");
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\nTemplate: blog-index\n---\n");
		$this->writeFile('content/blog/tags.md', "---\nTitle: Tags\nTemplate: blog-tags\n---\n");
		$this->writeFile('content/blog/search.md', "---\nTitle: Search\nTemplate: search\n---\n");
		$this->writeFile('content/blog/undated.md', "---\nTitle: Undated page\n---\nUndated\n");
		$this->writeFile('content/blog/draft.md', "---\nTitle: Draft post\nDate: 2026-11-30\nDraft: true\n---\nDraft\n");
		$this->writeFile('content/blog/scheduled.md', "---\nTitle: Scheduled post\nDate: 2026-12-24\n---\nScheduled\n");
	}

	protected function tearDown(): void
	{
		$this->removeDir($this->rootDir);
		date_default_timezone_set($this->timezone);
	}

	private function writeFile(string $path, string $content): void
	{
		$file = $this->rootDir . '/' . $path;
		if (!is_dir(dirname($file))) {
			mkdir(dirname($file), 0777, true);
		}
		file_put_contents($file, $content);
	}

	/**
	 * Writes the posts post-01 (oldest) to post-<count> (newest), one a day from 2026-01-01.
	 */
	private function writePosts(int $count): void
	{
		$date = new \DateTimeImmutable('2026-01-01');
		for ($i = 1; $i <= $count; $i++) {
			$number = sprintf('%02d', $i);
			$this->writeFile(
				'content/blog/post-' . $number . '.md',
				"---\nTitle: Post " . $number . "\nDate: " . $date->modify('+' . ($i - 1) . ' days')->format('Y-m-d') . "\n---\nBody\n"
			);
		}
	}

	private function copyDir(string $source, string $target): void
	{
		mkdir($target, 0777, true);
		foreach (scandir($source) as $name) {
			if (($name === '.') || ($name === '..')) {
				continue;
			}
			is_dir($source . '/' . $name)
				? $this->copyDir($source . '/' . $name, $target . '/' . $name)
				: copy($source . '/' . $name, $target . '/' . $name);
		}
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

	private function createWebsite(string $customDomainsValue): Website
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')
			->willReturnCallback(function (string $app, string $key, string $default) use ($customDomainsValue) {
				return ($key === ConfigService::CUSTOM_DOMAINS) ? $customDomainsValue : $default;
			});
		$configService = new ConfigService($config, new NullLogger());

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')
			->willReturnCallback(function (string $route, array $parameters) {
				return '/index.php/apps/cms_pico/pico/' . $parameters['site'] . '/' . $parameters['page'];
			});
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(function (string $url) {
				return self::NEXTCLOUD_BASE . $url;
			});

		return new Website(
			['user_id' => 'admin', 'name' => 'My Site', 'site' => 'my_site', 'path' => '/my_site/'],
			$config,
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$urlGenerator,
			$configService,
			$this->createMock(ThemesService::class),
			$this->createMock(MiscService::class)
		);
	}

	/**
	 * Runs Pico with the default theme for an anonymous request of the given page, through the app's own route
	 * or (with $customDomain) through the custom domain's proxy route.
	 */
	private function runPico(string $page, bool $customDomain = false): Pico
	{
		$rootDir = $this->rootDir;
		$baseUrl = $customDomain ? self::DOMAIN_URL : self::SITE_URL;

		$picoService = $this->createMock(PicoService::class);
		$picoService->method('getRelativePath')->willReturnCallback(
			function (Website $website, string $absolutePath) use ($rootDir): array {
				$folder = $this->createMock(FolderInterface::class);
				$folder->method('isLocal')->willReturn(true);
				$folder->method('getFile')->willReturnCallback(function (string $path) use ($rootDir) {
					$file = $this->createMock(FileInterface::class);
					$file->method('getContent')->willReturn((string) file_get_contents($rootDir . '/' . $path));
					return $file;
				});

				return [ $folder, $rootDir, substr($absolutePath, strlen($rootDir) + 1) ];
			}
		);

		$websiteRequest = $this->createMock(WebsiteRequest::class);
		$websiteRequest->method('getWebsite')
			->willReturn($this->createWebsite($customDomain ? '{"example.com": "my_site"}' : ''));
		$websiteRequest->method('getPage')->willReturn($page);
		$websiteRequest->method('getViewer')->willReturn(null);

		$pico = new Pico(
			$this->rootDir,
			$this->rootDir . '/config/',
			$this->rootDir . '/plugins/',
			$this->rootDir . '/themes/',
			false,
			$picoService
		);

		$pico->setRequestUrl($page);
		$pico->setNextcloudWebsite($websiteRequest);
		$pico->setCurrentTime($this->now);
		$pico->setConfig([
			'site_title' => 'My Site',
			'base_url' => $baseUrl,
			'rewrite_url' => true,
			'debug' => false,
			'timezone' => self::TIMEZONE,
			'date_format' => '%Y-%m-%d',
			'theme' => 'default',
			'themes_url' => self::NEXTCLOUD_BASE . '/themes/',
			'content_dir' => $this->rootDir . '/content/',
			'content_ext' => '.md',
			'assets_dir' => $this->rootDir . '/assets/',
			'assets_url' => $baseUrl . 'assets/',
			'plugins_url' => self::NEXTCLOUD_BASE . '/plugins/',
		]);

		$this->output = $pico->run();
		return $pico;
	}

	/**
	 * Returns the numbers of the posts the last output lists, in order.
	 *
	 * @return string[]
	 */
	private function listedPosts(): array
	{
		$this->assertSame(1, preg_match('#<section class="blog-posts">(.*?)</section>#s', $this->output, $section));
		preg_match_all('#<h2><a href="[^"]*/blog/post-(\d\d)">Post \1</a></h2>#', $section[1], $matches);
		return $matches[1];
	}

	/**
	 * @return string[] the numbers from $from down to $to, as post numbers
	 */
	private function postRange(int $from, int $to): array
	{
		return array_map(function (int $i): string {
			return sprintf('%02d', $i);
		}, range($from, $to));
	}

	/**
	 * Returns the pagination nav of the last output, or null.
	 */
	private function paginationNav(): ?string
	{
		return preg_match('#<nav class="pagination"[^>]*>.*?</nav>#s', $this->output, $matches) ? $matches[0] : null;
	}

	private function canonicalLink(string $url): string
	{
		return '<link rel="canonical" href="' . str_replace([ ':', '/' ], [ '&#x3A;', '&#x2F;' ], $url) . '">';
	}

	public function testFirstPageListsTheNewestPostsAndLinksToOlderPostsOnly(): void
	{
		$this->writePosts(45);
		$pico = $this->runPico('blog');

		$this->assertFalse($pico->is404Content());
		$this->assertNull($pico->getBlogPage());
		$this->assertSame($this->postRange(45, 26), $this->listedPosts());

		$nav = $this->paginationNav();
		$this->assertNotNull($nav);
		$this->assertStringContainsString('<nav class="pagination" aria-label="Blog&#x20;pages">', $nav);
		$this->assertStringNotContainsString('Newer posts', $nav);
		$this->assertStringNotContainsString('rel="prev"', $nav);
		$this->assertStringContainsString('<span class="pagination-position">Page 1 of 3</span>', $nav);
		$this->assertStringContainsString(
			'<a class="pagination-older" href="' . self::SITE_URL . 'blog/page/2" rel="next">Older posts</a>',
			$nav
		);
		$this->assertSame(1, substr_count($this->output, 'class="pagination"'));
		$this->assertStringContainsString($this->canonicalLink(self::SITE_URL . 'blog'), $this->output);
	}

	public function testSecondPageListsTheNextPostsAndLinksBothWays(): void
	{
		$this->writePosts(45);
		$pico = $this->runPico('blog/page/2');

		$this->assertFalse($pico->is404Content());
		$this->assertSame(2, $pico->getBlogPage());
		$this->assertSame('blog/index', $pico->getCurrentPage()['id']);
		$this->assertSame($this->postRange(25, 6), $this->listedPosts());
		$this->assertStringContainsString('<h1>Blog</h1>', $this->output);
		foreach ($pico->getPages() as $id => $page) {
			$this->assertIsArray($page, 'the page list stays intact: ' . $id);
		}
		$this->assertStringNotContainsString('This page does not exist.', $this->output);

		$nav = (string) $this->paginationNav();
		$this->assertStringContainsString(
			'<a class="pagination-newer" href="' . self::SITE_URL . 'blog" rel="prev">Newer posts</a>',
			$nav
		);
		$this->assertStringContainsString('<span class="pagination-position">Page 2 of 3</span>', $nav);
		$this->assertStringContainsString(
			'<a class="pagination-older" href="' . self::SITE_URL . 'blog/page/3" rel="next">Older posts</a>',
			$nav
		);
		$this->assertStringContainsString($this->canonicalLink(self::SITE_URL . 'blog/page/2'), $this->output);
		$this->assertSame(1, substr_count($this->output, 'rel="canonical"'));
	}

	public function testLastPageListsTheRestAndLinksToNewerPostsOnly(): void
	{
		$this->writePosts(45);
		$pico = $this->runPico('blog/page/3');

		$this->assertFalse($pico->is404Content());
		$this->assertSame(3, $pico->getBlogPage());
		$this->assertSame($this->postRange(5, 1), $this->listedPosts());

		$nav = (string) $this->paginationNav();
		$this->assertStringContainsString(
			'<a class="pagination-newer" href="' . self::SITE_URL . 'blog/page/2" rel="prev">Newer posts</a>',
			$nav
		);
		$this->assertStringContainsString('<span class="pagination-position">Page 3 of 3</span>', $nav);
		$this->assertStringNotContainsString('Older posts', $nav);
		$this->assertStringNotContainsString('rel="next"', $nav);
		$this->assertStringContainsString($this->canonicalLink(self::SITE_URL . 'blog/page/3'), $this->output);
	}

	public function testDraftsScheduledAndUndatedPagesAreNotListedOnAnyPage(): void
	{
		$this->writePosts(45);
		foreach ([ 'blog', 'blog/page/2', 'blog/page/3' ] as $page) {
			$this->runPico($page);
			foreach ([ 'Draft post', 'Scheduled post', 'Undated page' ] as $title) {
				$this->assertStringNotContainsString($title, $this->output, $page);
			}
		}

		// they don't count either: 45 posts are three pages, not four
		$this->assertTrue($this->runPico('blog/page/4')->is404Content());
	}

	public function testTwentyPostsHaveNoPaginationMarkup(): void
	{
		$this->writePosts(20);
		$this->runPico('blog');

		$this->assertSame($this->postRange(20, 1), $this->listedPosts());
		$this->assertStringNotContainsString('pagination', $this->output);
		$this->assertStringNotContainsString('Older posts', $this->output);
		$this->assertStringNotContainsString('Page 1 of', $this->output);

		$this->assertTrue($this->runPico('blog/page/2')->is404Content());
	}

	public function testTwentyOnePostsMakeTwoPages(): void
	{
		$this->writePosts(21);

		$this->runPico('blog');
		$this->assertSame($this->postRange(21, 2), $this->listedPosts());
		$this->assertStringContainsString('Page 1 of 2', (string) $this->paginationNav());

		$this->runPico('blog/page/2');
		$this->assertSame([ '01' ], $this->listedPosts());
		$this->assertStringContainsString('Page 2 of 2', (string) $this->paginationNav());
		$this->assertStringNotContainsString('Older posts', (string) $this->paginationNav());
	}

	public function testPagesThatDoNotExistAreTheNormal404Page(): void
	{
		$this->writePosts(45);
		$this->runPico('blog/missing');
		$missingOutput = $this->output;

		foreach ([ 'blog/page/0', 'blog/page/1', 'blog/page/4', 'blog/page/999', 'blog/page/abc', 'blog/page/02',
			'blog/page/-2', 'blog/page/2x', 'blog/page/2/3', 'blog/page' ] as $page
		) {
			$pico = $this->runPico($page);

			$this->assertTrue($pico->is404Content(), $page);
			$this->assertNull($pico->getBlogPage(), $page);
			$this->assertStringContainsString('This page does not exist.', $this->output, $page);
			$this->assertStringNotContainsString('blog-posts', $this->output, $page);
			$this->assertStringNotContainsString('pagination', $this->output, $page);
			$this->assertSame($missingOutput, str_replace(
				[ $page, str_replace('/', '&#x2F;', $page) ],
				[ 'blog/missing', 'blog&#x2F;missing' ],
				$this->output
			), $page);
		}
	}

	public function testOnlyTheBlogIndexIsPaginated(): void
	{
		$this->writePosts(45);

		// without the blog-index template the blog has no pages
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\n---\nBlog\n");
		$this->assertTrue($this->runPico('blog/page/2')->is404Content());

		// without a blog index neither
		unlink($this->rootDir . '/content/blog/index.md');
		$this->assertTrue($this->runPico('blog/page/2')->is404Content());
	}

	public function testARealContentFileTakesPrecedence(): void
	{
		$this->writePosts(45);
		$this->writeFile('content/blog/page/2.md', "---\nTitle: A real page\n---\nReal body\n");

		$pico = $this->runPico('blog/page/2');

		$this->assertFalse($pico->is404Content());
		$this->assertNull($pico->getBlogPage());
		$this->assertSame('blog/page/2', $pico->getCurrentPage()['id']);
		$this->assertStringContainsString('Real body', $this->output);
		$this->assertStringNotContainsString('blog-posts', $this->output);
	}

	public function testPagesBehindACustomDomain(): void
	{
		$this->writePosts(45);

		$this->runPico('blog/page/2', true);
		$this->assertSame($this->postRange(25, 6), $this->listedPosts());
		$this->assertStringContainsString($this->canonicalLink(self::DOMAIN_URL . 'blog/page/2'), $this->output);
		$nav = (string) $this->paginationNav();
		$this->assertStringContainsString('href="' . self::DOMAIN_URL . 'blog" rel="prev"', $nav);
		$this->assertStringContainsString('href="' . self::DOMAIN_URL . 'blog/page/3" rel="next"', $nav);

		$this->runPico('blog', true);
		$this->assertStringContainsString($this->canonicalLink(self::DOMAIN_URL . 'blog'), $this->output);
		$this->assertStringContainsString('href="' . self::DOMAIN_URL . 'blog/page/2" rel="next"', (string) $this->paginationNav());
	}

	public function testSitemapListsTheBlogIndexOnceAndNoPagesOfIt(): void
	{
		$this->writePosts(45);
		$this->runPico('sitemap.xml');

		$this->assertSame(1, substr_count($this->output, '<loc>' . self::SITE_URL . 'blog</loc>'));
		$this->assertStringNotContainsString('blog/page', $this->output);
	}
}
