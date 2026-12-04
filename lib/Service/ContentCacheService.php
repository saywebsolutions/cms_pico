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

namespace OCA\CMSPico\Service;

use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Caches the raw content and the purified front matter of single content files in Nextcloud's
 * distributed cache, so a render doesn't read and purify every unchanged file of a website again.
 *
 * Pico builds the key parts (website id and folder, file path, file version); the app version is added
 * here, so an update of the app invalidates every entry. Only the content of a file and its meta are
 * cached: what a visitor may see (drafts, publish times, access rules, ...) is decided on every request.
 *
 * Without a memory cache (Nextcloud's null cache) the service is disabled and Pico reads every file
 * like before.
 */
class ContentCacheService
{
	/** @var int lifetime of an entry; freshness comes from the file version in the key */
	private const CACHE_TTL = 7 * 86400;

	/** @var string app config key of the installed app version (set by Nextcloud) */
	private const INSTALLED_VERSION = 'installed_version';

	private ?ICache $cache = null;

	private ConfigService $configService;

	private ?string $appVersion = null;

	public function __construct(ICacheFactory $cacheFactory, ConfigService $configService)
	{
		if ($cacheFactory->isAvailable()) {
			$this->cache = $cacheFactory->createDistributed('cms_pico.content');
		}

		$this->configService = $configService;
	}

	/**
	 * Returns whether a memory cache is available.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool
	{
		return $this->cache !== null;
	}

	/**
	 * Returns the cached entry, or null.
	 *
	 * @param array $keyParts
	 *
	 * @return array|null
	 */
	public function get(array $keyParts): ?array
	{
		if ($this->cache === null) {
			return null;
		}

		$entry = $this->cache->get($this->getKey($keyParts));
		return is_array($entry) ? $entry : null;
	}

	/**
	 * Stores an entry; entries that wouldn't come back unchanged from the cache (e.g. invalid UTF-8, which
	 * Nextcloud's JSON encoded caches can't store) are left out.
	 *
	 * @param array $keyParts
	 * @param array $entry
	 */
	public function set(array $keyParts, array $entry): void
	{
		if ($this->cache === null) {
			return;
		}

		$json = json_encode($entry);
		if (($json === false) || (json_decode($json, true) !== $entry)) {
			return;
		}

		$this->cache->set($this->getKey($keyParts), $entry, self::CACHE_TTL);
	}

	/**
	 * @param array $keyParts
	 *
	 * @return string
	 */
	private function getKey(array $keyParts): string
	{
		if ($this->appVersion === null) {
			$this->appVersion = $this->configService->getAppValue(self::INSTALLED_VERSION);
		}

		return 'file.' . hash('sha256', serialize([ $this->appVersion, $keyParts ]));
	}
}
