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
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteRequest;
use OCA\CMSPico\Pico;
use OCA\CMSPico\Pico\PublicPages;
use OCA\CMSPico\Pico\SearchBuilder;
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
 * Renders real websites through Pico (on a temporary local directory) and checks the
 * built-in search document at /search.json, and the SearchBuilder behind it.
 */
class SearchTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	/** @var string output of the last runPico() */
	private $output = '';

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();
		unset($_GET['q']);

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_search_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->writeFile('themes/mytheme/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('themes/mytheme/index.twig', "<html><body class=\"theme-layout\">{{ content }}</body></html>\n");

		$filler = str_repeat('Some words that are about nothing in particular. ', 6);

		$this->writeFile('content/index.md', "---\nTitle: Home\n---\nHome with certbot\n");
		$this->writeFile('content/about.md', "---\nTitle: About certbot\nDate: 2026-11-01\n---\nAbout certbot\n");
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\n---\nBlog certbot\n");
		$this->writeFile(
			'content/blog/certificates.md',
			"---\nTitle: Renewing certificates\nDescription: Keep TLS & HTTPS working\nDate: 2026-11-01\n"
			. "tags: [tls, letsencrypt]\n---\n" . $filler . "\n\nRun **certbot** renew from cron, then reload Apache.\n\n" . $filler . "\n"
		);
		$this->writeFile('content/blog/backups.md', "---\nTitle: Backups\nDate: 2026-10-01\n---\nCopy everything with `rsync -a`.\n");
	}

	protected function tearDown(): void
	{
		unset($_GET['q']);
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
			'base_url' => ($customDomainsValue !== '') ? '/' : self::SITE_URL,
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
	 * Requests search.json and returns the decoded document.
	 */
	private function document(string $customDomainsValue = '', array $twigConfig = []): array
	{
		$pico = $this->runPico('search.json', $customDomainsValue, $twigConfig);
		$this->assertSame('search.json', $pico->getBuiltinDocument());
		$this->assertSame('application/json; charset=utf-8', $pico->getResponseContentType());

		$data = json_decode($this->output, true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($data);
		return $data;
	}

	/** @return array<string, array> the posts of a document by title */
	private static function byTitle(array $data): array
	{
		return array_column($data['posts'], null, 'title');
	}

	/* search.json through Pico */

	public function testDocumentHoldsEveryListedPostWithItsPlainText(): void
	{
		$data = $this->document();

		$this->assertSame([ 'posts' ], array_keys($data));
		$this->assertSame([ 'Renewing certificates', 'Backups' ], array_column($data['posts'], 'title'), 'newest first');

		$post = $data['posts'][0];
		$this->assertSame([ 'title', 'url', 'date', 'date_formatted', 'description', 'tags', 'text' ], array_keys($post));
		$this->assertSame(self::SITE_URL . 'blog/certificates', $post['url']);
		$this->assertSame('2026-11-01', $post['date']);
		$this->assertSame('Keep TLS & HTTPS working', $post['description']);
		$this->assertSame([ 'tls', 'letsencrypt' ], $post['tags']);

		// the whole body as plain text: no Markdown, no front matter, blanks collapsed
		$this->assertStringContainsString('Run certbot renew from cron, then reload Apache.', $post['text']);
		$this->assertStringStartsWith('Some words that are about nothing in particular.', $post['text']);
		$this->assertStringEndsWith('nothing in particular.', $post['text']);
		$this->assertStringNotContainsString('**', $post['text']);
		$this->assertStringNotContainsString('Title:', $post['text']);
		$this->assertStringNotContainsString('  ', $post['text']);
		$this->assertStringNotContainsString("\n", $post['text']);
	}

	public function testInlineCodeIsPlainText(): void
	{
		$this->assertSame('Copy everything with rsync -a .', self::byTitle($this->document())['Backups']['text']);
	}

	public function testDocumentTakesNoQuery(): void
	{
		$this->document();
		$without = $this->output;

		foreach ([ 'certbot', 'nothing at all', [ 'x' ] ] as $query) {
			$_GET['q'] = $query;
			$this->document();
			$this->assertSame($without, $this->output);
		}
	}

	public function testOnlyListedPostsAreInTheDocument(): void
	{
		$post = static function (string $title, string $extra = ''): string {
			return "---\nTitle: " . $title . "\nDate: 2026-11-10\n" . $extra . "---\nThe word unicorn is here.\n";
		};
		$this->writeFile('content/blog/listed.md', $post('Listed'));
		$this->writeFile('content/blog/draft.md', $post('Draft', "Draft: true\n"));
		$this->writeFile('content/blog/scheduled.md', "---\nTitle: Scheduled\nDate: 2099-01-01\n---\nThe word unicorn.\n");
		$this->writeFile('content/blog/_hidden.md', $post('Underscore'));
		$this->writeFile('content/blog/_drafts/secret.md', $post('Underscore folder'));
		$this->writeFile('content/blog/noindex.md', $post('Noindex', "Robots: noindex\n"));
		$this->writeFile('content/blog/404.md', $post('Not found'));
		$this->writeFile('content/blog/members.md', $post('Members', "access: staff\n"));
		$this->writeFile('content/blog/private.md', $post('Private', "access: private\n"));
		$this->writeFile('content/blog/open.md', $post('Open', "access: staff, public\n"));
		$this->writeFile('content/blog/undated.md', "---\nTitle: Undated\n---\nThe word unicorn.\n");
		$this->writeFile('content/pages/elsewhere.md', $post('Elsewhere'));
		$this->writeFile('content/blogpost.md', $post('Not in the blog folder'));

		$data = $this->document();
		$this->assertSame([ 'Listed', 'Open', 'Renewing certificates', 'Backups' ], array_column($data['posts'], 'title'));
		$this->assertStringNotContainsString('About certbot', $this->output);
		$this->assertStringNotContainsString('Blog certbot', $this->output);
		$this->assertStringNotContainsString('Home with certbot', $this->output);
	}

	public function testAPostDatedBefore1970IsInTheDocument(): void
	{
		$this->writeFile('content/blog/old.md', "---\nTitle: Old project\nDate: 1969-12-31\n---\nThe word unicorn.\n");

		$this->assertContains('Old project', array_column($this->document()['posts'], 'title'));
	}

	public function testUrlsFollowTheHost(): void
	{
		$data = $this->document('{"example.com": "my_site"}');
		$this->assertSame('/blog/certificates', $data['posts'][0]['url']);

		$data = $this->document();
		$this->assertSame(self::SITE_URL . 'blog/certificates', $data['posts'][0]['url']);
	}

	public function testSearchJsonIsNoListedPage(): void
	{
		$this->assertSame(
			[ '@cms_pico/search.json.twig', 'application/json; charset=utf-8' ],
			PublicPages::BUILTIN_DOCUMENTS['search.json']
		);
		$this->assertFalse(PublicPages::isListed('search.json', [ 'meta' => [] ]));

		$this->runPico('sitemap.xml');
		$this->assertStringNotContainsString('search.json', $this->output);
		$this->runPico('feed');
		$this->assertStringNotContainsString('search.json', $this->output);
	}

	public function testOwnersSearchJsonPageTakesPriority(): void
	{
		$this->writeFile('content/search.json.md', "---\nTitle: My search\n---\nOwn search\n");

		$pico = $this->runPico('search.json');
		$this->assertNull($pico->getBuiltinDocument());
		$this->assertStringContainsString('Own search', $this->output);
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());
	}

	public function testBlogSearchJsonPathStaysNotFound(): void
	{
		$pico = $this->runPico('blog/search.json');
		$this->assertTrue($pico->is404Content());
	}

	public function testTextIsEscapedOnceAndNoHtmlReachesTheDocument(): void
	{
		$hostile = 'Tom & Jerry <b>"x"</b> \'y\' > z <script>alert(1)</script>';
		$this->writeFile(
			'content/blog/hostile.md',
			"---\nTitle: '" . str_replace("'", "''", $hostile) . "'\n"
			. "Description: 'A & B < C > \"D\"'\nDate: 2026-12-02\ntags: ['<i>zebra</i> & co']\n---\n"
			. "Hostile `<img src=x onerror=alert(1)>` &amp; <script>alert(2)</script> words.\n"
		);

		foreach ([ [], [ 'autoescape' => false ] ] as $twigConfig) {
			$post = $this->document('', $twigConfig)['posts'][0];
			$this->assertSame('Tom & Jerry "x" \'y\' > z', $post['title']);
			$this->assertSame('A & B < C > "D"', $post['description']);
			$this->assertSame([ 'zebra & co' ], $post['tags']);
			$this->assertSame('Hostile <img src=x onerror=alert(1)> & words.', $post['text']);

			$this->assertStringNotContainsString('<', $this->output);
			$this->assertStringNotContainsString('>', $this->output);
			$this->assertStringNotContainsString('&amp;', $this->output);
			$this->assertStringNotContainsString('&lt;', $this->output);
			$this->assertStringNotContainsString('alert(2)', $this->output);
			$this->assertStringContainsString('\u003Cimg', $this->output);
			$this->assertStringContainsString('Tom \u0026 Jerry', $this->output);
			// quotes and apostrophes, common in text, stay short
			$this->assertStringContainsString('\"x\" \'y\'', $this->output);
		}
	}

	public function testDocumentIsExactlyTheJson(): void
	{
		$this->document();
		$this->assertSame(trim($this->output), $this->output);
		$this->assertStringStartsWith('{"posts":[{"title":"Renewing certificates"', $this->output);
		$this->assertStringNotContainsString('theme-layout', $this->output);
	}

	public function testSizeOfTheDocument(): void
	{
		$this->document();
		// the test content: two posts, one with about 600 characters of text; 1141 bytes, 349 gzipped
		$this->assertLessThan(1200, strlen($this->output));
		$this->assertLessThan(400, strlen((string) gzencode($this->output, 6)));
	}

	/* SearchBuilder */

	private static function post(string $id, string $title, int $day, string $body, array $extra = []): array
	{
		$time = gmmktime(0, 0, 0, 11, $day, 2026);
		return [
			'id' => $id,
			'url' => '/' . $id,
			'title' => $title,
			'description' => $extra['description'] ?? '',
			'time' => $time,
			'date_formatted' => gmdate('Y-m-d', $time),
			'raw_content' => "---\nTitle: x\n---\n" . $body,
			'meta' => $extra['meta'] ?? [],
		];
	}

	private function builder(?array &$rendered = null): SearchBuilder
	{
		date_default_timezone_set('UTC');
		$rendered = [];
		return new SearchBuilder(static function (array $page) use (&$rendered): string {
			$rendered[] = $page['id'];
			$body = (string) preg_replace('/^---.*?---\n/s', '', (string) $page['raw_content']);
			$body = str_replace('*', '', $body);
			return '<p>' . htmlspecialchars($body) . '</p>';
		});
	}

	private static function now(): int
	{
		return gmmktime(0, 0, 0, 12, 1, 2026);
	}

	public function testPostsAreNewestFirstThenByPageId(): void
	{
		$pages = [];
		foreach ([
			self::post('blog/b-same-day', 'B', 5, 'b'),
			self::post('blog/old', 'Old', 1, 'old'),
			self::post('blog/new', 'New', 30, 'new'),
			self::post('blog/a-same-day', 'A', 5, 'a'),
		] as $page) {
			$pages[$page['id']] = $page;
		}

		$data = $this->builder()->getDocument($pages, self::now());
		$this->assertSame([ '/blog/new', '/blog/a-same-day', '/blog/b-same-day', '/blog/old' ], array_column($data['posts'], 'url'));
	}

	public function testTagsAsListOrCommaSeparatedString(): void
	{
		$pages = [
			'blog/list' => self::post('blog/list', 'List', 2, 'x', [ 'meta' => [ 'tags' => [ 'Docker', ' ', 'linux' ] ] ]),
			'blog/string' => self::post('blog/string', 'String', 1, 'x', [ 'meta' => [ 'tags' => 'linux, dockerfile' ] ]),
			'blog/none' => self::post('blog/none', 'None', 1, 'x', [ 'meta' => [ 'tags' => 5 ] ]),
		];

		$posts = array_column($this->builder()->getDocument($pages, self::now())['posts'], 'tags', 'title');
		$this->assertSame([ 'Docker', 'linux' ], $posts['List']);
		$this->assertSame([ 'linux', 'dockerfile' ], $posts['String']);
		$this->assertSame([], $posts['None']);
	}

	public function testMultibyteTextStaysValid(): void
	{
		$body = str_repeat('Ünïcödé wörds ñ 日本語 ', 15) . 'Zürich';
		$posts = $this->builder()->getDocument([ 'blog/u' => self::post('blog/u', 'U', 1, $body) ], self::now())['posts'];

		$this->assertTrue(mb_check_encoding($posts[0]['text'], 'UTF-8'));
		$this->assertStringEndsWith('日本語 Zürich', $posts[0]['text']);
	}

	public function testBodyIsOnlyRenderedForListedPosts(): void
	{
		$pages = [
			'blog/a' => self::post('blog/a', 'A', 1, 'apple pie'),
			'blog/c' => self::post('blog/c', 'C', 3, 'An *app*le tart'),
			'blog/d' => self::post('blog/d', 'Draft apple', 4, 'apple', [ 'meta' => [ 'draft' => true ] ]),
			'about' => self::post('about', 'About', 5, 'about'),
		];
		$data = $this->builder($rendered)->getDocument($pages, self::now());
		$this->assertSame([ '/blog/c', '/blog/a' ], array_column($data['posts'], 'url'));
		$this->assertSame('An apple tart', $data['posts'][0]['text']);
		$this->assertSame([ 'blog/c', 'blog/a' ], $rendered);
	}

	public function testDateWithTimeOfDayIsFullIso8601(): void
	{
		$page = self::post('blog/t', 'Timed', 1, 'clock');
		$page['time'] += 3600 * 14 + 60 * 30;
		$data = $this->builder()->getDocument([ 'blog/t' => $page ], self::now());
		$this->assertSame('2026-11-01T14:30:00+00:00', $data['posts'][0]['date']);
		$this->assertSame('2026-11-01', $data['posts'][0]['date_formatted']);
	}
}
