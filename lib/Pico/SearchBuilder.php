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
 * Builds the search document of a website (search.json): every post (public page under `blog/` with a date)
 * that the sitemap and the feed list, with its title, URL, date, description, tags and body text (its
 * Markdown turned into plain text), newest first.
 *
 * The document takes no query: the visitor's browser loads it once and does matching, ranking and snippets
 * (see search.js of the default theme), so it is the same for every visitor and served from the page cache.
 */
final class SearchBuilder
{
	/** @var string folder of the posts */
	private const POSTS_PREFIX = 'blog/';

	/** @var callable(array): string returns the HTML of a page's body */
	private $bodyHtml;

	/**
	 * @param callable $bodyHtml fn(array $page): string, the HTML of a page's body (without front matter)
	 */
	public function __construct(callable $bodyHtml)
	{
		$this->bodyHtml = $bodyHtml;
	}

	/**
	 * Returns the search document of the given pages.
	 *
	 * @param array[]  $pages Pico's page list (see Pico::getPages())
	 * @param int|null $now   current timestamp (defaults to time())
	 *
	 * @return array{posts: array<int, array{title: string, url: string, date: string, date_formatted: string, description: string, tags: string[], text: string}>}
	 */
	public function getDocument(array $pages, ?int $now = null): array
	{
		$posts = [];
		foreach ($pages as $id => $page) {
			if (!is_array($page)) {
				continue;
			}

			$id = (string) ($page['id'] ?? $id);
			if (strncmp($id, self::POSTS_PREFIX, strlen(self::POSTS_PREFIX)) !== 0) {
				continue;
			}

			// a date before 1970 is a date too (a negative time); a page without a date has no numeric time
			$time = $page['time'] ?? null;
			if (!is_numeric($time)) {
				continue;
			}

			if (!PublicPages::isListed($id, $page, $now)) {
				continue;
			}

			$posts[] = [ 'id' => $id, 'time' => (int) $time, 'page' => $page ];
		}

		// newest first; the browser keeps this order among equally ranked results
		usort($posts, static function (array $a, array $b): int {
			return ($b['time'] <=> $a['time']) ?: strcmp($a['id'], $b['id']);
		});

		$document = [ 'posts' => [] ];
		foreach ($posts as $post) {
			$document['posts'][] = $this->getPost($post['time'], $post['page']);
		}

		return $document;
	}

	/**
	 * Returns the entry of a post in the search document.
	 *
	 * @param int   $time
	 * @param array $page
	 *
	 * @return array{title: string, url: string, date: string, date_formatted: string, description: string, tags: string[], text: string}
	 */
	private function getPost(int $time, array $page): array
	{
		$dateFormatted = $this->toText($page['date_formatted'] ?? '');

		return [
			'title' => $this->toText($page['title'] ?? ''),
			'url' => (string) ($page['url'] ?? ''),
			'date' => (date('H:i:s', $time) === '00:00:00') ? date('Y-m-d', $time) : date('c', $time),
			'date_formatted' => ($dateFormatted !== '') ? $dateFormatted : date('Y-m-d', $time),
			'description' => $this->toText($page['description'] ?? ''),
			'tags' => $this->getTags($page['meta']['tags'] ?? null),
			'text' => $this->getBodyText($page),
		];
	}

	/**
	 * Returns a post's tags as plain text.
	 *
	 * @param mixed $tags a list of tags or a comma-separated string
	 *
	 * @return string[]
	 */
	private function getTags($tags): array
	{
		if (is_string($tags)) {
			$tags = explode(',', $tags);
		}
		if (!is_array($tags)) {
			return [];
		}

		$result = [];
		foreach ($tags as $tag) {
			$tag = $this->toText($tag);
			if ($tag !== '') {
				$result[] = $tag;
			}
		}

		return $result;
	}

	/**
	 * Returns the plain text of a post's body.
	 *
	 * @param array $page
	 *
	 * @return string
	 */
	private function getBodyText(array $page): string
	{
		$html = (string) ($this->bodyHtml)($page);
		$html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
		$text = (string) preg_replace('/<[^>]*>/', ' ', $html);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		if (!mb_check_encoding($text, 'UTF-8')) {
			$text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
		}

		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}

	/**
	 * Turns a meta value into plain text.
	 *
	 * Pico's meta values are purified HTML (see Pico::purifyFileMeta()); the search document carries
	 * plain text, which is escaped once by JSON and shown with textContent.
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
}
