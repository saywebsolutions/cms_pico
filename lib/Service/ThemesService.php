<?php
/**
 * CMS Pico - Create websites using Pico CMS for Nextcloud.
 *
 * @copyright Copyright (c) 2017, Maxence Lange (<maxence@artificial-owl.com>)
 * @copyright Copyright (c) 2019, Daniel Rudolf (<picocms.org@daniel-rudolf.de>)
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

namespace OCA\CMSPico\Service;

use OCA\CMSPico\AppInfo\Application;
use OCA\CMSPico\Exceptions\ThemeAlreadyExistsException;
use OCA\CMSPico\Exceptions\ThemeNotCompatibleException;
use OCA\CMSPico\Exceptions\ThemeNotFoundException;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\LocalFolder;
use OCA\CMSPico\Model\Theme;
use OCA\CMSPico\Model\ThemeFactory;
use OCP\Files\AlreadyExistsException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;

class ThemesService
{
	private ConfigService $configService;
	private FileService $fileService;
	private MiscService $miscService;
	private ThemeFactory $themeFactory;

	/** @var LocalFolder|null folder a running batch publishes into, see startPublishing() */
	private ?LocalFolder $stagingFolder = null;

	/** @var array[]|null system themes of a running batch, see startPublishing() */
	private ?array $stagedSystemThemes = null;

	/** @var array[]|null custom themes of a running batch, see startPublishing() */
	private ?array $stagedCustomThemes = null;

	public function __construct(
		ConfigService $configService,
		FileService $fileService,
		MiscService $miscService,
		ThemeFactory $themeFactory
	) {
		$this->configService = $configService;
		$this->fileService = $fileService;
		$this->miscService = $miscService;
		$this->themeFactory = $themeFactory;
	}

	/**
	 * @param string $themeName
	 *
	 * @throws ThemeNotFoundException
	 * @throws ThemeNotCompatibleException
	 */
	public function assertValidTheme(string $themeName): void
	{
		$themes = $this->getThemes();

		if (!isset($themes[$themeName])) {
			throw new ThemeNotFoundException($themeName);
		}

		if (!$themes[$themeName]['compat']) {
			throw new ThemeNotCompatibleException(
				$themeName,
				$themes[$themeName]['compatReason'],
				$themes[$themeName]['compatReasonData']
			);
		}
	}

	/**
	 * @return array[]
	 */
	public function getThemes(): array
	{
		return $this->getSystemThemes() + $this->getCustomThemes();
	}

	/**
	 * @return array[]
	 */
	public function getSystemThemes(): array
	{
		if ($this->stagedSystemThemes !== null) {
			return $this->stagedSystemThemes;
		}

		$json = $this->configService->getAppValue(ConfigService::SYSTEM_THEMES);
		return $json ? json_decode($json, true) : [];
	}

	/**
	 * @return array[]
	 */
	public function getCustomThemes(): array
	{
		if ($this->stagedCustomThemes !== null) {
			return $this->stagedCustomThemes;
		}

		$json = $this->configService->getAppValue(ConfigService::CUSTOM_THEMES);
		return $json ? json_decode($json, true) : [];
	}

	/**
	 * @return string[]
	 */
	public function getNewCustomThemes(): array
	{
		$customThemesFolder = $this->fileService->getAppDataFolder(PicoService::DIR_THEMES);
		$customThemesFolder->sync(FolderInterface::SYNC_SHALLOW);

		$currentThemes = $this->getThemes();

		$newCustomThemes = [];
		foreach ($customThemesFolder as $themeFolder) {
			$themeName = $themeFolder->getName();
			if ($themeFolder->isFolder() && !isset($currentThemes[$themeName])) {
				$newCustomThemes[] = $themeName;
			}
		}

		return $newCustomThemes;
	}

	/**
	 * @param string $themeName
	 *
	 * @return Theme
	 * @throws ThemeNotFoundException
	 * @throws ThemeAlreadyExistsException
	 */
	public function publishSystemTheme(string $themeName): Theme
	{
		if (!$themeName) {
			throw new ThemeNotFoundException($themeName);
		}

		$systemThemesFolder = $this->fileService->getSystemFolder(PicoService::DIR_THEMES);
		$systemThemesFolder->sync(FolderInterface::SYNC_SHALLOW);

		try {
			$systemThemeFolder = $systemThemesFolder->getFolder($themeName);
		} catch (NotFoundException $e) {
			throw new ThemeNotFoundException($themeName, $e);
		}

		$theme = $this->publishTheme($systemThemeFolder, Theme::TYPE_SYSTEM);

		$themes = $this->getSystemThemes();
		$themes[$themeName] = $theme->toArray();
		$this->setSystemThemes($themes);

		return $theme;
	}

	/**
	 * @param string $themeName
	 *
	 * @return Theme
	 * @throws ThemeNotFoundException
	 * @throws ThemeAlreadyExistsException
	 */
	public function publishCustomTheme(string $themeName): Theme
	{
		if (!$themeName) {
			throw new ThemeNotFoundException($themeName);
		}

		$systemThemes = $this->getSystemThemes();
		if (isset($systemThemes[$themeName])) {
			throw new ThemeAlreadyExistsException($themeName);
		}

		$appDataThemesFolder = $this->fileService->getAppDataFolder(PicoService::DIR_THEMES);
		$appDataThemesFolder->sync(FolderInterface::SYNC_SHALLOW);

		try {
			$appDataThemeFolder = $appDataThemesFolder->getFolder($themeName);
		} catch (NotFoundException $e) {
			throw new ThemeNotFoundException($themeName, $e);
		}

		$theme = $this->publishTheme($appDataThemeFolder, Theme::TYPE_CUSTOM);

		$themes = $this->getCustomThemes();
		$themes[$themeName] = $theme->toArray();
		$this->setCustomThemes($themes);

		return $theme;
	}

	/**
	 * @param array[] $themes
	 */
	private function setSystemThemes(array $themes): void
	{
		if ($this->stagedSystemThemes !== null) {
			$this->stagedSystemThemes = $themes;
		} else {
			$this->configService->setAppValue(ConfigService::SYSTEM_THEMES, json_encode($themes));
		}
	}

	/**
	 * @param array[] $themes
	 */
	private function setCustomThemes(array $themes): void
	{
		if ($this->stagedCustomThemes !== null) {
			$this->stagedCustomThemes = $themes;
		} else {
			$this->configService->setAppValue(ConfigService::CUSTOM_THEMES, json_encode($themes));
		}
	}

	/**
	 * Publishes a theme.
	 *
	 * Within a batch (see startPublishing()) the theme is copied to the batch's staging folder. Otherwise
	 * the published themes are copied to a new folder together with the new theme, and only then the new
	 * folder replaces the published one. Page requests thus never see a missing or incomplete folder.
	 *
	 * @param FolderInterface $themeSourceFolder
	 * @param int             $themeType
	 *
	 * @return Theme
	 * @throws ThemeAlreadyExistsException
	 */
	private function publishTheme(FolderInterface $themeSourceFolder, int $themeType): Theme
	{
		if ($this->stagingFolder !== null) {
			return $this->copyThemeTo($themeSourceFolder, $themeType, $this->stagingFolder);
		}

		$this->removeOldThemesFolders();
		$stagingFolder = $this->createStagingFolder(true);

		try {
			$theme = $this->copyThemeTo($themeSourceFolder, $themeType, $stagingFolder);
		} catch (\Throwable $e) {
			$this->discardStagingFolder($stagingFolder);
			throw $e;
		}

		$this->switchThemesFolder($stagingFolder);
		return $theme;
	}

	/**
	 * @param FolderInterface $themeSourceFolder
	 * @param int             $themeType
	 * @param LocalFolder     $targetFolder
	 *
	 * @return Theme
	 * @throws ThemeAlreadyExistsException
	 */
	private function copyThemeTo(FolderInterface $themeSourceFolder, int $themeType, LocalFolder $targetFolder): Theme
	{
		/** @var LocalFolder $publicThemesFolder */
		$publicThemesFolder = $targetFolder->fakeRoot();

		$themeName = $themeSourceFolder->getName();
		$themeSourceFolder->sync();

		try {
			$publicThemesFolder->getFolder($themeName);
			throw new ThemeAlreadyExistsException($themeName);
		} catch (NotFoundException $e) {
			// in fact we want the theme not to exist yet
		}

		/** @var LocalFolder $themeFolder */
		$themeFolder = $themeSourceFolder->copy($publicThemesFolder);
		return $this->themeFactory->create($themeFolder, $themeType);
	}

	/**
	 * Starts publishing all themes anew.
	 *
	 * Themes published until finishPublishing() go to a new, empty folder and are registered in place of
	 * the current ones. Page requests are answered from the current themes meanwhile.
	 */
	public function startPublishing(): void
	{
		if ($this->stagingFolder !== null) {
			throw new \LogicException('Publishing Pico CMS themes has been started already');
		}

		$this->removeOldThemesFolders();
		$this->stagingFolder = $this->createStagingFolder(false);
		$this->stagedSystemThemes = [];
		$this->stagedCustomThemes = [];
	}

	/**
	 * Makes the themes published since startPublishing() the published themes.
	 */
	public function finishPublishing(): void
	{
		if ($this->stagingFolder === null) {
			throw new \LogicException('Publishing Pico CMS themes has not been started');
		}

		$stagingFolder = $this->stagingFolder;
		$systemThemes = $this->stagedSystemThemes;
		$customThemes = $this->stagedCustomThemes;

		$this->stagingFolder = null;
		$this->stagedSystemThemes = null;
		$this->stagedCustomThemes = null;

		$this->switchThemesFolder($stagingFolder);
		$this->setSystemThemes($systemThemes);
		$this->setCustomThemes($customThemes);
	}

	/**
	 * Drops the themes published since startPublishing(), leaving the published themes as they are.
	 */
	public function abortPublishing(): void
	{
		if ($this->stagingFolder === null) {
			return;
		}

		$stagingFolder = $this->stagingFolder;

		$this->stagingFolder = null;
		$this->stagedSystemThemes = null;
		$this->stagedCustomThemes = null;

		$this->discardStagingFolder($stagingFolder);
	}

	/**
	 * Creates a new folder next to the published themes folder to publish themes into.
	 *
	 * @param bool $copyPublished whether to copy the currently published themes into the new folder
	 *
	 * @return LocalFolder
	 */
	protected function createStagingFolder(bool $copyPublished): LocalFolder
	{
		$themesBaseFolder = $this->fileService->getPublicFolder(PicoService::DIR_THEMES);

		/** @var LocalFolder $stagingFolder */
		$stagingFolder = $themesBaseFolder->newFolder($this->miscService->getRandom());

		if ($copyPublished) {
			try {
				$themesFolder = $this->getPublishedThemesFolder();
			} catch (NotFoundException $e) {
				$themesFolder = null;
			}

			try {
				if ($themesFolder !== null) {
					foreach ($themesFolder->listing() as $node) {
						$node->copy($stagingFolder);
					}
				}
			} catch (\Throwable $e) {
				$this->discardStagingFolder($stagingFolder);
				throw $e;
			}
		}

		return $stagingFolder;
	}

	/**
	 * @param LocalFolder $stagingFolder
	 */
	protected function discardStagingFolder(LocalFolder $stagingFolder): void
	{
		$stagingFolder->delete();
	}

	/**
	 * Makes a completely filled folder the published themes folder.
	 *
	 * The previously published folder is kept, so that page requests which still use the old themes ETag
	 * are answered from the old themes; it is removed when the next publish starts.
	 *
	 * @param LocalFolder $themesFolder
	 */
	private function switchThemesFolder(LocalFolder $themesFolder): void
	{
		$this->configService->setAppValue(ConfigService::THEMES_ETAG, $themesFolder->getName());
	}

	/**
	 * Removes all folders next to the published themes folder, i.e. the previously published folder and leftovers.
	 *
	 * Called when a publish starts, so that at most the current and the previous folder exist afterwards.
	 */
	private function removeOldThemesFolders(): void
	{
		$themesETag = $this->configService->getAppValue(ConfigService::THEMES_ETAG);

		$themesBaseFolder = $this->fileService->getPublicFolder(PicoService::DIR_THEMES);
		foreach ($themesBaseFolder->listing() as $node) {
			if ($node->getName() !== $themesETag) {
				try {
					$node->delete();
				} catch (NotFoundException $e) {
					// deleted concurrently
				}
			}
		}
	}

	/**
	 * @param string $themeName
	 *
	 * @throws ThemeNotFoundException
	 */
	public function depublishCustomTheme(string $themeName): void
	{
		if (!$themeName) {
			throw new ThemeNotFoundException($themeName);
		}

		try {
			$this->getThemesFolder()->getFolder($themeName)->delete();
		} catch (NotFoundException $e) {
			throw new ThemeNotFoundException($themeName, $e);
		}

		$customThemes = $this->getCustomThemes();
		unset($customThemes[$themeName]);
		$this->configService->setAppValue(ConfigService::CUSTOM_THEMES, json_encode($customThemes));
	}

	/**
	 * @param string $baseThemeName
	 * @param string $themeName
	 *
	 * @return Theme
	 * @throws ThemeNotFoundException
	 * @throws ThemeAlreadyExistsException
	 */
	public function copyTheme(string $baseThemeName, string $themeName): Theme
	{
		if (!$baseThemeName) {
			throw new ThemeNotFoundException($baseThemeName);
		} elseif (!$themeName) {
			throw new ThemeNotFoundException($themeName);
		}

		$systemThemes = $this->getSystemThemes();
		$customThemes = $this->getCustomThemes();

		if (isset($systemThemes[$themeName]) || isset($customThemes[$themeName])) {
			throw new ThemeAlreadyExistsException($themeName);
		}

		try {
			$baseThemeFolder = $this->getThemesFolder()->getFolder($baseThemeName);
		} catch (NotFoundException $e) {
			throw new ThemeNotFoundException($baseThemeName, $e);
		}

		try {
			$appDataThemesFolder = $this->fileService->getAppDataFolder(PicoService::DIR_THEMES);
			$baseThemeFolder->copy($appDataThemesFolder, $themeName);
		} catch (AlreadyExistsException $e) {
			throw new ThemeAlreadyExistsException($themeName, $e);
		}

		return $this->publishCustomTheme($themeName);
	}

	/**
	 * Returns the published themes folder.
	 *
	 * This never creates a folder nor changes the themes ETag; publishing themes does.
	 *
	 * @return LocalFolder
	 * @throws NotFoundException
	 */
	public function getThemesFolder(): LocalFolder
	{
		/** @var LocalFolder $themesFolder */
		$themesFolder = $this->getPublishedThemesFolder()->fakeRoot();
		return $themesFolder;
	}

	/**
	 * @return LocalFolder
	 * @throws NotFoundException
	 */
	protected function getPublishedThemesFolder(): LocalFolder
	{
		$themesETag = $this->configService->getAppValue(ConfigService::THEMES_ETAG);
		if (!$themesETag) {
			throw new NotFoundException();
		}

		try {
			/** @var LocalFolder $themesFolder */
			$themesFolder = $this->fileService->getPublicFolder(PicoService::DIR_THEMES)->getFolder($themesETag);
			return $themesFolder;
		} catch (InvalidPathException $e) {
			throw new NotFoundException();
		}
	}

	/**
	 * @return string
	 */
	public function getThemesPath(): string
	{
		$appPath = Application::getAppPath() . '/';
		$themesPath = 'appdata_public/' . PicoService::DIR_THEMES . '/';
		$themesETag = $this->configService->getAppValue(ConfigService::THEMES_ETAG);
		return $appPath . $themesPath . ($themesETag ? $themesETag . '/' : '');
	}

	/**
	 * @return string
	 */
	public function getThemesUrl(): string
	{
		$appWebPath = Application::getAppWebPath() . '/';
		$themesPath = 'appdata_public/' . PicoService::DIR_THEMES . '/';
		$themesETag = $this->configService->getAppValue(ConfigService::THEMES_ETAG);
		return $appWebPath . $themesPath . ($themesETag ? $themesETag . '/' : '');
	}
}
