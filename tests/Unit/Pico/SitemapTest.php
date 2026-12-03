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
use OCA\CMSPico\Pico\SitemapBuilder;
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
 * built-in sitemap.xml and robots.txt.
 */
class SitemapTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_sitemap_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->writeFile('themes/mytheme/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('themes/mytheme/index.twig', "<html><body class=\"theme-layout\">{{ content }}</body></html>\n");

		$this->writeFile('content/index.md', "---\nTitle: Home\nDate: 2026-11-01\n---\nHome\n");
		$this->writeFile('content/about.md', "---\nTitle: About\n---\nAbout\n");
		$this->writeFile('content/blog/index.md', "---\nTitle: Blog\n---\nBlog\n");
		$this->writeFile('content/blog/post.md', "---\nTitle: Post\nDate: 2026-12-01\n---\nPost\n");
		$this->writeFile('content/_drafts/secret.md', "---\nTitle: Secret\n---\nSecret\n");
		$this->writeFile('content/_partial.md', "---\nTitle: Partial\n---\nPartial\n");
		$this->writeFile('content/unlisted.md', "---\nTitle: Unlisted\nRobots: noindex\n---\nUnlisted\n");
		$this->writeFile('content/404.md', "---\nTitle: Not found\n---\nNot found\n");
		$this->writeFile('content/blog/404.md', "---\nTitle: Not found\n---\nNot found\n");
		$this->writeFile('content/members.md', "---\nTitle: Members\naccess: staff\n---\nMembers\n");
		$this->writeFile('content/owner.md', "---\nTitle: Owner\naccess: private\n---\nOwner\n");
		$this->writeFile('content/open.md', "---\nTitle: Open\naccess: staff, public\n---\nOpen\n");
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
	private function runPico(string $page, string $customDomainsValue = '', array $twigConfig = []): Pico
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
		$pico->setConfig([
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

	/** @var string output of the last runPico() */
	private $output = '';

	/**
	 * @return array<string, string|null> loc => lastmod
	 */
	private function parseSitemap(string $xml): array
	{
		$document = new \DOMDocument();
		$this->assertTrue($document->loadXML($xml), 'sitemap.xml is well-formed XML');

		$root = $document->documentElement;
		$this->assertSame('urlset', $root->localName);
		$this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $root->namespaceURI);

		$entries = [];
		foreach ($root->childNodes as $url) {
			if (!($url instanceof \DOMElement)) {
				continue;
			}
			$this->assertSame('url', $url->localName);

			$loc = $url->getElementsByTagName('loc');
			$lastmod = $url->getElementsByTagName('lastmod');
			$this->assertSame(1, $loc->length);
			$entries[$loc->item(0)->textContent] = $lastmod->length ? $lastmod->item(0)->textContent : null;
		}

		return $entries;
	}

	public function testSitemapListsPublishedPagesWithFullUrls(): void
	{
		$pico = $this->runPico('sitemap.xml');

		$this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>' . "\n", $this->output);
		$this->assertFalse($pico->is404Content());
		$this->assertSame('application/xml; charset=utf-8', $pico->getResponseContentType());
		$this->assertStringNotContainsString('theme-layout', $this->output);

		$entries = $this->parseSitemap($this->output);
		ksort($entries);
		$this->assertSame([
			self::SITE_URL => '2026-11-01',
			self::SITE_URL . 'about' => null,
			self::SITE_URL . 'blog' => null,
			self::SITE_URL . 'blog/post' => '2026-12-01',
			self::SITE_URL . 'open' => null,
		], $entries);
	}

	public function testSitemapLeavesOutUnderscoreNoindexNotFoundAndRestrictedPages(): void
	{
		$this->runPico('sitemap.xml');

		foreach ([ '_drafts', '_partial', 'unlisted', '404', 'members', 'owner', 'sitemap.xml', 'robots.txt' ] as $page) {
			$this->assertStringNotContainsString('/my_site/' . $page, $this->output);
		}
	}

	public function testSitemapUsesCustomDomainUrls(): void
	{
		$this->runPico('sitemap.xml', '{"example.com": "my_site"}');

		$entries = $this->parseSitemap($this->output);
		ksort($entries);
		$this->assertSame([
			'https://example.com/',
			'https://example.com/about',
			'https://example.com/blog',
			'https://example.com/blog/post',
			'https://example.com/open',
		], array_keys($entries));
	}

	public function testSitemapFollowsTheContent(): void
	{
		$this->runPico('sitemap.xml');
		$this->assertStringNotContainsString(self::SITE_URL . 'new-page', $this->output);

		$this->writeFile('content/new-page.md', "---\nTitle: New\n---\nNew\n");
		unlink($this->rootDir . '/content/about.md');

		$this->runPico('sitemap.xml');
		$entries = $this->parseSitemap($this->output);
		$this->assertArrayHasKey(self::SITE_URL . 'new-page', $entries);
		$this->assertArrayNotHasKey(self::SITE_URL . 'about', $entries);
	}

	public function testRobotsTxtNamesTheSitemap(): void
	{
		$pico = $this->runPico('robots.txt');

		$this->assertFalse($pico->is404Content());
		$this->assertSame('text/plain; charset=utf-8', $pico->getResponseContentType());
		$this->assertSame(
			"User-agent: *\nAllow: /\nSitemap: " . self::SITE_URL . "sitemap.xml\n",
			$this->output
		);
	}

	public function testRobotsTxtWithCustomDomain(): void
	{
		$this->runPico('robots.txt', '{"example.com": "my_site"}');

		$this->assertStringContainsString("\nSitemap: https://example.com/sitemap.xml\n", $this->output);
	}

	public function testThemeWithoutAutoescapeStillGetsValidXml(): void
	{
		$this->writeFile('content/a&b.md', "---\nTitle: Amp\n---\nAmp\n");

		$this->runPico('sitemap.xml', '', [ 'autoescape' => false ]);

		$this->assertArrayHasKey(self::SITE_URL . 'a%26b', $this->parseSitemap($this->output));
	}

	public function testOwnersOwnPagesTakePriority(): void
	{
		$this->writeFile('content/sitemap.xml.md', "---\nTitle: My sitemap\n---\nOwn sitemap\n");
		$this->writeFile('content/robots.txt.md', "---\nTitle: My robots\n---\nOwn robots\n");

		$pico = $this->runPico('sitemap.xml');
		$this->assertStringContainsString('theme-layout', $this->output);
		$this->assertStringContainsString('Own sitemap', $this->output);
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());

		$pico = $this->runPico('robots.txt');
		$this->assertStringContainsString('Own robots', $this->output);
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());
	}

	public function testRegularPagesAndNotFoundStayHtml(): void
	{
		$pico = $this->runPico('about');
		$this->assertFalse($pico->is404Content());
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());

		$pico = $this->runPico('blog/sitemap.xml');
		$this->assertTrue($pico->is404Content());
		$this->assertSame('text/html; charset=utf-8', $pico->getResponseContentType());
	}

	public function testPicoPageReportsTheContentType(): void
	{
		// the app's global class aliases ("Pico" is the type of PicoPage::$pico)
		require_once __DIR__ . '/../../../lib/Pico/bootstrap.php';

		$pico = $this->runPico('robots.txt');

		$picoPage = (new \ReflectionClass(PicoPage::class))->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty(PicoPage::class, 'pico');
		$property->setAccessible(true);
		$property->setValue($picoPage, $pico);

		$this->assertSame('text/plain; charset=utf-8', $picoPage->getContentType());
	}

	public function testBuilderListsInPicoOrderWithLastmodOnlyForDatedPages(): void
	{
		$builder = new SitemapBuilder($this->createWebsite('{"example.com": "my_site"}'));

		$this->assertSame([
			[ 'loc' => 'https://example.com/b', 'lastmod' => '2026-12-03' ],
			[ 'loc' => 'https://example.com/a/sub', 'lastmod' => null ],
			// "hidden" keeps a page out of the menu, not out of the sitemap (a home page often has it)
			[ 'loc' => 'https://example.com/home', 'lastmod' => null ],
		], $builder->getEntries([
			'b' => [ 'id' => 'b', 'hidden' => false, 'time' => gmmktime(12, 0, 0, 12, 3, 2026), 'meta' => [] ],
			'a/sub/index' => [ 'id' => 'a/sub/index', 'hidden' => false, 'time' => '', 'meta' => [] ],
			'a/_x' => [ 'id' => 'a/_x', 'hidden' => false, 'meta' => [] ],
			'home' => [ 'id' => 'home', 'hidden' => true, 'meta' => [] ],
			'noindex' => [ 'id' => 'noindex', 'hidden' => false, 'meta' => [ 'robots' => 'noindex, follow' ] ],
			'x/404' => [ 'id' => 'x/404', 'hidden' => false, 'meta' => [] ],
			'staff' => [ 'id' => 'staff', 'hidden' => false, 'meta' => [ 'access' => [ 'staff', 'private' ] ] ],
		]));
	}

	public function testSitemapTemplateEscapesUnderAnyTheme(): void
	{
		$loader = new FilesystemLoader();
		$loader->addPath(__DIR__ . '/../../../templates/pico', 'cms_pico');
		$twig = new Environment($loader, [ 'autoescape' => false ]);

		$xml = $twig->render('@cms_pico/sitemap.xml.twig', [
			'sitemap_entries' => [ [ 'loc' => 'https://example.com/?a=1&b=<2>', 'lastmod' => null ] ],
		]);

		$this->assertStringContainsString('<loc>https://example.com/?a=1&amp;b=&lt;2&gt;</loc>', $xml);
		$this->assertSame([ 'https://example.com/?a=1&b=<2>' => null ], $this->parseSitemap($xml));
	}
}
