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
	private Website $website;

	public function __construct(Website $website)
	{
		$this->website = $website;
	}

	/**
	 * Returns the sitemap entries for the given pages, in Pico's order.
	 *
	 * @param array[]  $pages Pico's page list (see Pico::getPages())
	 * @param int|null $now   current timestamp (defaults to time())
	 *
	 * @return array<int, array{loc: string, lastmod: string|null}>
	 */
	public function getEntries(array $pages, ?int $now = null): array
	{
		$entries = [];
		foreach ($pages as $id => $page) {
			$id = (string) ($page['id'] ?? $id);

			if (!PublicPages::isListed($id, $page, $now)) {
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
}
