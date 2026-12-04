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

/**
 * The built-in documents of every website, the rule which pages are published at all (drafts and
 * scheduled pages are not) and the rule which pages machine-readable listings (sitemap.xml, the
 * Atom feed) publish and the search (search.json) finds.
 */
final class PublicPages
{
	/**
	 * Documents every website has at its root unless the content brings its own page:
	 * page ID => [ twig template shipped with the app, response content type ]
	 */
	public const BUILTIN_DOCUMENTS = [
		'sitemap.xml' => [ '@cms_pico/sitemap.xml.twig', 'application/xml; charset=utf-8' ],
		'robots.txt' => [ '@cms_pico/robots.txt.twig', 'text/plain; charset=utf-8' ],
		'feed' => [ '@cms_pico/feed.xml.twig', 'application/atom+xml; charset=utf-8' ],
		'search.json' => [ '@cms_pico/search.json.twig', 'application/json; charset=utf-8' ],
	];

	/**
	 * Returns whether a page belongs into the website's public listings.
	 *
	 * Leaves out `_`-prefixed pages, pages with `Robots: noindex`, 404 pages, the built-in
	 * documents, pages that are not published (see isPublished()) and pages anonymous visitors
	 * may not see.
	 *
	 * @param string   $id
	 * @param array    $page
	 * @param int|null $now  current timestamp (defaults to time())
	 *
	 * @return bool
	 */
	public static function isListed(string $id, array $page, ?int $now = null): bool
	{
		if (!self::isPublished($page['meta'] ?? [], $now ?? time())) {
			return false;
		}

		if (preg_match('/(?:^|\/)_/', $id) || (stripos((string) ($page['meta']['robots'] ?? ''), 'noindex') !== false)) {
			return false;
		}

		if (($id === '404') || (substr($id, -4) === '/404')) {
			return false;
		}

		if (isset(self::BUILTIN_DOCUMENTS[$id])) {
			return false;
		}

		return self::isPublic($page['meta']['access'] ?? null);
	}

	/**
	 * Returns whether a page is a draft, i.e. has `Draft: true` (or `draft: true`) in its front matter.
	 *
	 * Only a YAML boolean counts; the string "true" doesn't.
	 *
	 * @param array $meta the page's meta
	 *
	 * @return bool
	 */
	public static function isDraft(array $meta): bool
	{
		return (($meta['draft'] ?? null) === true) || (($meta['Draft'] ?? null) === true);
	}

	/**
	 * Returns whether a page is published: it is no draft and its time (Pico's timestamp of its
	 * `Date`, in the website's timezone) isn't later than now.
	 *
	 * @param array $meta the page's meta
	 * @param int   $now  current timestamp
	 *
	 * @return bool
	 */
	public static function isPublished(array $meta, int $now): bool
	{
		if (self::isDraft($meta)) {
			return false;
		}

		$time = self::getScheduledTime($meta);
		return ($time === null) || ($time <= $now);
	}

	/**
	 * Returns the timestamp of a page's date, or null if the page has none.
	 *
	 * @param array $meta the page's meta
	 *
	 * @return int|null
	 */
	public static function getScheduledTime(array $meta): ?int
	{
		$time = $meta['time'] ?? null;
		return (is_numeric($time) && ((int) $time > 0)) ? (int) $time : null;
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
	private static function isPublic($access): bool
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
