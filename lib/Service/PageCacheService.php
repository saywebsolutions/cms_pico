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

use OCA\CMSPico\Model\WebsiteCore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;

/**
 * Caches rendered pages of public websites for anonymous visitors.
 *
 * The cache key contains the website folder's etag plus every app setting
 * that influences the rendered HTML, so entries invalidate themselves when
 * content, themes, plugins or relevant configuration change. For a manual
 * flush, change the `page_cache_salt` app setting - it is part of every key,
 * so any new value invalidates all cached pages at once.
 *
 * Rendered pages carry nothing that differs per request (the default theme
 * has no inline code that needs a CSP nonce), so a hit returns the stored
 * body unchanged: the same page is byte for byte the same for every
 * anonymous visitor, and a cache in front of Nextcloud can keep it (see
 * HttpCacheService). Whether it may is stored with the entry.
 *
 * A page rendered while a page of the website is scheduled for later expires when that page gets
 * published, so lists show it and its address stops answering 404 right away.
 */
class PageCacheService
{
	/** @var int Upper bound for entry lifetime; freshness comes from the etag-based key */
	private const CACHE_TTL = 86400;

	/** @var string Content type of pages, and of entries stored without one */
	private const DEFAULT_CONTENT_TYPE = 'text/html; charset=utf-8';

	private ICache $cache;
	private IRequest $request;
	private ConfigService $configService;
	private WebsitesService $websitesService;
	private ?ITimeFactory $timeFactory;

	/**
	 * The last lookup of get(): its arguments and its key (null if not cacheable).
	 * set() stores under that key, so a page is cached under the key computed
	 * before it was rendered.
	 *
	 * @var array{0: array, 1: string|null}|null
	 */
	private ?array $lookup = null;

	public function __construct(
		ICacheFactory $cacheFactory,
		IRequest $request,
		ConfigService $configService,
		WebsitesService $websitesService,
		?ITimeFactory $timeFactory = null
	) {
		$this->cache = $cacheFactory->createDistributed('cms_pico.pages');
		$this->request = $request;
		$this->configService = $configService;
		$this->websitesService = $websitesService;
		$this->timeFactory = $timeFactory;
	}

	/**
	 * Returns the current timestamp.
	 *
	 * @return int
	 */
	private function getTime(): int
	{
		return ($this->timeFactory !== null) ? $this->timeFactory->getTime() : time();
	}

	/**
	 * Returns the cached page, or null on a miss or non-cacheable request.
	 *
	 * @param string      $site
	 * @param string      $page
	 * @param string|null $viewer
	 * @param bool        $proxyRequest
	 *
	 * Entries stored before content types were cached are returned as HTML. Entries past their
	 * expiry time (see set()) are misses. Entries stored without the HTTP cacheability are not
	 * HTTP-cacheable.
	 *
	 * @return array{html: string, notFound: bool, contentType: string, httpCacheable: bool, expires: int|null}|null
	 */
	public function get(string $site, string $page, ?string $viewer, bool $proxyRequest): ?array
	{
		$key = $this->getKey($site, $page, $viewer, $proxyRequest);
		$this->lookup = [ [ $site, $page, $viewer, $proxyRequest ], $key ];
		if ($key === null) {
			return null;
		}

		$data = $this->cache->get($key);
		if (!is_array($data) || !isset($data['html'], $data['notFound']) || !is_string($data['html'])) {
			return null;
		}
		if (array_key_exists('nonce', $data)) {
			// stored by an older version, with inline code that needed the nonce of its request
			return null;
		}
		if (isset($data['expires']) && is_int($data['expires']) && ($this->getTime() >= $data['expires'])) {
			return null;
		}

		return [
			'html' => $data['html'],
			'notFound' => $data['notFound'],
			'contentType' => (isset($data['contentType']) && is_string($data['contentType']))
				? $data['contentType']
				: self::DEFAULT_CONTENT_TYPE,
			'httpCacheable' => ($data['httpCacheable'] ?? false) === true,
			'expires' => (isset($data['expires']) && is_int($data['expires'])) ? $data['expires'] : null,
		];
	}

	/**
	 * Stores a rendered page; no-op for non-cacheable requests.
	 *
	 * Uses the key computed by the preceding get() for the same arguments.
	 *
	 * @param string      $site
	 * @param string      $page
	 * @param string|null $viewer
	 * @param bool        $proxyRequest
	 * @param string      $html
	 * @param bool        $notFound
	 * @param string      $contentType
	 * @param int|null    $expiresAt   time the entry must not be served from anymore (the next time a
	 *                                 scheduled page gets published), null for none
	 * @param bool        $httpCacheable whether a cache in front of Nextcloud may keep the page
	 *                                   (see PicoPage::isHttpCacheable())
	 */
	public function set(
		string $site,
		string $page,
		?string $viewer,
		bool $proxyRequest,
		string $html,
		bool $notFound,
		string $contentType = self::DEFAULT_CONTENT_TYPE,
		?int $expiresAt = null,
		bool $httpCacheable = false
	): void {
		// store under the key the lookup used: if the content changed while the page was
		// rendered, the entry lands under the old etag's key, where no later lookup goes
		[ $lookup, $key ] = $this->lookup ?? [ null, null ];
		$this->lookup = null;
		if ($lookup !== [ $site, $page, $viewer, $proxyRequest ]) {
			$key = $this->getKey($site, $page, $viewer, $proxyRequest);
		}
		if ($key === null) {
			return;
		}

		$this->cache->set($key, [
			'html' => $html,
			'notFound' => $notFound,
			'contentType' => $contentType,
			'expires' => $expiresAt,
			'httpCacheable' => $httpCacheable,
		], ($expiresAt !== null) ? max(1, min(self::CACHE_TTL, $expiresAt - $this->getTime())) : self::CACHE_TTL);
	}

	/**
	 * Returns the cache key, or null if the request must not be cached.
	 *
	 * Only anonymous GET requests without a query string for public
	 * websites are cacheable; everything else takes the regular render
	 * path (which enforces access control).
	 *
	 * @param string      $site
	 * @param string      $page
	 * @param string|null $viewer
	 * @param bool        $proxyRequest
	 *
	 * @return string|null
	 */
	private function getKey(string $site, string $page, ?string $viewer, bool $proxyRequest): ?string
	{
		if ($this->configService->getAppValue(ConfigService::PAGE_CACHE) !== '1') {
			return null;
		}
		if ($viewer !== null) {
			return null;
		}
		if ($this->request->getMethod() !== 'GET') {
			return null;
		}
		if (strpos($this->request->getRequestUri(), '?') !== false) {
			return null;
		}

		try {
			$website = $this->websitesService->getWebsiteFromSite($site);
			if ($website->getType() !== WebsiteCore::TYPE_PUBLIC) {
				return null;
			}

			$websiteEtag = $website->getWebsiteFolder()->getOCNode()->getEtag();
		} catch (\Exception $e) {
			return null;
		}

		return 'page.' . md5(json_encode([
			$site,
			$page,
			$proxyRequest,
			$websiteEtag,
			$website->getName(),
			$website->getTheme(),
			$this->configService->getAppValue(ConfigService::THEMES_ETAG),
			$this->configService->getAppValue(ConfigService::PLUGINS_ETAG),
			$this->configService->getAppValue(ConfigService::LINK_MODE),
			$this->configService->getAppValue(ConfigService::COMMENTS_URL),
			$this->configService->getAppValue(ConfigService::CUSTOM_DOMAINS),
			$this->configService->getAppValue(ConfigService::PAGE_CACHE_SALT),
		]));
	}
}
