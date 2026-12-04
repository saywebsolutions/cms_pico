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

use OCA\CMSPico\Http\NotModifiedResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;

/**
 * Lets a shared cache in front of Nextcloud (or a browser) keep the public pages of a website for a short
 * time and check back afterwards, like static files.
 *
 * The freshness time comes from the http_cache_max_age app setting; the validator is an ETag derived from
 * the page's body, which is the same for every anonymous request of the same page. Whether a page may be
 * kept at all is decided by the caller (see PicoPage::isHttpCacheable()); everything else keeps
 * Nextcloud's default "no-cache, no-store, must-revalidate".
 */
class HttpCacheService
{
	private ConfigService $configService;
	private IRequest $request;
	private ITimeFactory $timeFactory;

	public function __construct(ConfigService $configService, IRequest $request, ITimeFactory $timeFactory)
	{
		$this->configService = $configService;
		$this->request = $request;
		$this->timeFactory = $timeFactory;
	}

	/**
	 * Returns the seconds a page may be kept, or 0 if it must not be kept.
	 *
	 * A page rendered while a page of the website is scheduled for later changes by itself when that page
	 * gets published, so it is never fresh beyond that moment.
	 *
	 * @param int|null $nextPublishTime time the next scheduled page gets published, null for none
	 *
	 * @return int
	 */
	public function getMaxAge(?int $nextPublishTime = null): int
	{
		$maxAge = $this->configService->getHttpCacheMaxAge();
		if ($maxAge <= 0) {
			return 0;
		}

		if ($nextPublishTime !== null) {
			$maxAge = min($maxAge, $nextPublishTime - $this->timeFactory->getTime());
		}

		return max(0, $maxAge);
	}

	/**
	 * Adds the cache headers and the ETag of the body to a response; answers 304 Not Modified (with the same
	 * headers and no body) if the request's If-None-Match matches.
	 *
	 * @param Response $response
	 * @param string   $body
	 * @param int      $maxAge seconds, see getMaxAge(); must be > 0
	 *
	 * @return Response
	 */
	public function apply(Response $response, string $body, int $maxAge): Response
	{
		$etag = sha1($body);

		$response->addHeader('Cache-Control', 'public, max-age=' . $maxAge . ', must-revalidate');
		$response->addHeader('Pragma', 'public');
		$response->addHeader('Expires', gmdate('D, d M Y H:i:s', $this->timeFactory->getTime() + $maxAge) . ' GMT');
		$response->setETag($etag);

		if ($this->matchesETag((string) $this->request->getHeader('If-None-Match'), $etag)) {
			return new NotModifiedResponse($response);
		}

		return $response;
	}

	/**
	 * Checks whether an If-None-Match header names the given ETag.
	 *
	 * Accepts lists, weak validators (W/) and the -gzip/-br suffixes Apache's compression modules add.
	 *
	 * @param string $header
	 * @param string $etag
	 *
	 * @return bool
	 */
	private function matchesETag(string $header, string $etag): bool
	{
		if (trim($header) === '') {
			return false;
		}

		foreach (explode(',', $header) as $candidate) {
			$candidate = trim($candidate);
			if ($candidate === '*') {
				return true;
			}

			if (strncasecmp($candidate, 'W/', 2) === 0) {
				$candidate = substr($candidate, 2);
			}

			$candidate = trim($candidate, '"');
			$candidate = (string) preg_replace('/-(?:gzip|br|zstd)$/', '', $candidate);
			if ($candidate === $etag) {
				return true;
			}
		}

		return false;
	}
}
