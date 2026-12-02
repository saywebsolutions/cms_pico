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

namespace OCA\CMSPico\Model;

use OCA\CMSPico\AppInfo\Application;
use OCA\CMSPico\Exceptions\ThemeNotCompatibleException;
use OCA\CMSPico\Exceptions\ThemeNotFoundException;
use OCA\CMSPico\Exceptions\WebsiteForeignOwnerException;
use OCA\CMSPico\Exceptions\WebsiteInvalidDataException;
use OCA\CMSPico\Exceptions\WebsiteInvalidFilesystemException;
use OCA\CMSPico\Exceptions\WebsiteInvalidOwnerException;
use OCA\CMSPico\Files\StorageFolder;
use OCA\CMSPico\Files\StorageUserFolder;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\ThemesService;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use function OCA\CMSPico\t;

class Website extends WebsiteCore
{
	public const SITE_LENGTH_MIN = 3;
	public const SITE_LENGTH_MAX = 255;
	public const SITE_REGEX = '^[a-z0-9][a-z0-9_-]+[a-z0-9]$';
	public const NAME_LENGTH_MIN = 3;
	public const NAME_LENGTH_MAX = 255;

	private IConfig $config;
	private IUserManager $userManager;
	private IGroupManager $groupManager;
	private IURLGenerator $urlGenerator;
	private ConfigService $configService;
	private ThemesService $themesService;
	private MiscService $miscService;
	private ?StorageFolder $folder = null;

	public function __construct(
		?array $data,
		IConfig $config,
		IUserManager $userManager,
		IGroupManager $groupManager,
		IURLGenerator $urlGenerator,
		ConfigService $configService,
		ThemesService $themesService,
		MiscService $miscService
	) {
		$this->config = $config;
		$this->userManager = $userManager;
		$this->groupManager = $groupManager;
		$this->urlGenerator = $urlGenerator;
		$this->configService = $configService;
		$this->themesService = $themesService;
		$this->miscService = $miscService;

		parent::__construct($data);
	}

	public function getOptionsJSON(): string
	{
		return json_encode($this->getOptions());
	}

	public function getTimeZone(): string
	{
		$serverTimeZone = date_default_timezone_get() ?: 'UTC';
		return $this->config->getUserValue($this->getUserId(), 'core', 'timezone', $serverTimeZone);
	}

	/**
	 * @param string[] $groupAccess
	 * @return $this
	 */
	public function setGroupAccess(array $groupAccess): self
	{
		foreach ($groupAccess as $group) {
			if (!$this->groupManager->groupExists($group)) {
				throw new \UnexpectedValueException();
			}
		}

		$this->setOption('group_access', $groupAccess ?: null);
		return $this;
	}

	/**
	 * @return string[]
	 */
	public function getGroupAccess(): array
	{
		return $this->getOption('group_access') ?? [];
	}

	/**
	 * {@inheritDoc}
	 */
	public function getData(): array
	{
		$data = parent::getData();
		$data['timezone'] = $this->getTimeZone();
		return $data;
	}

	/**
	 * @throws WebsiteInvalidOwnerException
	 */
	public function assertValidOwner(): void
	{
		$user = $this->userManager->get($this->getUserId());
		if ($user === null) {
			throw new WebsiteInvalidOwnerException($this->getSite());
		}
		if (!$user->isEnabled()) {
			throw new WebsiteInvalidOwnerException($this->getSite());
		}
		// Lazy load WebsitesService to avoid circular dependency
		$websitesService = Server::get(\OCA\CMSPico\Service\WebsitesService::class);
		if (!$websitesService->isUserAllowed($this->getUserId())) {
			throw new WebsiteInvalidOwnerException($this->getSite());
		}
	}

	/**
	 * @throws WebsiteInvalidDataException
	 */
	public function assertValidName(): void
	{
		if (strlen($this->getName()) < self::NAME_LENGTH_MIN) {
			$error = t('The name of the website must be longer.');
			throw new WebsiteInvalidDataException($this->getSite(), 'name', $error);
		}
		if (strlen($this->getName()) > self::NAME_LENGTH_MAX) {
			$error = t('The name of the website is too long.');
			throw new WebsiteInvalidDataException($this->getSite(), 'name', $error);
		}
	}

	/**
	 * @throws WebsiteInvalidDataException
	 */
	public function assertValidSite(): void
	{
		if (strlen($this->getSite()) < self::SITE_LENGTH_MIN) {
			$error = t('The identifier of the website must be longer.');
			throw new WebsiteInvalidDataException($this->getSite(), 'site', $error);
		}
		if (strlen($this->getSite()) > self::SITE_LENGTH_MAX) {
			$error = t('The identifier of the website is too long.');
			throw new WebsiteInvalidDataException($this->getSite(), 'site', $error);
		}
		if (preg_match('/' . self::SITE_REGEX . '/', $this->getSite()) !== 1) {
			$error = t('The identifier of the website can only contain lowercase alpha numeric chars.');
			throw new WebsiteInvalidDataException($this->getSite(), 'site', $error);
		}
	}

	/**
	 * @throws WebsiteInvalidDataException
	 */
	public function assertValidPath(): void
	{
		try {
			$path = $this->miscService->normalizePath($this->getPath());
			if ($path === '') {
				throw new InvalidPathException();
			}
		} catch (InvalidPathException $e) {
			$error = t('The path of the website is invalid.');
			throw new WebsiteInvalidDataException($this->getSite(), 'path', $error);
		}

		$userFolder = new StorageUserFolder($this->getUserId());

		try {
			$websiteBaseFolder = $userFolder->getFolder(dirname($path));

			try {
				$websiteFolder = $websiteBaseFolder->getFolder(basename($path));

				if (!$websiteFolder->isLocal()) {
					$error = t('The website\'s path is stored on a non-local storage.');
					throw new WebsiteInvalidDataException($this->getSite(), 'path', $error);
				}
			} catch (NotFoundException $e) {
				if (!$websiteBaseFolder->isLocal()) {
					$error = t('The website\'s path is stored on a non-local storage.');
					throw new WebsiteInvalidDataException($this->getSite(), 'path', $error);
				}
			}
		} catch (InvalidPathException|NotFoundException $e) {
			$error = t('Parent folder of the website\'s path not found.');
			throw new WebsiteInvalidDataException($this->getSite(), 'path', $error);
		}
	}

	/**
	 * @throws ThemeNotFoundException
	 * @throws ThemeNotCompatibleException
	 */
	public function assertValidTheme(): void
	{
		$this->themesService->assertValidTheme($this->getTheme());
	}

	/**
	 * @param string $userId
	 * @throws WebsiteForeignOwnerException
	 */
	public function assertOwnedBy(string $userId): void
	{
		if ($this->getUserId() !== $userId) {
			throw new WebsiteForeignOwnerException($this->getSite());
		}
	}

	/**
	 * @return StorageFolder
	 * @throws WebsiteInvalidFilesystemException
	 */
	public function getWebsiteFolder(): StorageFolder
	{
		if ($this->folder !== null) {
			try {
				// NC doesn't guarantee that mounts are present for the whole request lifetime
				$this->folder->get('');
			} catch (\Exception $e) {
				$this->folder = null;
			}
		}

		if ($this->folder === null) {
			try {
				$userFolder = new StorageUserFolder($this->getUserId());

				$websiteFolder = $userFolder->getFolder($this->getPath());
				$this->folder = $websiteFolder->fakeRoot();
			} catch (InvalidPathException|NotFoundException $e) {
				throw new WebsiteInvalidFilesystemException($this->getSite(), $e);
			}
		}

		return $this->folder;
	}

	/**
	 * @return string
	 * @throws WebsiteInvalidFilesystemException
	 */
	public function getWebsitePath(): string
	{
		try {
			return $this->getWebsiteFolder()->getLocalPath() . '/';
		} catch (InvalidPathException|NotFoundException $e) {
			throw new WebsiteInvalidFilesystemException($this->getSite(), $e);
		}
	}

	public function getWebsiteUrl(bool $proxyRequest = false): string
	{
		if (!$proxyRequest) {
			$route = Application::APP_NAME . '.Pico.getPage';
			$parameters = ['site' => $this->getSite(), 'page' => ''];
			return $this->urlGenerator->linkToRoute($route, $parameters) . '/';
		}

		// websites with a custom domain are served from the domain root: the
		// reverse proxy passes all requests to the pico_proxy routes, so all
		// generated URLs must be relative to the domain root
		if ($this->configService->hasCustomDomain($this->getSite())) {
			return '/';
		}

		return \OC::$WEBROOT . '/sites/' . urlencode($this->getSite()) . '/';
	}

	/**
	 * Returns the canonical (absolute) URL of a page of this website.
	 *
	 * Websites with a custom domain are canonically served from the root of
	 * their first listed domain, all other websites from their Nextcloud URL
	 * under the long route. The result neither depends on the route nor the
	 * host the page was requested through, and never has a query string or
	 * fragment. The page path is encoded the same way as by Pico's link filter.
	 *
	 * @param string $page Pico page ID or request URL, e.g. "blog/index" or "blog/post"
	 *
	 * @return string
	 */
	public function getCanonicalUrl(string $page): string
	{
		$page = preg_replace('/[?#].*$/s', '', $page);
		$page = trim($page, '/');

		// drop "index", just like Pico::getPageUrl()
		if ($page === 'index') {
			$page = '';
		} elseif (substr($page, -6) === '/index') {
			$page = substr($page, 0, -6);
		}

		$pagePath = ($page !== '') ? implode('/', array_map('rawurlencode', explode('/', $page))) : '';

		$domain = $this->configService->getCanonicalDomain($this->getSite());
		if ($domain !== null) {
			return 'https://' . $domain . '/' . $pagePath;
		}

		$route = Application::APP_NAME . '.Pico.getPage';
		$parameters = ['site' => $this->getSite(), 'page' => ''];
		$baseUrl = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute($route, $parameters));

		return rtrim($baseUrl, '/') . '/' . $pagePath;
	}
}
