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

namespace OCA\CMSPico\Pico;

use OCA\CMSPico\Model\Website;

/**
 * Builds the entries of a website's sitemap.xml from Pico's page list.
 *
 * Lists every page an anonymous visitor may see, with its canonical URL and,
 * if the page has a date, its last modification date.
 */
class SitemapBuilder
{
	/** @var string[] page IDs of the documents built in for every website */
	private const BUILTIN_DOCUMENTS = [ 'sitemap.xml', 'robots.txt' ];

	private Website $website;

	public function __construct(Website $website)
	{
		$this->website = $website;
	}

	/**
	 * Returns the sitemap entries for the given pages, in Pico's order.
	 *
	 * @param array[] $pages Pico's page list (see Pico::getPages())
	 *
	 * @return array<int, array{loc: string, lastmod: string|null}>
	 */
	public function getEntries(array $pages): array
	{
		$entries = [];
		foreach ($pages as $id => $page) {
			$id = (string) ($page['id'] ?? $id);

			if (!$this->isListed($id, $page)) {
				continue;
			}

			$time = $page['time'] ?? null;
			$entries[] = [
				'loc' => $this->website->getCanonicalUrl($id),
				'lastmod' => (is_numeric($time) && ((int) $time > 0)) ? date('Y-m-d', (int) $time) : null,
			];
		}

		return $entries;
	}

	/**
	 * Returns whether a page belongs into the sitemap.
	 *
	 * @param string $id
	 * @param array  $page
	 *
	 * @return bool
	 */
	private function isListed(string $id, array $page): bool
	{
		if (preg_match('/(?:^|\/)_/', $id) || (stripos((string) ($page['meta']['robots'] ?? ''), 'noindex') !== false)) {
			return false;
		}

		if (($id === '404') || (substr($id, -4) === '/404')) {
			return false;
		}

		if (in_array($id, self::BUILTIN_DOCUMENTS, true)) {
			return false;
		}

		return $this->isPublic($page['meta']['access'] ?? null);
	}

	/**
	 * Returns whether a page's access meta lets anonymous visitors in.
	 *
	 * Mirrors the rule of WebsiteRequest::assertViewerAccess() for visitors without login.
	 *
	 * @param mixed $access
	 *
	 * @return bool
	 */
	private function isPublic($access): bool
	{
		if (empty($access)) {
			return true;
		}

		if (!is_array($access)) {
			$access = explode(',', (string) $access);
		}

		foreach ($access as $group) {
			if (is_string($group) && (trim($group) === 'public')) {
				return true;
			}
		}

		return false;
	}
}
