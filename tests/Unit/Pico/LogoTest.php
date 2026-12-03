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
 * Renders real websites through Pico (on a temporary local directory) and checks the logo_url,
 * logo_width and logo_height template variables taken from logo.png in the website's assets folder.
 */
class LogoTest extends TestCase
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

		$this->rootDir = sys_get_temp_dir() . '/cms_pico_logo_' . bin2hex(random_bytes(6));
		$this->writeFile('config/.keep', '');
		$this->writeFile('plugins/.keep', '');
		$this->writeFile('assets/.keep', '');
		$this->writeFile('themes/mytheme/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('themes/mytheme/index.twig', "<html><head>[{{ logo_url ?? 'none' }}|{{ logo_width ?? 'none' }}|{{ logo_height ?? 'none' }}]</head>"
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
	 * Builds a valid truecolour PNG of the given size (white pixels).
	 */
	private static function pngBytes(int $width, int $height): string
	{
		$chunk = static function (string $type, string $data): string {
			return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		};

		$row = "\0" . str_repeat("\xff\xff\xff", $width);
		return "\x89PNG\r\n\x1a\n"
			. $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
			. $chunk('IDAT', (string) gzcompress(str_repeat($row, $height)))
			. $chunk('IEND', '');
	}

	/**
	 * @return array{0: string, 1: string, 2: string} logo_url, logo_width and logo_height as rendered ("none" for null)
	 */
	private function renderedLogo(): array
	{
		$this->runPico('');
		$this->assertSame(1, preg_match('/<head>\[([^|]*)\|([^|]*)\|([^\]]*)\]<\/head>/', $this->output, $matches));
		return [ $matches[1], $matches[2], $matches[3] ];
	}

	public function testPngFixtureIsAValidPng(): void
	{
		$file = $this->rootDir . '/fixture.png';
		file_put_contents($file, self::pngBytes(163, 96));
		$this->assertSame([ 163, 96, IMAGETYPE_PNG ], array_slice((array) getimagesize($file), 0, 3));
	}

	public function testLogoUrlAndSizeComeFromTheFile(): void
	{
		$this->writeFile('assets/logo.png', self::pngBytes(163, 96));

		$this->assertSame([ self::ASSETS_URL . 'logo.png', '163', '96' ], $this->renderedLogo());
	}

	public function testSizeFollowsTheFile(): void
	{
		$this->writeFile('assets/logo.png', self::pngBytes(5, 3));

		$this->assertSame([ self::ASSETS_URL . 'logo.png', '5', '3' ], $this->renderedLogo());
	}

	public function testNoLogoGivesNulls(): void
	{
		$this->writeFile('assets/favicon.png', self::pngBytes(16, 16));

		$this->assertSame([ 'none', 'none', 'none' ], $this->renderedLogo());
	}

	public function testSvgLogoIsIgnored(): void
	{
		// uploaded SVGs are served as text/plain attachments, so browsers couldn't show them
		$this->writeFile('assets/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="163" height="96"/>');

		$this->assertSame([ 'none', 'none', 'none' ], $this->renderedLogo());
	}

	public function testOtherFormatsAndNamesAreIgnored(): void
	{
		$this->writeFile('assets/logo.jpg', self::pngBytes(163, 96));
		$this->writeFile('assets/logo.PNG.bak', self::pngBytes(163, 96));
		$this->writeFile('assets/Logo.png', self::pngBytes(163, 96));

		$this->assertSame([ 'none', 'none', 'none' ], $this->renderedLogo());
	}

	public function testLogoInAnotherFolderDoesNotCount(): void
	{
		$this->writeFile('assets/images/logo.png', self::pngBytes(163, 96));
		$this->writeFile('content/logo.png', self::pngBytes(163, 96));

		$this->assertSame([ 'none', 'none', 'none' ], $this->renderedLogo());
	}

	public static function invalidLogoProvider(): array
	{
		return [
			'not an image' => [ 'PNG' ],
			'empty file' => [ '' ],
			'GIF named logo.png' => [ "GIF89a\x01\x00\x01\x00\x00\x00\x00;" ],
			'truncated PNG' => [ substr(self::pngBytes(163, 96), 0, 20) ],
			'zero size PNG' => [ self::pngBytes(0, 0) ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidLogoProvider')]
	public function testInvalidLogoCountsAsNoLogo(string $content): void
	{
		$this->writeFile('assets/logo.png', $content);

		$warnings = [];
		set_error_handler(function (int $level, string $message) use (&$warnings): bool {
			// a warning silenced with @ (error_reporting() excludes it then) isn't shown or logged
			if ((error_reporting() & $level) !== 0) {
				$warnings[] = $message;
			}
			return true;
		}, E_WARNING | E_NOTICE);
		try {
			$logo = $this->renderedLogo();
		} finally {
			restore_error_handler();
		}

		$this->assertSame([ 'none', 'none', 'none' ], $logo);
		$this->assertSame([], $warnings);
	}

	public function testUnreadableLogoCountsAsNoLogo(): void
	{
		$this->writeFile('assets/logo.png', self::pngBytes(163, 96));
		chmod($this->rootDir . '/assets/logo.png', 0);
		if (is_readable($this->rootDir . '/assets/logo.png')) {
			chmod($this->rootDir . '/assets/logo.png', 0644);
			$this->markTestSkipped('file permissions are not enforced for this user');
		}

		$this->assertSame([ 'none', 'none', 'none' ], $this->renderedLogo());
	}
}
