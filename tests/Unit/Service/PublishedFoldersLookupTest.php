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

use OCA\CMSPico\Files\LocalFolder;
use OCA\CMSPico\Model\PluginFactory;
use OCA\CMSPico\Model\ThemeFactory;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\FileService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\PluginsService;
use OCA\CMSPico\Service\ThemesService;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A page request looks up the published themes and plugins folders (PicoService calls
 * getThemesFolder() and getPluginsFolder() without arguments). While a repair republishes them,
 * the etag setting may be missing or name a folder that is gone. The lookup must then neither
 * create a folder nor write the etag setting: only publishing may do that (ticket #35).
 */
class PublishedFoldersLookupTest extends TestCase
{
	/** @var string[] folders created (or renamed) inside the published themes or plugins folder */
	private $createdFolders = [];

	/** @var string[] keys written through ConfigService::setAppValue() */
	private $writtenKeys = [];

	protected function setUp(): void
	{
		$this->createdFolders = [];
		$this->writtenKeys = [];
	}

	public static function provideMissingETags(): array
	{
		return [
			'etag setting missing' => [''],
			'etag folder missing' => ['gone0etag1'],
		];
	}

	#[DataProvider('provideMissingETags')]
	public function testThemesLookupCreatesNothing(string $storedETag): void
	{
		$service = new ThemesService(
			$this->createConfigService(ConfigService::THEMES_ETAG, $storedETag),
			$this->createFileService(),
			$this->createMiscService(),
			$this->createMock(ThemeFactory::class)
		);

		try {
			$service->getThemesFolder();
		} catch (\Throwable $e) {
			// failing the lookup is fine, creating a folder or writing the setting is not
		}

		$this->assertSame([], $this->createdFolders, 'page lookup created a themes folder');
		$this->assertNotContains(ConfigService::THEMES_ETAG, $this->writtenKeys, 'page lookup wrote themes_etag');
	}

	#[DataProvider('provideMissingETags')]
	public function testPluginsLookupCreatesNothing(string $storedETag): void
	{
		$service = new PluginsService(
			$this->createConfigService(ConfigService::PLUGINS_ETAG, $storedETag),
			$this->createFileService(),
			$this->createMiscService(),
			$this->createMock(PluginFactory::class)
		);

		try {
			$service->getPluginsFolder();
		} catch (\Throwable $e) {
			// failing the lookup is fine, creating a folder or writing the setting is not
		}

		$this->assertSame([], $this->createdFolders, 'page lookup created a plugins folder');
		$this->assertNotContains(ConfigService::PLUGINS_ETAG, $this->writtenKeys, 'page lookup wrote plugins_etag');
	}

	private function createConfigService(string $etagKey, string $storedETag): ConfigService
	{
		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')
			->willReturnCallback(function (string $key) use ($etagKey, $storedETag): string {
				return ($key === $etagKey) ? $storedETag : '';
			});
		$configService->method('setAppValue')
			->willReturnCallback(function (string $key, string $value): void {
				$this->writtenKeys[] = $key;
			});
		return $configService;
	}

	private function createFileService(): FileService
	{
		$etagFolder = $this->createMock(LocalFolder::class);
		$etagFolder->method('fakeRoot')->willReturnSelf();
		$etagFolder->method('rename')->willReturnCallback(function (string $name) use ($etagFolder) {
			$this->createdFolders[] = 'renamed:' . $name;
			return $etagFolder;
		});

		$baseFolder = $this->createMock(LocalFolder::class);
		$baseFolder->method('exists')->willReturn(false);
		$baseFolder->method('getFolder')->willThrowException(new NotFoundException());
		$baseFolder->method('get')->willThrowException(new NotFoundException());
		$baseFolder->method('newFolder')->willReturnCallback(function (string $name) use ($etagFolder) {
			$this->createdFolders[] = $name;
			return $etagFolder;
		});

		$fileService = $this->createMock(FileService::class);
		$fileService->method('getPublicFolder')->willReturn($baseFolder);
		return $fileService;
	}

	private function createMiscService(): MiscService
	{
		$miscService = $this->createMock(MiscService::class);
		$miscService->method('getRandom')->willReturn('new0etag01');
		return $miscService;
	}
}
