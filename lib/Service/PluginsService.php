<?php
/**
 * CMS Pico - Create websites using Pico CMS for Nextcloud.
 *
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
use OCA\CMSPico\Exceptions\PluginAlreadyExistsException;
use OCA\CMSPico\Exceptions\PluginNotFoundException;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\LocalFolder;
use OCA\CMSPico\Model\DummyPluginFile;
use OCA\CMSPico\Model\Plugin;
use OCA\CMSPico\Model\PluginFactory;
use OCP\Files\AlreadyExistsException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;

class PluginsService
{
	private ConfigService $configService;
	private FileService $fileService;
	private MiscService $miscService;
	private PluginFactory $pluginFactory;

	/** @var LocalFolder|null folder a running batch publishes into, see startPublishing() */
	private ?LocalFolder $stagingFolder = null;

	/** @var array[]|null system plugins of a running batch, see startPublishing() */
	private ?array $stagedSystemPlugins = null;

	/** @var array[]|null custom plugins of a running batch, see startPublishing() */
	private ?array $stagedCustomPlugins = null;

	public function __construct(
		ConfigService $configService,
		FileService $fileService,
		MiscService $miscService,
		PluginFactory $pluginFactory
	) {
		$this->configService = $configService;
		$this->fileService = $fileService;
		$this->miscService = $miscService;
		$this->pluginFactory = $pluginFactory;
	}

	/**
	 * @return array[]
	 */
	public function getPlugins(): array
	{
		return $this->getSystemPlugins() + $this->getCustomPlugins();
	}

	/**
	 * @return array[]
	 */
	public function getSystemPlugins(): array
	{
		if ($this->stagedSystemPlugins !== null) {
			return $this->stagedSystemPlugins;
		}

		$json = $this->configService->getAppValue(ConfigService::SYSTEM_PLUGINS);
		return $json ? json_decode($json, true) : [];
	}

	/**
	 * @return array[]
	 */
	public function getCustomPlugins(): array
	{
		if ($this->stagedCustomPlugins !== null) {
			return $this->stagedCustomPlugins;
		}

		$json = $this->configService->getAppValue(ConfigService::CUSTOM_PLUGINS);
		return $json ? json_decode($json, true) : [];
	}

	/**
	 * @return string[]
	 */
	public function getNewCustomPlugins(): array
	{
		$appDataPluginsFolder = $this->fileService->getAppDataFolder(PicoService::DIR_PLUGINS);
		$appDataPluginsFolder->sync(FolderInterface::SYNC_SHALLOW);

		$currentPlugins = $this->getPlugins();

		$newCustomPlugins = [];
		foreach ($appDataPluginsFolder as $pluginFolder) {
			$pluginName = $pluginFolder->getName();
			if ($pluginFolder->isFolder() && !isset($currentPlugins[$pluginName])) {
				$newCustomPlugins[] = $pluginName;
			}
		}

		return $newCustomPlugins;
	}

	/**
	 * @param string $pluginName
	 *
	 * @return Plugin
	 * @throws PluginNotFoundException
	 * @throws PluginAlreadyExistsException
	 */
	public function publishSystemPlugin(string $pluginName): Plugin
	{
		if (!$pluginName) {
			throw new PluginNotFoundException($pluginName);
		}

		$systemPluginsFolder = $this->fileService->getSystemFolder(PicoService::DIR_PLUGINS);
		$systemPluginsFolder->sync(FolderInterface::SYNC_SHALLOW);

		try {
			$systemPluginFolder = $systemPluginsFolder->getFolder($pluginName);
		} catch (NotFoundException $e) {
			throw new PluginNotFoundException($pluginName, $e);
		}

		$plugin = $this->publishPlugin($systemPluginFolder, Plugin::TYPE_SYSTEM);

		$plugins = $this->getSystemPlugins();
		$plugins[$pluginName] = $plugin->toArray();
		$this->setSystemPlugins($plugins);

		return $plugin;
	}

	/**
	 * @param string $pluginName
	 *
	 * @return Plugin
	 * @throws PluginNotFoundException
	 * @throws PluginAlreadyExistsException
	 */
	public function publishCustomPlugin(string $pluginName): Plugin
	{
		if (!$pluginName) {
			throw new PluginNotFoundException($pluginName);
		}

		$systemPlugins = $this->getSystemPlugins();
		if (isset($systemPlugins[$pluginName])) {
			throw new PluginAlreadyExistsException($pluginName);
		}

		$appDataPluginsFolder = $this->fileService->getAppDataFolder(PicoService::DIR_PLUGINS);
		$appDataPluginsFolder->sync(FolderInterface::SYNC_SHALLOW);

		try {
			$appDataPluginFolder = $appDataPluginsFolder->getFolder($pluginName);
		} catch (NotFoundException $e) {
			throw new PluginNotFoundException($pluginName, $e);
		}

		$plugin = $this->publishPlugin($appDataPluginFolder, Plugin::TYPE_CUSTOM);

		$plugins = $this->getCustomPlugins();
		$plugins[$pluginName] = $plugin->toArray();
		$this->setCustomPlugins($plugins);

		return $plugin;
	}

	/**
	 * @param array[] $plugins
	 */
	private function setSystemPlugins(array $plugins): void
	{
		if ($this->stagedSystemPlugins !== null) {
			$this->stagedSystemPlugins = $plugins;
		} else {
			$this->configService->setAppValue(ConfigService::SYSTEM_PLUGINS, json_encode($plugins));
		}
	}

	/**
	 * @param array[] $plugins
	 */
	private function setCustomPlugins(array $plugins): void
	{
		if ($this->stagedCustomPlugins !== null) {
			$this->stagedCustomPlugins = $plugins;
		} else {
			$this->configService->setAppValue(ConfigService::CUSTOM_PLUGINS, json_encode($plugins));
		}
	}

	/**
	 * Publishes a plugin.
	 *
	 * Within a batch (see startPublishing()) the plugin is copied to the batch's staging folder. Otherwise
	 * the published plugins are copied to a new folder together with the new plugin, and only then the new
	 * folder replaces the published one. Page requests thus never see a missing or incomplete folder.
	 *
	 * @param FolderInterface $pluginSourceFolder
	 * @param int             $pluginType
	 *
	 * @return Plugin
	 * @throws PluginAlreadyExistsException
	 */
	private function publishPlugin(FolderInterface $pluginSourceFolder, int $pluginType): Plugin
	{
		if ($this->stagingFolder !== null) {
			return $this->copyPluginTo($pluginSourceFolder, $pluginType, $this->stagingFolder);
		}

		$this->removeOldPluginsFolders();
		$stagingFolder = $this->createStagingFolder(true);

		try {
			$plugin = $this->copyPluginTo($pluginSourceFolder, $pluginType, $stagingFolder);
		} catch (\Throwable $e) {
			$this->discardStagingFolder($stagingFolder);
			throw $e;
		}

		$this->switchPluginsFolder($stagingFolder);
		return $plugin;
	}

	/**
	 * @param FolderInterface $pluginSourceFolder
	 * @param int             $pluginType
	 * @param LocalFolder     $targetFolder
	 *
	 * @return Plugin
	 * @throws PluginAlreadyExistsException
	 */
	private function copyPluginTo(FolderInterface $pluginSourceFolder, int $pluginType, LocalFolder $targetFolder): Plugin
	{
		/** @var LocalFolder $publicPluginsFolder */
		$publicPluginsFolder = $targetFolder->fakeRoot();

		$pluginName = $pluginSourceFolder->getName();
		$pluginSourceFolder->sync();

		try {
			$publicPluginsFolder->getFolder($pluginName);
			throw new PluginAlreadyExistsException($pluginName);
		} catch (NotFoundException $e) {
			// in fact we want the plugin not to exist yet
		}

		/** @var LocalFolder $pluginFolder */
		$pluginFolder = $pluginSourceFolder->copy($publicPluginsFolder);
		return $this->pluginFactory->create($pluginFolder, $pluginType);
	}

	/**
	 * Starts publishing all plugins anew.
	 *
	 * Plugins published until finishPublishing() go to a new, empty folder and are registered in place of
	 * the current ones. Page requests are answered from the current plugins meanwhile.
	 */
	public function startPublishing(): void
	{
		if ($this->stagingFolder !== null) {
			throw new \LogicException('Publishing Pico CMS plugins has been started already');
		}

		$this->removeOldPluginsFolders();
		$this->stagingFolder = $this->createStagingFolder(false);
		$this->stagedSystemPlugins = [];
		$this->stagedCustomPlugins = [];
	}

	/**
	 * Makes the plugins published since startPublishing() the published plugins.
	 */
	public function finishPublishing(): void
	{
		if ($this->stagingFolder === null) {
			throw new \LogicException('Publishing Pico CMS plugins has not been started');
		}

		$stagingFolder = $this->stagingFolder;
		$systemPlugins = $this->stagedSystemPlugins;
		$customPlugins = $this->stagedCustomPlugins;

		$this->stagingFolder = null;
		$this->stagedSystemPlugins = null;
		$this->stagedCustomPlugins = null;

		$this->switchPluginsFolder($stagingFolder);
		$this->setSystemPlugins($systemPlugins);
		$this->setCustomPlugins($customPlugins);
	}

	/**
	 * Drops the plugins published since startPublishing(), leaving the published plugins as they are.
	 */
	public function abortPublishing(): void
	{
		if ($this->stagingFolder === null) {
			return;
		}

		$stagingFolder = $this->stagingFolder;

		$this->stagingFolder = null;
		$this->stagedSystemPlugins = null;
		$this->stagedCustomPlugins = null;

		$this->discardStagingFolder($stagingFolder);
	}

	/**
	 * Creates a new folder next to the published plugins folder to publish plugins into.
	 *
	 * @param bool $copyPublished whether to copy the currently published plugins into the new folder
	 *
	 * @return LocalFolder
	 */
	protected function createStagingFolder(bool $copyPublished): LocalFolder
	{
		$pluginsBaseFolder = $this->fileService->getPublicFolder(PicoService::DIR_PLUGINS);

		/** @var LocalFolder $stagingFolder */
		$stagingFolder = $pluginsBaseFolder->newFolder($this->miscService->getRandom());

		if ($copyPublished) {
			try {
				$pluginsFolder = $this->getPublishedPluginsFolder();
			} catch (NotFoundException $e) {
				$pluginsFolder = null;
			}

			try {
				if ($pluginsFolder !== null) {
					foreach ($pluginsFolder->listing() as $node) {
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
	 * Makes a completely filled folder the published plugins folder.
	 *
	 * The previously published folder is kept, so that page requests which still use the old plugins ETag
	 * are answered from the old plugins; it is removed when the next publish starts.
	 *
	 * @param LocalFolder $pluginsFolder
	 */
	private function switchPluginsFolder(LocalFolder $pluginsFolder): void
	{
		$this->configService->setAppValue(ConfigService::PLUGINS_ETAG, $pluginsFolder->getName());
	}

	/**
	 * Removes all folders next to the published plugins folder, i.e. the previously published folder and leftovers.
	 *
	 * Called when a publish starts, so that at most the current and the previous folder exist afterwards.
	 */
	private function removeOldPluginsFolders(): void
	{
		$pluginsETag = $this->configService->getAppValue(ConfigService::PLUGINS_ETAG);

		$pluginsBaseFolder = $this->fileService->getPublicFolder(PicoService::DIR_PLUGINS);
		foreach ($pluginsBaseFolder->listing() as $node) {
			if ($node->getName() !== $pluginsETag) {
				try {
					$node->delete();
				} catch (NotFoundException $e) {
					// deleted concurrently
				}
			}
		}
	}

	/**
	 * @param string $pluginName
	 *
	 * @throws PluginNotFoundException
	 */
	public function depublishCustomPlugin(string $pluginName): void
	{
		if (!$pluginName) {
			throw new PluginNotFoundException($pluginName);
		}

		try {
			$this->getPluginsFolder()->getFolder($pluginName)->delete();
		} catch (NotFoundException $e) {
			throw new PluginNotFoundException($pluginName, $e);
		}

		$customPlugins = $this->getCustomPlugins();
		unset($customPlugins[$pluginName]);
		$this->configService->setAppValue(ConfigService::CUSTOM_PLUGINS, json_encode($customPlugins));
	}

	/**
	 * @param string $pluginName
	 *
	 * @return Plugin
	 * @throws PluginNotFoundException
	 * @throws PluginAlreadyExistsException
	 */
	public function copyDummyPlugin(string $pluginName): Plugin
	{
		if (!$pluginName) {
			throw new PluginNotFoundException($pluginName);
		}

		$systemPlugins = $this->getSystemPlugins();
		$customPlugins = $this->getCustomPlugins();

		if (isset($systemPlugins[$pluginName]) || isset($customPlugins[$pluginName])) {
			throw new PluginAlreadyExistsException($pluginName);
		}

		$systemPluginsFolder = $this->fileService->getSystemFolder(PicoService::DIR_PLUGINS);
		$appDataPluginsFolder = $this->fileService->getAppDataFolder(PicoService::DIR_PLUGINS);

		try {
			$basePluginFile = $systemPluginsFolder->getFile('DummyPlugin.php');
		} catch (NotFoundException $e) {
			throw new PluginNotFoundException('DummyPlugin', $e);
		}

		try {
			$pluginFile = new DummyPluginFile($pluginName, $basePluginFile);
			$pluginFolder = $appDataPluginsFolder->newFolder($pluginName);
			$pluginFile->copy($pluginFolder);
		} catch (InvalidPathException $e) {
			throw new PluginNotFoundException($pluginName, $e);
		} catch (AlreadyExistsException $e) {
			throw new PluginAlreadyExistsException($pluginName, $e);
		}

		return $this->publishCustomPlugin($pluginName);
	}

	/**
	 * Returns the published plugins folder.
	 *
	 * This never creates a folder nor changes the plugins ETag; publishing plugins does.
	 *
	 * @return LocalFolder
	 * @throws NotFoundException
	 */
	public function getPluginsFolder(): LocalFolder
	{
		/** @var LocalFolder $pluginsFolder */
		$pluginsFolder = $this->getPublishedPluginsFolder()->fakeRoot();
		return $pluginsFolder;
	}

	/**
	 * @return LocalFolder
	 * @throws NotFoundException
	 */
	protected function getPublishedPluginsFolder(): LocalFolder
	{
		$pluginsETag = $this->configService->getAppValue(ConfigService::PLUGINS_ETAG);
		if (!$pluginsETag) {
			throw new NotFoundException();
		}

		try {
			/** @var LocalFolder $pluginsFolder */
			$pluginsFolder = $this->fileService->getPublicFolder(PicoService::DIR_PLUGINS)->getFolder($pluginsETag);
			return $pluginsFolder;
		} catch (InvalidPathException $e) {
			throw new NotFoundException();
		}
	}

	/**
	 * @return string
	 */
	public function getPluginsPath(): string
	{
		$appPath = Application::getAppPath() . '/';
		$pluginsPath = 'appdata_public/' . PicoService::DIR_PLUGINS . '/';
		$pluginsETag = $this->configService->getAppValue(ConfigService::PLUGINS_ETAG);
		return $appPath . $pluginsPath . ($pluginsETag ? $pluginsETag . '/' : '');
	}

	/**
	 * @return string
	 */
	public function getPluginsUrl(): string
	{
		$appWebPath = Application::getAppWebPath() . '/';
		$pluginsPath = 'appdata_public/' . PicoService::DIR_PLUGINS . '/';
		$pluginsETag = $this->configService->getAppValue(ConfigService::PLUGINS_ETAG);
		return $appWebPath . $pluginsPath . ($pluginsETag ? $pluginsETag . '/' : '');
	}
}
