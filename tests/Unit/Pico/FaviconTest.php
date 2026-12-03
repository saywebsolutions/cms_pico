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
 * favicon_url and favicon_type template variables taken from the website's assets folder.
 */
class FaviconTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';
	private const SITE_URL = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';
	private const ASSETS_URL = self::SITE_URL . 'assets-0123abcd/';

	/** @var string */
	private $rootDir;

	/** @var string */
	private $timezone;

	/** @var string output of the last runPico() */
	private $output = '';

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_favicon_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->writeFile('assets/.keep', '');
		$this->writeFile('themes/mytheme/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('themes/mytheme/index.twig', "<html><head>[{{ favicon_url ?? 'none' }}|{{ favicon_type ?? 'none' }}]</head>"
			. "<body>{{ content }}</body></html>\n");

		$this->writeFile('content/index.md', "---\nTitle: Home\n---\nHome\n");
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
	private function runPico(string $page): void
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
		$websiteRequest->method('getWebsite')->willReturn($this->createWebsite());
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
			'assets_url' => self::ASSETS_URL,
			'plugins_url' => self::NEXTCLOUD_BASE . '/plugins/',
		]);

		$this->output = $pico->run();
	}

	/**
	 * @return array{0: string, 1: string} favicon_url and favicon_type as rendered ("none" for null)
	 */
	private function renderedFavicon(): array
	{
		$this->runPico('');
		$this->assertSame(1, preg_match('/<head>\[([^|]*)\|([^\]]*)\]<\/head>/', $this->output, $matches));
		return [ $matches[1], $matches[2] ];
	}

	public function testPngComesBeforeIco(): void
	{
		$this->writeFile('assets/favicon.png', 'PNG');
		$this->writeFile('assets/favicon.ico', 'ICO');

		$this->assertSame([ self::ASSETS_URL . 'favicon.png', 'image/png' ], $this->renderedFavicon());
	}

	public function testIcoOnly(): void
	{
		$this->writeFile('assets/favicon.ico', 'ICO');

		[ $url, $type ] = $this->renderedFavicon();
		$this->assertStringStartsWith(self::ASSETS_URL, $url);
		$this->assertSame([ self::ASSETS_URL . 'favicon.ico', 'image/x-icon' ], [ $url, $type ]);
	}

	public function testSvgIsNotLinked(): void
	{
		// uploaded SVGs are served as text/plain attachments, so browsers couldn't use them as an icon
		$this->writeFile('assets/favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

		$this->assertSame([ 'none', 'none' ], $this->renderedFavicon());
	}

	public function testSvgIsSkippedForPng(): void
	{
		$this->writeFile('assets/favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
		$this->writeFile('assets/favicon.png', 'PNG');

		$this->assertSame([ self::ASSETS_URL . 'favicon.png', 'image/png' ], $this->renderedFavicon());
	}

	public function testNoIconGivesNullUrlAndType(): void
	{
		$this->writeFile('assets/logo.png', 'PNG');
		$this->writeFile('assets/favicon.gif', 'GIF');

		$this->assertSame([ 'none', 'none' ], $this->renderedFavicon());
	}

	public function testIconInAnotherFolderDoesNotCount(): void
	{
		$this->writeFile('assets/images/favicon.png', 'PNG');
		$this->writeFile('content/favicon.png', 'PNG');

		$this->assertSame([ 'none', 'none' ], $this->renderedFavicon());
	}
}
