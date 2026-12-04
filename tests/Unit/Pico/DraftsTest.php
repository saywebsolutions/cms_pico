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

use OCA\CMSPico\AppInfo\Application;
use OCA\CMSPico\Files\FileInterface;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Model\PicoPage;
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
 * Renders a real website with the default theme through Pico (on a temporary local directory) and
 * checks that drafts and pages dated in the future are published nowhere, but previewable by the owner.
 */
class DraftsTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';
	private const THEME_DIR = __DIR__ . '/../../../appdata/themes/default';
	private const TIMEZONE = 'Europe/Berlin';
	private const OWNER = 'admin';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	/** @var WebsiteRequest|null the website request of the last runPico() */
	private $websiteRequest;

	/** @var string output of the last runPico() */
	private $output = '';

	/** @var int the time the tests run at: 2026-12-05 12:00 in Berlin */
	private $now;

	/** @var int the scheduled post's time: 2026-12-10 09:30 in Berlin */
	private $scheduledTime;

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();

		$this->now = (new \DateTimeImmutable('2026-12-05 12:00:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();
		$this->scheduledTime = (new \DateTimeImmutable('2026-12-10 09:30:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_drafts_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->copyDir(self::THEME_DIR, $this->rootDir . '/themes/default');

		$this->writeFile('content/index.md', "---\nTitle: Home\n---\nHome\n");
		$this->writeFile('content/404.md', "---\nTitle: Not found\n---\nThis page does not exist.\n");
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\nTemplate: blog-index\n---\n");
		$this->writeFile('content/blog/tags.md', "---\nTitle: Tags\nTemplate: blog-tags\n---\n");
		$this->writeFile('content/blog/tags/news.md', "---\nTitle: News\nTemplate: blog-tag\ntag: news\n---\n");
		$this->writeFile('content/blog/search.md', "---\nTitle: Search\nTemplate: search\n---\n");
		$this->writeFile(
			'content/blog/published.md',
			"---\nTitle: Published post\nDate: 2026-11-01\ntags: [news]\n---\nPublished body\n"
		);
		$this->writeFile(
			'content/blog/draft.md',
			"---\nTitle: Draft post\nDate: 2026-11-02\nDraft: true\ntags: [news]\n---\nDraft body\n"
		);
		$this->writeFile(
			'content/blog/scheduled.md',
			"---\nTitle: Scheduled post\nDate: '2026-12-10 09:30'\ntags: [news]\n---\nScheduled body\n"
		);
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

	private function createWebsite(int $type = Website::TYPE_PUBLIC): Website
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnArgument(2);
		$configService = new ConfigService($config, new NullLogger());

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')
			->willReturnCallback(function (string $route, array $parameters) {
				$this->assertSame(Application::APP_NAME . '.Pico.getPage', $route);
				return '/index.php/apps/cms_pico/pico/' . $parameters['site'] . '/' . $parameters['page'];
			});
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(function (string $url) {
				return self::NEXTCLOUD_BASE . $url;
			});

		return new Website(
			['user_id' => self::OWNER, 'name' => 'My Site', 'site' => 'my_site', 'path' => '/my_site/', 'type' => $type],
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
	 * Runs Pico with the default theme for a request of the given page by the given viewer at the given time.
	 */
	private function runPico(string $page, ?string $viewer = null, ?int $now = null, array $config = [], int $type = Website::TYPE_PUBLIC): Pico
	{
		$rootDir = $this->rootDir;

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
		$websiteRequest->method('getWebsite')->willReturn($this->createWebsite($type));
		$this->websiteRequest = $websiteRequest;
		$websiteRequest->method('getPage')->willReturn($page);
		$websiteRequest->method('getViewer')->willReturn($viewer);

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
		$pico->setCurrentTime($now ?? $this->now);
		$pico->setConfig([
			'site_title' => 'My Site',
			'base_url' => self::SITE_URL,
			'rewrite_url' => true,
			'debug' => false,
			'timezone' => self::TIMEZONE,
			'date_format' => '%Y-%m-%d',
			'theme' => 'default',
			'themes_url' => self::NEXTCLOUD_BASE . '/themes/',
			'content_dir' => $this->rootDir . '/content/',
			'content_ext' => '.md',
			'assets_dir' => $this->rootDir . '/assets/',
			'assets_url' => self::SITE_URL . 'assets/',
			'plugins_url' => self::NEXTCLOUD_BASE . '/plugins/',
		] + $config);

		$this->output = $pico->run();
		return $pico;
	}

	/**
	 * Asserts that the last output mentions the published post, but no unpublished one.
	 */
	private function assertOnlyPublishedPosts(string $where): void
	{
		$this->assertStringContainsString('blog/published', $this->output, $where);
		$this->assertStringNotContainsString('blog/draft', $this->output, $where);
		$this->assertStringNotContainsString('Draft post', $this->output, $where);
		$this->assertStringNotContainsString('blog/scheduled', $this->output, $where);
		$this->assertStringNotContainsString('Scheduled post', $this->output, $where);
	}

	private function wrapPage(Pico $pico): PicoPage
	{
		// the app's global class aliases ("Pico" is the type of PicoPage::$pico)
		require_once __DIR__ . '/../../../lib/Pico/bootstrap.php';

		$picoPage = (new \ReflectionClass(PicoPage::class))->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty(PicoPage::class, 'pico');
		$property->setAccessible(true);
		$property->setValue($picoPage, $pico);
		$property = new \ReflectionProperty(PicoPage::class, 'websiteRequest');
		$property->setAccessible(true);
		$property->setValue($picoPage, $this->websiteRequest);
		return $picoPage;
	}

	public function testUnpublishedPostsAreNotInThePageList(): void
	{
		foreach ([ null, 'bob', self::OWNER ] as $viewer) {
			$pico = $this->runPico('blog/published', $viewer);

			$this->assertArrayHasKey('blog/published', $pico->getPages());
			$this->assertArrayNotHasKey('blog/draft', $pico->getPages());
			$this->assertArrayNotHasKey('blog/scheduled', $pico->getPages());
			$siblings = [ $pico->getPreviousPage()['id'] ?? null, $pico->getNextPage()['id'] ?? null ];
			$this->assertNotContains('blog/draft', $siblings);
			$this->assertNotContains('blog/scheduled', $siblings);
			foreach ($pico->getPages() as $page) {
				$this->assertNotContains('blog/draft', [ $page['previous_page']['id'] ?? null, $page['next_page']['id'] ?? null ]);
				$this->assertNotContains('blog/scheduled', [ $page['previous_page']['id'] ?? null, $page['next_page']['id'] ?? null ]);
			}
			$this->assertNull($pico->getPageStatus());
			$this->assertStringNotContainsString('page-status', $this->output);
		}
	}

	public function testUnpublishedPostsAreNotInTheBlogIndex(): void
	{
		foreach ([ null, self::OWNER ] as $viewer) {
			$this->runPico('blog', $viewer);
			$this->assertOnlyPublishedPosts('blog index');
		}
	}

	public function testUnpublishedPostsAreNotOnTagPagesOrCounted(): void
	{
		foreach ([ null, self::OWNER ] as $viewer) {
			$this->runPico('blog/tags/news', $viewer);
			$this->assertOnlyPublishedPosts('tag page');

			$this->runPico('blog/tags', $viewer);
			$this->assertStringContainsString('news&nbsp;(1)', $this->output);
		}
	}

	public function testUnpublishedPostsAreNotInTheSearchData(): void
	{
		foreach ([ null, self::OWNER ] as $viewer) {
			$this->runPico('search.json', $viewer);

			$urls = array_column(json_decode($this->output, true)['posts'], 'url');
			$this->assertSame([ self::SITE_URL . 'blog/published' ], $urls);
			$this->assertStringNotContainsString('blog/draft', $this->output);
			$this->assertStringNotContainsString('blog/scheduled', $this->output);
		}
	}

	public function testUnpublishedPostsAreNotInTheSitemapOrFeed(): void
	{
		$this->runPico('sitemap.xml');
		$this->assertStringContainsString('<loc>' . self::SITE_URL . 'blog/published</loc>', $this->output);
		$this->assertStringNotContainsString('blog/draft', $this->output);
		$this->assertStringNotContainsString('blog/scheduled', $this->output);

		$this->runPico('feed');
		$this->assertStringContainsString(self::SITE_URL . 'blog/published', $this->output);
		$this->assertStringNotContainsString('blog/draft', $this->output);
		$this->assertStringNotContainsString('blog/scheduled', $this->output);
	}

	public function testVisitorsGetNotFoundForUnpublishedPosts(): void
	{
		$this->runPico('blog/missing');
		$missingOutput = $this->output;

		foreach ([ null, 'bob' ] as $viewer) {
			foreach ([ 'draft', 'scheduled' ] as $post) {
				$pico = $this->runPico('blog/' . $post, $viewer);

				$this->assertTrue($pico->is404Content(), $post);
				$this->assertTrue($this->wrapPage($pico)->is404Content(), $post);
				$this->assertNull($pico->getPageStatus(), $post);
				$this->assertStringContainsString('This page does not exist.', $this->output);
				$this->assertStringNotContainsString(ucfirst($post) . ' body', $this->output);
				$this->assertStringNotContainsString(ucfirst($post) . ' post', $this->output);
				$this->assertStringNotContainsString('page-status', $this->output);
				$this->assertSame($missingOutput, str_replace(
					[ 'blog/' . $post, 'blog&#x2F;' . $post ],
					[ 'blog/missing', 'blog&#x2F;missing' ],
					$this->output
				), $post);
			}
		}
	}

	public function testOwnerPreviewsADraftWithANote(): void
	{
		$pico = $this->runPico('blog/draft', self::OWNER);

		$this->assertFalse($pico->is404Content());
		$this->assertSame('blog/draft', $pico->getCurrentPage()['id']);
		$this->assertSame('draft', $pico->getPageStatus()['state']);
		$this->assertStringContainsString('Draft body', $this->output);
		$this->assertStringContainsString('<p class="page-status" role="note">Draft</p>', $this->output);
		$this->assertStringContainsString(
			'<link rel="canonical" href="' . str_replace([ ':', '/' ], [ '&#x3A;', '&#x2F;' ], self::SITE_URL . 'blog/draft') . '">',
			$this->output
		);
	}

	public function testOwnerPreviewsAScheduledPostWithItsTime(): void
	{
		$pico = $this->runPico('blog/scheduled', self::OWNER);

		$this->assertFalse($pico->is404Content());
		$this->assertSame(
			[ 'state' => 'scheduled', 'time' => $this->scheduledTime, 'date_formatted' => '2026-12-10 09:30 CET' ],
			$pico->getPageStatus()
		);
		$this->assertStringContainsString('Scheduled body', $this->output);
		$this->assertStringContainsString(
			'<p class="page-status" role="note">Scheduled for 2026-12-10 09:30 CET</p>',
			$this->output
		);
	}

	public function testAPostWhoseTimeJustPassedIsPublishedEverywhere(): void
	{
		$now = $this->scheduledTime + 1;

		$pico = $this->runPico('blog/scheduled', null, $now);
		$this->assertFalse($pico->is404Content());
		$this->assertNull($pico->getPageStatus());
		$this->assertStringContainsString('Scheduled body', $this->output);
		$this->assertStringNotContainsString('page-status', $this->output);
		$this->assertNull($pico->getNextPublishTime());

		foreach ([ 'blog', 'blog/tags/news', 'search.json', 'sitemap.xml', 'feed' ] as $page) {
			$this->runPico($page, null, $now);
			$this->assertStringContainsString('blog/scheduled', $this->output, $page);
			$this->assertStringNotContainsString('blog/draft', $this->output, $page);
		}

		$this->runPico('blog/tags', null, $now);
		$this->assertStringContainsString('news&nbsp;(2)', $this->output);
	}

	public function testADateWithoutTimeIsPublishedAtTheStartOfThatDayInTheWebsitesTimezone(): void
	{
		$this->writeFile('content/blog/tomorrow.md', "---\nTitle: Tomorrow\nDate: 2026-12-06\n---\nTomorrow body\n");
		$midnight = (new \DateTimeImmutable('2026-12-06 00:00:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();

		$pico = $this->runPico('blog/tomorrow', null, $midnight - 1);
		$this->assertTrue($pico->is404Content());
		$this->assertSame($midnight, $pico->getNextPublishTime());

		$pico = $this->runPico('blog/tomorrow', null, $midnight);
		$this->assertFalse($pico->is404Content());
		$this->assertArrayHasKey('blog/tomorrow', $pico->getPages());
	}

	public function testAnUnquotedDateTimeIsPublishedAtThatMomentInTheWebsitesTimezone(): void
	{
		$this->writeFile('content/blog/morning.md', "---\nTitle: Morning\nDate: 2026-12-06 09:30:00\n---\nMorning body\n");
		$moment = (new \DateTimeImmutable('2026-12-06 09:30:00', new \DateTimeZone(self::TIMEZONE)))->getTimestamp();

		$pico = $this->runPico('blog/morning', null, $moment - 1);
		$this->assertTrue($pico->is404Content());
		$this->assertSame($moment, $pico->getNextPublishTime());

		$pico = $this->runPico('blog/morning', self::OWNER, $moment - 1);
		$this->assertFalse($pico->is404Content());
		$this->assertSame(
			[ 'state' => 'scheduled', 'time' => $moment, 'date_formatted' => '2026-12-06 09:30 CET' ],
			$pico->getPageStatus()
		);

		$pico = $this->runPico('blog/morning', null, $moment);
		$this->assertFalse($pico->is404Content());
		$this->assertArrayHasKey('blog/morning', $pico->getPages());
	}

	public function testNextPublishTimeIsTheEarliestScheduledTimeOnEveryPage(): void
	{
		foreach ([ 'blog', 'blog/scheduled', 'blog/missing', 'sitemap.xml', 'search.json' ] as $page) {
			$pico = $this->runPico($page);
			$this->assertSame($this->scheduledTime, $pico->getNextPublishTime(), $page);
			$this->assertSame($this->scheduledTime, $this->wrapPage($pico)->getNextPublishTime(), $page);
		}

		// drafts are published by an edit, which changes the website's etag; they set no time
		unlink($this->rootDir . '/content/blog/scheduled.md');
		$this->assertNull($this->runPico('blog')->getNextPublishTime());
	}

	/** @var string[] the public pages and documents of the test website */
	private const PUBLIC_PAGES = [ '', 'blog', 'blog/published', 'blog/tags', 'blog/tags/news', 'blog/search', 'feed', 'sitemap.xml', 'robots.txt', 'search.json' ];

	public function testPublicPagesAreHttpCacheableForVisitors(): void
	{
		foreach (self::PUBLIC_PAGES as $page) {
			$pico = $this->runPico($page);
			$this->assertTrue($this->wrapPage($pico)->isHttpCacheable(), $page);
		}
	}

	public function testPagesOfLoggedInViewersAreNeverHttpCacheable(): void
	{
		foreach ([ 'bob', self::OWNER ] as $viewer) {
			foreach ([ '', 'blog/published', 'sitemap.xml' ] as $page) {
				$pico = $this->runPico($page, $viewer);
				$this->assertFalse($this->wrapPage($pico)->isHttpCacheable(), $viewer . ' ' . $page);
			}
		}
	}

	public function testDraftAndScheduledPagesAreNeverHttpCacheable(): void
	{
		foreach ([ 'draft', 'scheduled' ] as $post) {
			// the owner's preview
			$pico = $this->runPico('blog/' . $post, self::OWNER);
			$this->assertNotNull($pico->getPageStatus());
			$this->assertFalse($this->wrapPage($pico)->isHttpCacheable(), $post);

			// a visitor's 404
			$pico = $this->runPico('blog/' . $post);
			$this->assertTrue($pico->is404Content());
			$this->assertFalse($this->wrapPage($pico)->isHttpCacheable(), $post);
		}

		$this->assertFalse($this->wrapPage($this->runPico('blog/missing'))->isHttpCacheable());
	}

	public function testPagesOfAPrivateWebsiteAreNeverHttpCacheable(): void
	{
		foreach ([ '', 'blog/published', 'feed' ] as $page) {
			$pico = $this->runPico($page, null, null, [], Website::TYPE_PRIVATE);
			$this->assertFalse($this->wrapPage($pico)->isHttpCacheable(), $page);
		}
	}

	public function testPageWithAnAccessRuleIsNeverHttpCacheable(): void
	{
		foreach ([ 'public', 'private', 'friends' ] as $access) {
			$this->writeFile('content/members.md', "---\nTitle: Members\naccess: " . $access . "\n---\nMembers only\n");
			$pico = $this->runPico('members');
			$this->assertFalse($this->wrapPage($pico)->isHttpCacheable(), $access);
		}
	}

	public function testPagesHaveNoInlineCodeAndAreTheSameOnEveryRequest(): void
	{
		// ticket #43: no inline script or style, no nonce, so the same page is byte for byte the same every time
		$this->writeFile(
			'content/blog/code.md',
			"---\nTitle: Code post\nDate: 2026-11-03\ntags: [news]\n---\nRun this:\n\n```bash\nls -la\n```\n"
		);
		$config = [ 'comments_url' => 'https://comments.example', 'nextcloud_site' => 'my_site', 'csp_nonce' => '' ];

		foreach ([ '', 'blog', 'blog/tags', 'blog/tags/news', 'blog/search', 'blog/published', 'blog/code', 'blog/missing' ] as $page) {
			$this->runPico($page, null, null, $config);
			$first = $this->output;
			$this->runPico($page, null, null, $config);
			$this->assertSame($first, $this->output, $page);

			$this->assertStringNotContainsString('nonce', $first, $page);
			$this->assertStringNotContainsString('<style', $first, $page);
			preg_match_all('#<script\b([^>]*)>#', $first, $scripts);
			foreach ($scripts[1] as $attributes) {
				if ($attributes === ' type="application/ld+json"') {
					continue;
				}
				$this->assertMatchesRegularExpression('#\ssrc="[^"]+"#', $attributes, $page . ': inline script');
			}
			$this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+=/i', $first, $page . ': inline event handler');
		}

		// what the pages load: the comments, the comment counts and the highlighting
		$this->runPico('blog/code', null, null, $config);
		$this->assertStringContainsString('/themes/default/comments.js"></script>', $this->output);
		$this->assertStringContainsString('/themes/default/code-highlight.js"></script>', $this->output);
		$this->assertStringContainsString('/themes/default/highlight.css">', $this->output);
		$this->runPico('blog', null, null, $config);
		$this->assertStringContainsString('/themes/default/comment-counts.js" data-endpoint=', $this->output);
	}
}
