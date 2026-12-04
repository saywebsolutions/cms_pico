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

use OCA\CMSPico\Exceptions\ThemeAlreadyExistsException;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\LocalFolder;
use OCA\CMSPico\Model\Plugin;
use OCA\CMSPico\Model\PluginFactory;
use OCA\CMSPico\Model\Theme;
use OCA\CMSPico\Model\ThemeFactory;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\FileService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\PluginsService;
use OCA\CMSPico\Service\ThemesService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Publishing themes and plugins fills a new folder completely before the etag setting names it, keeps
 * the previously published folder for requests still using it, and removes older folders when the next
 * publish starts (ticket #35). Runs on a temporary local directory.
 */
class PublishedFoldersPublishingTest extends TestCase
{
	/** @var string */
	private $rootDir;

	/** @var string[] app config */
	private $appValues = [];

	/** @var string[] etag setting values, each with the files its folder held when it was written */
	private $etagWrites = [];

	/** @var int */
	private $randomCounter = 0;

	/** @var MiscService */
	private $miscService;

	/** @var bool */
	private $serverReplaced = false;

	protected function setUp(): void
	{
		$this->rootDir = sys_get_temp_dir() . '/cms_pico_publish_' . bin2hex(random_bytes(6));
		$this->appValues = [];
		$this->etagWrites = [];
		$this->randomCounter = 0;
		$this->miscService = $this->createMiscService();

		// the local file nodes get MiscService from \OC::$server; without a running server, a stand-in provides it
		if (!class_exists('OC')) {
			class_alias(PublishingServerStandIn::class, 'OC');
		}
		if (\OC::$server === null) {
			$container = $this->createMock(ContainerInterface::class);
			$container->method('has')->willReturnCallback(function (string $id): bool {
				return $id === MiscService::class;
			});
			$container->method('get')->willReturnCallback(function (string $id) {
				if ($id !== MiscService::class) {
					throw new \RuntimeException('Unexpected service in test: ' . $id);
				}
				return $this->miscService;
			});

			\OC::$server = $container;
			$this->serverReplaced = true;
		}

		$this->writeFile('system/themes/default/index.twig', 'default');
		$this->writeFile('system/themes/default/pico-theme.yml', "api_version: 3\n");
		$this->writeFile('system/themes/second/index.twig', 'second');
		$this->writeFile('system/plugins/MyPlugin/MyPlugin.php', '<?php');
		$this->writeFile('system/plugins/MyPlugin2/MyPlugin2.php', '<?php');
		$this->writeFile('public/themes/.keep', '');
		$this->writeFile('public/plugins/.keep', '');
		unlink($this->rootDir . '/public/themes/.keep');
		unlink($this->rootDir . '/public/plugins/.keep');
	}

	protected function tearDown(): void
	{
		if ($this->serverReplaced) {
			\OC::$server = null;
			$this->serverReplaced = false;
		}

		$this->removeDir($this->rootDir);
	}

	public function testRepairWritesThemesETagOnlyOnceFolderHoldsThemes(): void
	{
		// a previous publish, plus an empty leftover folder (as created by page requests before #35)
		$this->writeFile('public/themes/old0etag01/default/index.twig', 'old default');
		mkdir($this->rootDir . '/public/themes/leftover01');
		$this->appValues[ConfigService::THEMES_ETAG] = 'old0etag01';

		$service = $this->createThemesService();

		$service->startPublishing();
		$service->publishSystemTheme('default');
		$service->publishSystemTheme('second');

		// while publishing, page requests still get the old, complete folder
		$this->assertSame([], $this->etagWrites, 'themes_etag was written before publishing finished');
		$this->assertSame('old0etag01', $this->appValues[ConfigService::THEMES_ETAG]);
		$this->assertSame('old default', file_get_contents($service->getThemesFolder()->getLocalPath() . '/default/index.twig'));

		$service->finishPublishing();

		$this->assertCount(1, $this->etagWrites);
		[ $etag, $files ] = $this->etagWrites[0];
		$this->assertContains('default/index.twig', $files, 'themes_etag named a folder without the themes');
		$this->assertContains('second/index.twig', $files, 'themes_etag named a folder without the themes');

		$this->assertSame([ $etag, 'old0etag01' ], $this->listDir('public/themes'), 'stale themes folders were left over or the previous folder is gone');
		$this->assertSame('default', file_get_contents($service->getThemesFolder()->getLocalPath() . '/default/index.twig'));

		$systemThemes = json_decode($this->appValues[ConfigService::SYSTEM_THEMES], true);
		$this->assertSame([ 'default', 'second' ], array_keys($systemThemes));
	}

	public function testSinglePublishKeepsPublishedThemes(): void
	{
		$this->writeFile('public/themes/old0etag01/default/index.twig', 'default');
		$this->appValues[ConfigService::THEMES_ETAG] = 'old0etag01';

		$service = $this->createThemesService();
		$service->publishSystemTheme('second');

		$this->assertCount(1, $this->etagWrites);
		[ $etag, $files ] = $this->etagWrites[0];
		$this->assertNotSame('old0etag01', $etag);
		$this->assertContains('default/index.twig', $files, 'already published theme is missing');
		$this->assertContains('second/index.twig', $files, 'new theme is missing');
		$this->assertSame([ $etag, 'old0etag01' ], $this->listDir('public/themes'));
	}

	public function testPreviousThemesFolderIsKeptUntilNextPublish(): void
	{
		$this->writeFile('public/themes/old0etag01/default/index.twig', 'old default');
		$this->appValues[ConfigService::THEMES_ETAG] = 'old0etag01';

		$service = $this->createThemesService();

		$service->startPublishing();
		$service->publishSystemTheme('default');
		$service->finishPublishing();

		// requests that read the old etag before the switch are still answered from the old folder
		$firstETag = $this->appValues[ConfigService::THEMES_ETAG];
		$this->assertNotSame('old0etag01', $firstETag);
		$this->assertSame([ $firstETag, 'old0etag01' ], $this->listDir('public/themes'));
		$this->assertSame('old default', file_get_contents($this->rootDir . '/public/themes/old0etag01/default/index.twig'));

		$service->startPublishing();
		$service->publishSystemTheme('default');
		$service->finishPublishing();

		$secondETag = $this->appValues[ConfigService::THEMES_ETAG];
		$this->assertSame([ $firstETag, $secondETag ], $this->listDir('public/themes'), 'the folder before the previous one was left over');
		$this->assertSame('default', file_get_contents($this->rootDir . '/public/themes/' . $firstETag . '/default/index.twig'));
	}

	public function testPreviousPluginsFolderIsKeptUntilNextPublish(): void
	{
		$this->writeFile('public/plugins/old0etag01/OldPlugin/OldPlugin.php', '<?php // old');
		$this->appValues[ConfigService::PLUGINS_ETAG] = 'old0etag01';

		$service = $this->createPluginsService();

		$service->startPublishing();
		$service->publishSystemPlugin('MyPlugin');
		$service->finishPublishing();

		$firstETag = $this->appValues[ConfigService::PLUGINS_ETAG];
		$this->assertSame([ $firstETag, 'old0etag01' ], $this->listDir('public/plugins'));
		$this->assertSame('<?php // old', file_get_contents($this->rootDir . '/public/plugins/old0etag01/OldPlugin/OldPlugin.php'));

		$service->publishSystemPlugin('MyPlugin2');

		$secondETag = $this->appValues[ConfigService::PLUGINS_ETAG];
		$this->assertSame([ $firstETag, $secondETag ], $this->listDir('public/plugins'), 'the folder before the previous one was left over');
		$this->assertSame('<?php', file_get_contents($this->rootDir . '/public/plugins/' . $firstETag . '/MyPlugin/MyPlugin.php'));
	}

	public function testFailedPublishLeavesPublishedThemesAlone(): void
	{
		$this->writeFile('public/themes/old0etag01/default/index.twig', 'default');
		$this->appValues[ConfigService::THEMES_ETAG] = 'old0etag01';

		$service = $this->createThemesService();

		try {
			$service->publishSystemTheme('default');
			$this->fail('publishing a theme twice must fail');
		} catch (ThemeAlreadyExistsException $e) {
			// expected
		}

		$this->assertSame([], $this->etagWrites);
		$this->assertSame([ 'old0etag01' ], $this->listDir('public/themes'));
	}

	public function testAbortedRepairLeavesPublishedThemesAlone(): void
	{
		$this->writeFile('public/themes/old0etag01/default/index.twig', 'default');
		$this->appValues[ConfigService::THEMES_ETAG] = 'old0etag01';

		$service = $this->createThemesService();
		$service->startPublishing();
		$service->publishSystemTheme('second');
		$service->abortPublishing();

		$this->assertSame([], $this->etagWrites);
		$this->assertSame([ 'old0etag01' ], $this->listDir('public/themes'));
	}

	public function testRepairWritesPluginsETagOnlyOncePluginsFolderIsComplete(): void
	{
		mkdir($this->rootDir . '/public/plugins/old0etag01');
		mkdir($this->rootDir . '/public/plugins/leftover01');
		$this->appValues[ConfigService::PLUGINS_ETAG] = 'old0etag01';

		$service = $this->createPluginsService();

		$service->startPublishing();
		$service->publishSystemPlugin('MyPlugin');
		$this->assertSame([], $this->etagWrites, 'plugins_etag was written before publishing finished');

		$service->finishPublishing();

		$this->assertCount(1, $this->etagWrites);
		[ $etag, $files ] = $this->etagWrites[0];
		$this->assertContains('MyPlugin/MyPlugin.php', $files, 'plugins_etag named a folder without the plugins');
		$this->assertSame([ $etag, 'old0etag01' ], $this->listDir('public/plugins'), 'stale plugins folders were left over or the previous folder is gone');
		$this->assertSame([ 'MyPlugin' ], array_keys(json_decode($this->appValues[ConfigService::SYSTEM_PLUGINS], true)));
	}

	private function createThemesService(): ThemesService
	{
		$themeFactory = $this->createMock(ThemeFactory::class);
		$themeFactory->method('create')
			->willReturnCallback(function (FolderInterface $folder, int $type): Theme {
				$theme = $this->createMock(Theme::class);
				$theme->method('toArray')->willReturn([ 'name' => $folder->getName(), 'type' => $type, 'compat' => true ]);
				return $theme;
			});

		return new ThemesService(
			$this->createConfigService(ConfigService::THEMES_ETAG, 'public/themes'),
			$this->createFileService(),
			$this->miscService,
			$themeFactory
		);
	}

	private function createPluginsService(): PluginsService
	{
		$pluginFactory = $this->createMock(PluginFactory::class);
		$pluginFactory->method('create')
			->willReturnCallback(function (FolderInterface $folder, int $type): Plugin {
				$plugin = $this->createMock(Plugin::class);
				$plugin->method('toArray')->willReturn([ 'name' => $folder->getName(), 'type' => $type, 'compat' => true ]);
				return $plugin;
			});

		return new PluginsService(
			$this->createConfigService(ConfigService::PLUGINS_ETAG, 'public/plugins'),
			$this->createFileService(),
			$this->miscService,
			$pluginFactory
		);
	}

	private function createConfigService(string $etagKey, string $baseDir): ConfigService
	{
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')
			->willReturnCallback(function (string $key): string {
				return $this->appValues[$key] ?? '';
			});
		$configService->method('setAppValue')
			->willReturnCallback(function (string $key, string $value) use ($etagKey, $baseDir): void {
				if ($key === $etagKey) {
					$this->etagWrites[] = [ $value, $this->listFiles($baseDir . '/' . $value) ];
				}
				$this->appValues[$key] = $value;
			});
		return $configService;
	}

	private function createFileService(): FileService
	{
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getPublicFolder')
			->willReturnCallback(function (string $folderName): FolderInterface {
				return new LocalFolder('/' . $folderName, $this->rootDir . '/public');
			});
		$fileService->method('getSystemFolder')
			->willReturnCallback(function (string $folderName): FolderInterface {
				return new LocalFolder('/' . $folderName, $this->rootDir . '/system');
			});
		return $fileService;
	}

	private function createMiscService(): MiscService
	{
		$miscService = $this->getMockBuilder(MiscService::class)
			->setConstructorArgs([
				$this->createMock(IL10N::class),
				$this->createMock(ConfigService::class),
				$this->createMock(FileService::class),
			])
			->onlyMethods([ 'getRandom' ])
			->getMock();
		$miscService->method('getRandom')
			->willReturnCallback(function (): string {
				return sprintf('new0etag%02d', ++$this->randomCounter);
			});
		return $miscService;
	}

	/**
	 * @return string[] relative paths of all files below the given directory
	 */
	private function listFiles(string $path): array
	{
		$dir = $this->rootDir . '/' . $path;
		if (!is_dir($dir)) {
			return [];
		}

		$files = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			$files[] = substr($file->getPathname(), strlen($dir) + 1);
		}

		sort($files);
		return $files;
	}

	/**
	 * @return string[]
	 */
	private function listDir(string $path): array
	{
		return array_values(array_diff(scandir($this->rootDir . '/' . $path), [ '.', '..' ]));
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
}

/**
 * Stand-in for Nextcloud's \OC class (aliased to it in PublishedFoldersPublishingTest::setUp()) when no server is loaded.
 */
class PublishingServerStandIn
{
	/** @var ContainerInterface|null */
	public static $server;
}
