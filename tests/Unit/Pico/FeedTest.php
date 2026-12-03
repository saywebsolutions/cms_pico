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
use OCA\CMSPico\Pico\FeedBuilder;
use OCA\CMSPico\Pico\PublicPages;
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
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders real websites through Pico (on a temporary local directory) and checks the
 * built-in Atom feed at /feed.
 */
class FeedTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';
	private const ATOM_NS = 'http://www.w3.org/2005/Atom';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	/** @var string output of the last runPico() */
	private $output = '';

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_feed_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->writeFile('themes/mytheme/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('themes/mytheme/index.twig', "<html><head><link rel=\"alternate\" href=\"{{ feed_url }}\"></head>"
			. "<body class=\"theme-layout\">{{ content }}</body></html>\n");

		$this->writeFile('content/index.md', "---\nTitle: Home\n---\nHome\n");
		$this->writeFile('content/about.md', "---\nTitle: About\n---\nAbout\n");
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\n---\nBlog\n");
		$this->writeFile('content/blog/older.md', "---\nTitle: Older\nDate: 2026-10-05\n---\nOlder\n");
		$this->writeFile('content/blog/post.md', "---\nTitle: Post\nDescription: About the post\nDate: 2026-12-01\n---\nPost\n");
		$this->writeFile('content/blog/middle.md', "---\nTitle: Middle\nDate: 2026-11-15 14:30\n---\nMiddle\n");
		$this->writeFile('content/blog/_draft.md', "---\nTitle: Draft\nDate: 2026-12-02\n---\nDraft\n");
		$this->writeFile('content/_drafts/secret.md', "---\nTitle: Secret\nDate: 2026-12-02\n---\nSecret\n");
		$this->writeFile('content/blog/unlisted.md', "---\nTitle: Unlisted\nDate: 2026-12-02\nRobots: noindex\n---\nUnlisted\n");
		$this->writeFile('content/404.md', "---\nTitle: Not found\nDate: 2026-12-02\n---\nNot found\n");
		$this->writeFile('content/blog/404.md', "---\nTitle: Not found\nDate: 2026-12-02\n---\nNot found\n");
		$this->writeFile('content/blog/members.md', "---\nTitle: Members\nDate: 2026-12-02\naccess: staff\n---\nMembers\n");
		$this->writeFile('content/blog/owner.md', "---\nTitle: Owner\nDate: 2026-12-02\naccess: private\n---\nOwner\n");
		$this->writeFile('content/blog/open.md', "---\nTitle: Open\nDate: 2026-09-01\naccess: staff, public\n---\nOpen\n");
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

	private function createWebsite(string $customDomainsValue = ''): Website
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
				$this->assertSame(Application::APP_NAME . '.Pico.getPage', $route);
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
	 * Runs Pico for a request of the given page, with files read from the temporary directory.
	 */
	private function runPico(
		string $page,
		string $customDomainsValue = '',
		array $twigConfig = [],
		array $extraConfig = []
	): Pico {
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

				$this->assertStringStartsWith($rootDir . '/', $absolutePath);
				return [ $folder, $rootDir, substr($absolutePath, strlen($rootDir) + 1) ];
			}
		);

		$websiteRequest = $this->createMock(WebsiteRequest::class);
		$websiteRequest->method('getWebsite')->willReturn($this->createWebsite($customDomainsValue));
		$websiteRequest->method('getPage')->willReturn($page);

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
		$pico->setConfig($extraConfig + [
			'site_title' => 'My Site',
			'base_url' => self::SITE_URL,
			'rewrite_url' => true,
			'debug' => false,
			'timezone' => 'UTC',
			'theme' => 'mytheme',
			'themes_url' => self::NEXTCLOUD_BASE . '/themes/',
			'content_dir' => $this->rootDir . '/content/',
			'content_ext' => '.md',
			'assets_dir' => $this->rootDir . '/assets/',
			'assets_url' => self::SITE_URL . 'assets/',
			'plugins_url' => self::NEXTCLOUD_BASE . '/plugins/',
			'twig_config' => $twigConfig,
		]);

		$this->output = $pico->run();
		return $pico;
	}

	/**
	 * Parses an Atom feed; returns its head and its entries (in document order).
	 *
	 * @return array{0: array<string, string>, 1: array<int, array<string, string|null>>}
	 */
	private function parseFeed(string $xml): array
	{
		$document = new \DOMDocument();
		$this->assertTrue($document->loadXML($xml), 'the feed is well-formed XML');

		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('a', self::ATOM_NS);

		$root = $document->documentElement;
		$this->assertSame('feed', $root->localName);
		$this->assertSame(self::ATOM_NS, $root->namespaceURI);

		$value = function (string $query, \DOMNode $context) use ($xpath): ?string {
			$nodes = $xpath->query($query, $context);
			$this->assertLessThanOrEqual(1, $nodes->length, $query);
			return $nodes->length ? $nodes->item(0)->textContent : null;
		};

		$head = [
			'title' => $value('a:title', $root),
			'id' => $value('a:id', $root),
			'self' => $value('a:link[@rel="self"]/@href', $root),
			'alternate' => $value('a:link[@rel="alternate"]/@href', $root),
			'updated' => $value('a:updated', $root),
			'author' => $value('a:author/a:name', $root),
		];

		$entries = [];
		foreach ($xpath->query('a:entry', $root) as $entry) {
			$entries[] = [
				'title' => $value('a:title', $entry),
				'link' => $value('a:link[@rel="alternate"]/@href', $entry),
				'id' => $value('a:id', $entry),
				'updated' => $value('a:updated', $entry),
				'summary' => $value('a:summary[@type="text"]', $entry),
			];
		}

		return [ $head, $entries ];
	}

	public function testFeedIsAtomWithDatedPostsNewestFirst(): void
	{
		$pico = $this->runPico('feed');

		$this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>' . "\n", $this->output);
		$this->assertFalse($pico->is404Content());
		$this->assertSame('feed', $pico->getBuiltinDocument());
		$this->assertSame('application/atom+xml; charset=utf-8', $pico->getResponseContentType());
		$this->assertStringNotContainsString('theme-layout', $this->output);

		[ $head, $entries ] = $this->parseFeed($this->output);

		$this->assertSame([
			'title' => 'My Site',
			'id' => self::SITE_URL . 'feed',
			'self' => self::SITE_URL . 'feed',
			'alternate' => self::SITE_URL,
			'updated' => '2026-12-01T00:00:00+00:00',
			'author' => 'My Site',
		], $head);

		$this->assertSame([
			[
				'title' => 'Post',
				'link' => self::SITE_URL . 'blog/post',
				'id' => self::SITE_URL . 'blog/post',
				'updated' => '2026-12-01T00:00:00+00:00',
				'summary' => 'About the post',
			],
			[
				'title' => 'Middle',
				'link' => self::SITE_URL . 'blog/middle',
				'id' => self::SITE_URL . 'blog/middle',
				'updated' => '2026-11-15T14:30:00+00:00',
				'summary' => null,
			],
			[
				'title' => 'Older',
				'link' => self::SITE_URL . 'blog/older',
				'id' => self::SITE_URL . 'blog/older',
				'updated' => '2026-10-05T00:00:00+00:00',
				'summary' => null,
			],
			[
				'title' => 'Open',
				'link' => self::SITE_URL . 'blog/open',
				'id' => self::SITE_URL . 'blog/open',
				'updated' => '2026-09-01T00:00:00+00:00',
				'summary' => null,
			],
		], $entries);

		$this->assertStringNotContainsString('<summary type="text"></summary>', $this->output);
	}

	public function testFeedLeavesOutWhatTheSitemapLeavesOutAndUndatedPages(): void
	{
		$this->runPico('feed');

		foreach ([ '_draft', '_drafts', 'unlisted', '404', 'members', 'owner', 'about', 'blog<', 'sitemap.xml', 'robots.txt' ] as $page) {
			$this->assertStringNotContainsString('/my_site/' . $page, $this->output);
			$this->assertStringNotContainsString('/my_site/blog/' . $page, $this->output);
		}
		$this->assertStringNotContainsString('<id>' . self::SITE_URL . 'blog</id>', $this->output);
		$this->assertSame(4, substr_count($this->output, '<entry>'));
	}

	public function testFeedUsesCustomDomainUrls(): void
	{
		$this->runPico('feed', '{"example.com": "my_site"}');

		[ $head, $entries ] = $this->parseFeed($this->output);
		$this->assertSame('https://example.com/feed', $head['id']);
		$this->assertSame('https://example.com/feed', $head['self']);
		$this->assertSame('https://example.com/', $head['alternate']);
		$this->assertSame([
			'https://example.com/blog/post',
			'https://example.com/blog/middle',
			'https://example.com/blog/older',
			'https://example.com/blog/open',
		], array_column($entries, 'id'));
		$this->assertSame(array_column($entries, 'id'), array_column($entries, 'link'));
	}

	public function testFeedFollowsTheContent(): void
	{
		$this->writeFile('content/blog/newest.md', "---\nTitle: Newest\nDate: 2026-12-03\n---\nNewest\n");
		unlink($this->rootDir . '/content/blog/older.md');

		$this->runPico('feed');
		[ $head, $entries ] = $this->parseFeed($this->output);

		$this->assertSame(self::SITE_URL . 'blog/newest', $entries[0]['id']);
		$this->assertSame('2026-12-03T00:00:00+00:00', $head['updated']);
		$this->assertNotContains(self::SITE_URL . 'blog/older', array_column($entries, 'id'));
	}

	public function testHostileFrontMatterKeepsTheFeedWellFormed(): void
	{
		// Pico purifies meta values to HTML; the feed carries them as plain text, escaped once
		$hostile = 'Tom & Jerry <b>"x"</b> \'y\' > z <script>alert(1)</script>';
		$this->writeFile(
			'content/blog/hostile.md',
			"---\nTitle: '" . str_replace("'", "''", $hostile) . "'\n"
			. "Description: 'A & B < C > \"D\"'\nDate: 2026-12-02\n---\nHostile\n"
		);

		foreach ([ [], [ 'autoescape' => false ] ] as $twigConfig) {
			$this->runPico('feed', '', $twigConfig, [ 'site_title' => 'Me & <you>', 'author' => 'A "quoted" & <author>' ]);

			[ $head, $entries ] = $this->parseFeed($this->output);
			$this->assertSame('Me & <you>', $head['title']);
			$this->assertSame('A "quoted" & <author>', $head['author']);
			$this->assertSame('Tom & Jerry "x" \'y\' > z', $entries[0]['title']);
			$this->assertSame('A & B < C > "D"', $entries[0]['summary']);
			$this->assertStringNotContainsString('<script>', $this->output);
			$this->assertStringNotContainsString('&amp;amp;', $this->output);
		}
	}

	public function testConfiguredAuthorNamesTheFeed(): void
	{
		$this->runPico('feed', '', [], [ 'author' => 'Jane Doe' ]);
		$this->assertSame('Jane Doe', $this->parseFeed($this->output)[0]['author']);

		$this->runPico('feed', '', [], [ 'author' => '  ' ]);
		$this->assertSame('My Site', $this->parseFeed($this->output)[0]['author']);
	}

	public function testFeedWithoutPostsIsStillValid(): void
	{
		foreach (glob($this->rootDir . '/content/blog/*.md') as $file) {
			unlink($file);
		}

		$before = time();
		$this->runPico('feed');
		[ $head, $entries ] = $this->parseFeed($this->output);

		$this->assertSame([], $entries);
		$updated = strtotime((string) $head['updated']);
		$this->assertGreaterThanOrEqual($before, $updated);
		$this->assertLessThanOrEqual(time(), $updated);
	}

	public function testOwnersFeedPageTakesPriority(): void
	{
		$this->writeFile('content/feed.md', "---\nTitle: My feed\n---\nOwn feed\n");

		$pico = $this->runPico('feed');
		$this->assertStringContainsString('theme-layout', $this->output);
		$this->assertStringContainsString('Own feed', $this->output);
		$this->assertNull($pico->getBuiltinDocument());
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());
	}

	public function testEveryPageGetsTheFeedUrl(): void
	{
		$this->runPico('about');
		$this->assertStringContainsString('<link rel="alternate" href="' . self::SITE_URL . 'feed">', $this->output);

		$this->runPico('about', '{"example.com": "my_site"}');
		$this->assertStringContainsString('<link rel="alternate" href="https://example.com/feed">', $this->output);
	}

	public function testBlogFeedPathStaysNotFound(): void
	{
		$pico = $this->runPico('blog/feed');
		$this->assertTrue($pico->is404Content());
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());
	}

	public function testPicoPageReportsTheAtomContentType(): void
	{
		// the app's global class aliases ("Pico" is the type of PicoPage::$pico)
		require_once __DIR__ . '/../../../lib/Pico/bootstrap.php';

		$pico = $this->runPico('feed');

		$picoPage = (new \ReflectionClass(PicoPage::class))->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty(PicoPage::class, 'pico');
		$property->setAccessible(true);
		$property->setValue($picoPage, $pico);

		$this->assertSame('application/atom+xml; charset=utf-8', $picoPage->getContentType());
	}

	public function testBuilderKeepsTheTwentyNewestPostsWithStableOrder(): void
	{
		date_default_timezone_set('UTC');
		$builder = new FeedBuilder($this->createWebsite('{"example.com": "my_site"}'));

		$pages = [];
		for ($i = 1; $i <= 25; $i++) {
			$id = sprintf('blog/p%02d', $i);
			$pages[$id] = [ 'id' => $id, 'title' => 'P' . $i, 'time' => gmmktime(12, 0, 0, 1, $i, 2026), 'meta' => [] ];
		}
		// same date as p25: ties go by ID
		$pages['blog/a-tie'] = [ 'id' => 'blog/a-tie', 'title' => 'Tie', 'time' => gmmktime(12, 0, 0, 1, 25, 2026), 'meta' => [] ];
		$pages['blog/undated'] = [ 'id' => 'blog/undated', 'title' => 'U', 'time' => '', 'meta' => [] ];
		$pages['blog/zero'] = [ 'id' => 'blog/zero', 'title' => 'Z', 'time' => 0, 'meta' => [] ];
		$pages['feed'] = [ 'id' => 'feed', 'title' => 'Feed', 'time' => gmmktime(0, 0, 0, 2, 1, 2026), 'meta' => [] ];

		$entries = $builder->getEntries($pages);

		$this->assertCount(FeedBuilder::MAX_ENTRIES, $entries);
		$this->assertSame(20, FeedBuilder::MAX_ENTRIES);
		$this->assertSame('https://example.com/blog/a-tie', $entries[0]['url']);
		$this->assertSame('https://example.com/blog/p25', $entries[1]['url']);
		$this->assertSame('https://example.com/blog/p07', $entries[19]['url']);
		$this->assertSame('2026-01-25T12:00:00+00:00', $entries[0]['updated']);
		$this->assertNull($entries[0]['summary']);
	}

	public function testBuilderUsesTheSharedRule(): void
	{
		$pages = [
			'a' => [ 'id' => 'a', 'meta' => [] ],
			'x/_y' => [ 'id' => 'x/_y', 'meta' => [] ],
			'n' => [ 'id' => 'n', 'meta' => [ 'robots' => 'NOINDEX' ] ],
			'x/404' => [ 'id' => 'x/404', 'meta' => [] ],
			's' => [ 'id' => 's', 'meta' => [ 'access' => 'staff' ] ],
			'o' => [ 'id' => 'o', 'meta' => [ 'access' => [ 'staff', 'public' ] ] ],
		];

		$listed = [];
		foreach ($pages as $id => $page) {
			if (PublicPages::isListed($id, $page)) {
				$listed[] = $id;
			}
		}
		$this->assertSame([ 'a', 'o' ], $listed);

		foreach (array_keys(PublicPages::BUILTIN_DOCUMENTS) as $id) {
			$this->assertFalse(PublicPages::isListed($id, [ 'meta' => [] ]), $id);
		}
		$this->assertSame(
			[ '@cms_pico/feed.xml.twig', 'application/atom+xml; charset=utf-8' ],
			PublicPages::BUILTIN_DOCUMENTS['feed']
		);
	}

	public function testFeedTemplateEscapesUnderAnyTheme(): void
	{
		$loader = new FilesystemLoader();
		$loader->addPath(__DIR__ . '/../../../templates/pico', 'cms_pico');
		$twig = new Environment($loader, [ 'autoescape' => false ]);

		$url = 'https://example.com/?a=1&b=<2>';
		$xml = $twig->render('@cms_pico/feed.xml.twig', [
			'feed' => [
				'title' => 'A & <B>',
				'url' => $url,
				'home_url' => $url,
				'updated' => '2026-12-03T00:00:00+00:00',
				'author' => '"me"',
				'entries' => [
					[ 'title' => '<i>x</i> & y', 'url' => $url, 'updated' => '2026-12-03T00:00:00+00:00', 'summary' => '"q" <&>' ],
				],
			],
		]);

		[ $head, $entries ] = $this->parseFeed($xml);
		$this->assertSame('A & <B>', $head['title']);
		$this->assertSame($url, $head['self']);
		$this->assertSame('"me"', $head['author']);
		$this->assertSame('<i>x</i> & y', $entries[0]['title']);
		$this->assertSame($url, $entries[0]['link']);
		$this->assertSame('"q" <&>', $entries[0]['summary']);
	}
}
