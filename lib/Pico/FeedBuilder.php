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
 * Builds a website's Atom feed from Pico's page list.
 *
 * Lists the newest posts (public pages with a date), with their canonical URLs.
 */
class FeedBuilder
{
	/** @var int number of posts the feed lists at most */
	public const MAX_ENTRIES = 20;

	private Website $website;

	public function __construct(Website $website)
	{
		$this->website = $website;
	}

	/**
	 * Returns the feed entries for the given pages, newest first.
	 *
	 * @param array[]  $pages Pico's page list (see Pico::getPages())
	 * @param int|null $now   current timestamp (defaults to time())
	 *
	 * @return array<int, array{title: string, url: string, updated: string, summary: string|null}>
	 */
	public function getEntries(array $pages, ?int $now = null): array
	{
		$posts = [];
		foreach ($pages as $id => $page) {
			$id = (string) ($page['id'] ?? $id);

			$time = $page['time'] ?? null;
			if (!is_numeric($time) || ((int) $time <= 0)) {
				continue;
			}

			if (!PublicPages::isListed($id, $page, $now)) {
				continue;
			}

			$posts[] = [ $id, (int) $time, $page ];
		}

		usort($posts, static function (array $a, array $b): int {
			return ($b[1] <=> $a[1]) ?: strcmp($a[0], $b[0]);
		});

		$entries = [];
		foreach (array_slice($posts, 0, self::MAX_ENTRIES) as [ $id, $time, $page ]) {
			$summary = $this->toText($page['description'] ?? '');

			$entries[] = [
				'title' => $this->toText($page['title'] ?? ''),
				'url' => $this->website->getCanonicalUrl($id),
				'updated' => date(DATE_ATOM, $time),
				'summary' => ($summary !== '') ? $summary : null,
			];
		}

		return $entries;
	}

	/**
	 * Turns a meta value into plain text.
	 *
	 * Pico's meta values are purified HTML (see Pico::purifyFileMeta()); the feed carries
	 * plain text, which its template escapes once.
	 *
	 * @param mixed $value
	 *
	 * @return string
	 */
	private function toText($value): string
	{
		if (!is_scalar($value)) {
			return '';
		}

		return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/**
	 * Returns the feed: its head and its entries.
	 *
	 * @param array[]     $pages     Pico's page list (see Pico::getPages())
	 * @param string      $siteTitle the website's title
	 * @param string|null $author    the configured author, if any
	 * @param int|null    $now       current timestamp (defaults to time())
	 *
	 * @return array{title: string, url: string, home_url: string, updated: string, author: string, entries: array}
	 */
	public function getFeed(array $pages, string $siteTitle, ?string $author, ?int $now = null): array
	{
		$entries = $this->getEntries($pages, $now);
		$author = ($author !== null) ? trim($author) : '';

		return [
			'title' => $siteTitle,
			'url' => $this->website->getCanonicalUrl('feed'),
			'home_url' => $this->website->getCanonicalUrl(''),
			'updated' => $entries ? $entries[0]['updated'] : date(DATE_ATOM, $now ?? time()),
			'author' => ($author !== '') ? $author : $siteTitle,
			'entries' => $entries,
		];
	}
}
