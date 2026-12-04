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

namespace OCA\CMSPico;

use HTMLPurifier;
use HTMLPurifier_Config;
use OCA\CMSPico\Exceptions\WebsiteInvalidFilesystemException;
use OCA\CMSPico\Files\AbstractStorageNode;
use OCA\CMSPico\Files\FileInterface;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\Glob\GlobIterator;
use OCA\CMSPico\Files\NodeInterface;
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteRequest;
use OCA\CMSPico\Pico\Core\Pico as PicoCore;
use OCA\CMSPico\Pico\FeedBuilder;
use OCA\CMSPico\Pico\PublicPages;
use OCA\CMSPico\Pico\SearchBuilder;
use OCA\CMSPico\Pico\SitemapBuilder;
use OCA\CMSPico\Service\ContentCacheService;
use OCA\CMSPico\Service\PicoService;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Symfony\Component\Yaml\Exception\ParseException;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\ChainLoader as TwigChainLoader;
use Twig\Loader\FilesystemLoader as TwigFilesystemLoader;

class Pico extends PicoCore
{
	/**
	 * API version 0, used by Pico 0.9 and earlier
	 */
	public const API_VERSION_0 = 0;

	/**
	 * API version 1, used by Pico 1.0
	 */
	public const API_VERSION_1 = 1;

	/**
	 * API version 2, used by Pico 2.0
	 */
	public const API_VERSION_2 = 2;

	/**
	 * API version 3, used by Pico 2.1
	 */
	public const API_VERSION_3 = 3;

	private PicoService $picoService;

	private ?HTMLPurifier $htmlPurifier = null;

	private ?WebsiteRequest $websiteRequest = null;

	private ?Website $website = null;

	/** @var string twig namespace of the templates shipped with the app */
	private const TWIG_NAMESPACE = 'cms_pico';

	/** @var string content type of regular pages */
	private const HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

	/** @var string|null page ID of the built-in document served by this request, if any */
	private ?string $builtinDocument = null;

	/** @var int|null current timestamp of this run; pages dated later are not published yet */
	private ?int $currentTime = null;

	/** @var array|null meta of the requested file if it exists, but is not published */
	private ?array $unpublishedRequestMeta = null;

	/** @var bool whether the requested file exists, but is not published and is answered with the 404 page */
	private bool $unpublishedRequestHidden = false;

	/** @var array|null page data of the requested, unpublished page the website's owner previews */
	private ?array $previewPage = null;

	/** @var int|null earliest time a scheduled page of the website gets published */
	private ?int $nextPublishTime = null;

	/**
	 * @var string[] favicon file names in the website's assets folder (in order of preference) => content type;
	 *               no SVG: uploaded SVGs are served as text/plain attachments (they can carry script)
	 */
	private const FAVICON_FILES = [
		'favicon.png' => 'image/png',
		'favicon.ico' => 'image/x-icon',
	];

	/**
	 * @var string logo file name in the top level of the website's assets folder; PNG only (no SVG, see
	 *             FAVICON_FILES)
	 */
	private const LOGO_FILE = 'logo.png';

	/** @var string page ID of the paginated blog index; page N >= 2 is served at BLOG_INDEX/page/N */
	public const BLOG_INDEX = 'blog';

	/** @var int number of posts on a page of the blog index */
	public const BLOG_POSTS_PER_PAGE = 20;

	/** @var string template of the paginated blog index */
	private const BLOG_INDEX_TEMPLATE = 'blog-index';

	/** @var int|null page number requested at the blog index's virtual address blog/page/N, not yet validated */
	private ?int $blogPageCandidate = null;

	/** @var int|null page number of the blog index served at its virtual address blog/page/N (N >= 2), if any */
	private ?int $blogPage = null;

	/** @var ContentCacheService|null cache of the raw content and purified meta of single content files */
	private ?ContentCacheService $contentCache = null;

	/**
	 * @var array<string, string|null>|null versions of the content files (absolute path => version, null if
	 *                                      unknown), listed once per run in ascending order; see getContentVersions()
	 */
	private ?array $contentVersions = null;

	/** @var bool whether listing the content files failed in this run; the content cache isn't used then */
	private bool $contentVersionsFailed = false;

	/** @var array|null the website's id and folder in the content cache keys; empty if unknown */
	private ?array $contentCacheScope = null;

	/**
	 * @var array{key: array, content: string, metaKey?: string, meta?: array}|null the cache entry of the content
	 *                                                                             file loaded last
	 */
	private ?array $loadedContent = null;

	/**
	 * Pico constructor.
	 *
	 * @param string $rootDir
	 * @param string $configDir
	 * @param string $pluginsDir
	 * @param string $themesDir
	 * @param bool $enableLocalPlugins
	 * @param PicoService $picoService
	 */
	public function __construct(
		string $rootDir,
		string $configDir,
		string $pluginsDir,
		string $themesDir,
		bool $enableLocalPlugins,
		PicoService $picoService
	) {
		$this->picoService = $picoService;
		parent::__construct($rootDir, $configDir, $pluginsDir, $themesDir, $enableLocalPlugins);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 * @throws WebsiteInvalidFilesystemException
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function run(): string
	{
		return parent::run();
	}

	/**
	 * Set's Nextcloud's website and website request instances.
	 *
	 * @param WebsiteRequest $websiteRequest Nextcloud's website request instance
	 */
	public function setNextcloudWebsite(WebsiteRequest $websiteRequest): void
	{
		$this->websiteRequest = $websiteRequest;
		$this->website = $websiteRequest->getWebsite();
	}

	/**
	 * Sets the cache of the raw content and purified meta of single content files.
	 *
	 * @param ContentCacheService $contentCache
	 */
	public function setContentCache(ContentCacheService $contentCache): void
	{
		$this->contentCache = $contentCache;
	}

	/**
	 * Sets the current time Pico decides with which pages are published (defaults to the time of the run).
	 *
	 * @param int $currentTime timestamp
	 */
	public function setCurrentTime(int $currentTime): void
	{
		$this->currentTime = $currentTime;
	}

	/**
	 * Returns the current time Pico decides with which pages are published; taken once per run.
	 *
	 * @return int timestamp
	 */
	public function getCurrentTime(): int
	{
		if ($this->currentTime === null) {
			$this->currentTime = time();
		}

		return $this->currentTime;
	}

	/**
	 * Returns whether the viewer is the website's owner.
	 *
	 * @return bool
	 */
	public function isOwnerViewing(): bool
	{
		if (($this->websiteRequest === null) || ($this->website === null)) {
			return false;
		}

		$viewer = $this->websiteRequest->getViewer();
		return ($viewer !== null) && ($viewer === $this->website->getUserId());
	}

	/**
	 * An unpublished page (a draft or a page dated in the future) exists only for the website's owner;
	 * everybody else gets the 404 page, exactly like for a page that doesn't exist.
	 *
	 * @param string $file       path to the requested file
	 * @param string $rawContent raw contents of the requested file
	 *
	 * @return bool
	 */
	protected function isContentAvailable($file, $rawContent)
	{
		try {
			$meta = $this->parseFileMeta($rawContent, $this->getMetaHeaders());
		} catch (ParseException $e) {
			// invalid front matter has no Draft or Date; Pico reports the error as usual
			return true;
		}

		if (PublicPages::isPublished($meta, $this->getCurrentTime())) {
			return true;
		}

		$this->unpublishedRequestMeta = $meta;
		$this->unpublishedRequestHidden = !$this->isOwnerViewing();
		return !$this->unpublishedRequestHidden;
	}

	/**
	 * Leaves unpublished pages (drafts and pages dated in the future) out of Pico's page list, for every
	 * viewer, and records the earliest time a scheduled page gets published.
	 */
	protected function readPages()
	{
		parent::readPages();

		$now = $this->getCurrentTime();
		$requestedPageId = $this->getPageId($this->requestFile);

		$this->previewPage = null;
		$this->nextPublishTime = null;
		if ($this->unpublishedRequestMeta !== null) {
			$this->recordScheduledTime($this->unpublishedRequestMeta, $now);
		}

		foreach ($this->pages as $id => $page) {
			$id = (string) $id;
			if (($id === $requestedPageId) && $this->unpublishedRequestHidden) {
				// Pico gave the requested file the 404 page's contents
				unset($this->pages[$id]);
				continue;
			}

			$meta = $page['meta'] ?? [];
			if (PublicPages::isPublished($meta, $now)) {
				continue;
			}

			$this->recordScheduledTime($meta, $now);
			if (($id === $requestedPageId) && !$this->is404Content) {
				$this->previewPage = $page;
			}

			unset($this->pages[$id]);
		}
	}

	/**
	 * Lowers the next publish time to the time of a page scheduled after now.
	 *
	 * @param array $meta
	 * @param int   $now
	 */
	private function recordScheduledTime(array $meta, int $now): void
	{
		$time = PublicPages::getScheduledTime($meta);
		if (!PublicPages::isDraft($meta) && ($time !== null) && ($time > $now)) {
			$this->nextPublishTime = ($this->nextPublishTime !== null) ? min($this->nextPublishTime, $time) : $time;
		}
	}

	/**
	 * Keeps the unpublished page the website's owner previews as current page; it has no siblings.
	 */
	protected function discoverCurrentPage()
	{
		parent::discoverCurrentPage();

		if (($this->currentPage === null) && ($this->previewPage !== null)) {
			$this->currentPage = $this->previewPage;
			$this->currentPage['previous_page'] = null;
			$this->currentPage['next_page'] = null;
		}
	}

	/**
	 * Serves a page N >= 2 of the blog index at its virtual address blog/page/N, provided that the blog index
	 * exists, uses the blog-index template and has that many pages; otherwise the request stays a 404.
	 */
	protected function buildPageTree()
	{
		parent::buildPageTree();

		$this->resolveBlogPage();
	}

	/**
	 * Validates the requested page of the blog index (see load404Content()) and, if it exists, makes the blog
	 * index the current page instead of the 404 page.
	 */
	private function resolveBlogPage(): void
	{
		$candidate = $this->blogPageCandidate;
		$this->blogPageCandidate = null;
		if (($candidate === null) || !$this->is404Content) {
			return;
		}

		$blogPage = $this->pageTree['/'][self::BLOG_INDEX]['page'] ?? null;
		if (!is_array($blogPage) || (($blogPage['meta']['template'] ?? null) !== self::BLOG_INDEX_TEMPLATE)) {
			return;
		}

		// the posts the blog-index template lists: pages("blog") with a date
		$postCount = 0;
		foreach ($this->pageTree[self::BLOG_INDEX] ?? [] as $node) {
			if (isset($node['page']) && !empty($node['page']['meta']['date'])) {
				$postCount++;
			}
		}

		$lastPage = max(1, (int) ceil($postCount / self::BLOG_POSTS_PER_PAGE));
		if ($candidate > $lastPage) {
			return;
		}

		$this->rawContent = $blogPage['raw_content'];
		$this->meta = $blogPage['meta'];
		$this->content = $this->parseFileContent($this->prepareFileContent($this->rawContent, $this->meta));
		$this->is404Content = false;

		// the page's siblings are references into the page list: unset them before overwriting, else the
		// neighbouring pages themselves would be replaced by null
		unset($blogPage['previous_page'], $blogPage['next_page']);
		$this->currentPage = $blogPage;
		$this->currentPage['previous_page'] = null;
		$this->currentPage['next_page'] = null;
		$this->previousPage = null;
		$this->nextPage = null;

		$this->blogPage = $candidate;
	}

	/**
	 * Returns the page number of the blog index served at its virtual address blog/page/N (N >= 2), or null.
	 *
	 * @return int|null
	 */
	public function getBlogPage(): ?int
	{
		return $this->blogPage;
	}

	/**
	 * Returns the earliest time a page of the website dated in the future gets published, or null.
	 *
	 * @return int|null timestamp
	 */
	public function getNextPublishTime(): ?int
	{
		return $this->nextPublishTime;
	}

	/**
	 * Returns the status of the served page if it isn't published (only its owner gets to see it), or null.
	 *
	 * @return array{state: string, time: int|null, date_formatted: string}|null
	 */
	public function getPageStatus(): ?array
	{
		if (($this->builtinDocument !== null) || $this->is404Content || ($this->meta === null)) {
			return null;
		}

		if (PublicPages::isPublished($this->meta, $this->getCurrentTime())) {
			return null;
		}

		// the date in the website's timezone, which Pico set as default timezone
		$time = PublicPages::getScheduledTime($this->meta);
		return [
			'state' => PublicPages::isDraft($this->meta) ? 'draft' : 'scheduled',
			'time' => $time,
			'date_formatted' => ($time !== null) ? date('Y-m-d H:i T', $time) : '',
		];
	}

	/**
	 * Set's Pico's request URL.
	 *
	 * @param string $requestUrl request URL
	 */
	public function setRequestUrl(string $requestUrl): void
	{
		$this->requestUrl = $requestUrl;
	}

	/**
	 * Don't let Pico evaluate the request URL.
	 *
	 * @see Pico::setRequestUrl()
	 */
	protected function evaluateRequestUrl(): void
	{
		// do nothing
	}

	/**
	 * Returns the URL and pixel size of the website's logo, i.e. a readable, valid logo.png in the top level of
	 * the website's assets folder; all null without one (or if the file isn't a PNG whose size can be read).
	 *
	 * @return array{logo_url: string|null, logo_width: int|null, logo_height: int|null}
	 */
	private function getLogoVariables(): array
	{
		$none = [ 'logo_url' => null, 'logo_width' => null, 'logo_height' => null ];

		$assetsDir = (string) $this->getConfig('assets_dir');
		if ($assetsDir === '') {
			return $none;
		}

		$logoPath = rtrim($assetsDir, '/') . '/' . self::LOGO_FILE;
		if (!is_file($logoPath) || !is_readable($logoPath)) {
			return $none;
		}

		$imageSize = @getimagesize($logoPath);
		if (!is_array($imageSize) || (($imageSize[2] ?? null) !== IMAGETYPE_PNG)
			|| ((int) $imageSize[0] <= 0) || ((int) $imageSize[1] <= 0)
		) {
			return $none;
		}

		return [
			'logo_url' => rtrim((string) $this->getConfig('assets_url'), '/') . '/' . self::LOGO_FILE,
			'logo_width' => (int) $imageSize[0],
			'logo_height' => (int) $imageSize[1],
		];
	}

	/**
	 * Adds the canonical URL of the current page and of the website's feed to the template variables, the
	 * status of an unpublished page its owner previews (page_status, see getPageStatus(); else null), and the
	 * URL and content type of the website's icon (favicon_url, favicon_type; null without an icon), i.e. the first
	 * of favicon.png and favicon.ico in the website's assets folder, and the URL and pixel size of the website's
	 * logo (logo_url, logo_width, logo_height; see getLogoVariables()), and the page of the blog index to show
	 * (blog_page, 1 unless served at blog/page/N, whose canonical URL is then that address) with the number of
	 * posts per page (blog_posts_per_page). The built-in search.json gets its JSON document of every listed
	 * post (search_json, see SearchBuilder).
	 *
	 * @return array template variables
	 */
	protected function getTwigVariables(): array
	{
		$twigVariables = parent::getTwigVariables();
		$twigVariables['page_status'] = $this->getPageStatus();

		$twigVariables['favicon_url'] = null;
		$twigVariables['favicon_type'] = null;
		$assetsDir = (string) $this->getConfig('assets_dir');
		foreach (self::FAVICON_FILES as $faviconFile => $faviconType) {
			if (($assetsDir !== '') && is_file(rtrim($assetsDir, '/') . '/' . $faviconFile)) {
				$twigVariables['favicon_url'] = rtrim((string) $this->getConfig('assets_url'), '/') . '/' . $faviconFile;
				$twigVariables['favicon_type'] = $faviconType;
				break;
			}
		}

		$twigVariables = array_merge($twigVariables, $this->getLogoVariables());

		$twigVariables['blog_page'] = $this->blogPage ?? 1;
		$twigVariables['blog_posts_per_page'] = self::BLOG_POSTS_PER_PAGE;

		if ($this->website !== null) {
			$page = ($this->blogPage !== null)
				? self::BLOG_INDEX . '/page/' . $this->blogPage
				: ($this->currentPage['id'] ?? (string) $this->requestUrl);
			$twigVariables['canonical_url'] = $this->website->getCanonicalUrl($page);
			$twigVariables['feed_url'] = $this->website->getCanonicalUrl('feed');

			if ($this->builtinDocument !== null) {
				$twigVariables['sitemap_url'] = $this->website->getCanonicalUrl('sitemap.xml');
				$twigVariables['sitemap_entries'] = ($this->builtinDocument === 'sitemap.xml')
					? (new SitemapBuilder($this->website))->getEntries($this->getPages() ?? [], $this->getCurrentTime())
					: [];

				if ($this->builtinDocument === 'feed') {
					$author = $this->getConfig('author');
					$author = is_string($author) ? trim($author) : '';
					$twigVariables['feed'] = (new FeedBuilder($this->website))->getFeed(
						$this->getPages() ?? [],
						(string) $this->getConfig('site_title'),
						($author !== '') ? $author : null,
						$this->getCurrentTime()
					);
				}
			}
		}

		if ($this->builtinDocument === 'search.json') {
			$twigVariables['search_json'] = $this->getSearchJson();
		}

		return $twigVariables;
	}

	/**
	 * Returns the JSON document of the built-in search.json: every listed post with its plain text. It takes
	 * no query (the browser searches it), so it is the same for every visitor and fits the page cache.
	 *
	 * @return string
	 */
	private function getSearchJson(): string
	{
		$searchBuilder = new SearchBuilder(function (array $page): string {
			$markdown = $this->prepareFileContent((string) ($page['raw_content'] ?? ''), $page['meta'] ?? []);
			return (string) $this->parseFileContent($markdown);
		});

		return (string) json_encode(
			$searchBuilder->getDocument($this->getPages() ?? [], $this->getCurrentTime()),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);
	}

	/**
	 * Renders built-in documents with the app's own templates, never with the theme's layout.
	 *
	 * @return string template name
	 */
	protected function getTwigTemplate()
	{
		if ($this->builtinDocument !== null) {
			return PublicPages::BUILTIN_DOCUMENTS[$this->builtinDocument][0];
		}

		return parent::getTwigTemplate();
	}

	/**
	 * Registers the app's templates directory as twig namespace "@cms_pico".
	 *
	 * @return TwigEnvironment|null
	 */
	public function getTwig()
	{
		$twig = parent::getTwig();
		if ($twig === null) {
			return null;
		}

		$templatesDir = dirname(__DIR__) . '/templates/pico';
		$loader = $twig->getLoader();
		if ($loader instanceof TwigFilesystemLoader) {
			if (!in_array(self::TWIG_NAMESPACE, $loader->getNamespaces(), true)) {
				$loader->addPath($templatesDir, self::TWIG_NAMESPACE);
			}
		} elseif (!($loader instanceof TwigChainLoader) || !$loader->exists('@' . self::TWIG_NAMESPACE . '/sitemap.xml.twig')) {
			// a plugin replaced the loader; keep it and put the app's templates next to it
			$appLoader = new TwigFilesystemLoader();
			$appLoader->addPath($templatesDir, self::TWIG_NAMESPACE);
			$twig->setLoader(new TwigChainLoader([ $appLoader, $loader ]));
		}

		return $twig;
	}

	/**
	 * Serves the built-in sitemap.xml, robots.txt, Atom feed (`feed`) and search answer (search.json) if the
	 * website's content has no such page.
	 * Records a request of a page of the blog index (blog/page/N) without such a content file, see buildPageTree().
	 *
	 * Pico takes its 404 path for these requests; instead of the 404 page, an empty page is
	 * loaded and the document is rendered with the app's template.
	 *
	 * @param string $file path to requested (but not existing) file
	 *
	 * @return string raw contents
	 */
	public function load404Content($file)
	{
		$contentDir = $this->getConfig('content_dir');
		$contentExt = $this->getConfig('content_ext');

		foreach (PublicPages::BUILTIN_DOCUMENTS as $document => $_) {
			if ($file === $contentDir . $document . $contentExt) {
				$this->builtinDocument = $document;
				return "---\n---\n";
			}
		}

		// a page of the blog index (blog/page/N, N >= 2 without leading zeros); validated in buildPageTree()
		$blogPagePrefix = $contentDir . self::BLOG_INDEX . '/page/';
		if ((strncmp($file, $blogPagePrefix, strlen($blogPagePrefix)) === 0)
			&& (substr($file, -strlen($contentExt)) === $contentExt)
		) {
			$number = substr($file, strlen($blogPagePrefix), -strlen($contentExt));
			if (preg_match('/^[1-9][0-9]{0,8}$/', $number) && ((int) $number >= 2)) {
				$this->blogPageCandidate = (int) $number;
			}
		}

		return parent::load404Content($file);
	}

	/**
	 * A built-in document is a found page, not a 404.
	 *
	 * @return bool
	 */
	public function is404Content()
	{
		if ($this->builtinDocument !== null) {
			return false;
		}

		return parent::is404Content();
	}

	/**
	 * Returns the page ID of the built-in document served by this request, or null.
	 *
	 * @return string|null
	 */
	public function getBuiltinDocument(): ?string
	{
		return $this->builtinDocument;
	}

	/**
	 * Returns the content type of the rendered output.
	 *
	 * @return string
	 */
	public function getResponseContentType(): string
	{
		if ($this->builtinDocument !== null) {
			return PublicPages::BUILTIN_DOCUMENTS[$this->builtinDocument][1];
		}

		return self::HTML_CONTENT_TYPE;
	}

	/**
	 * Checks whether a file is readable in Nextcloud and returns the raw contents of this file
	 *
	 * @param string $absolutePath file path
	 *
	 * @return string raw contents of the file
	 * @throws WebsiteInvalidFilesystemException
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function loadFileContent($absolutePath): string
	{
		$cacheKey = $this->getContentCacheKey($absolutePath);
		if ($cacheKey !== null) {
			$entry = $this->contentCache->get($cacheKey);
			if (($entry !== null) && isset($entry['content']) && is_string($entry['content'])) {
				$this->loadedContent = [ 'key' => $cacheKey, 'content' => $entry['content'] ];
				if (isset($entry['metaKey'], $entry['meta']) && is_string($entry['metaKey']) && is_array($entry['meta'])) {
					$this->loadedContent['metaKey'] = $entry['metaKey'];
					$this->loadedContent['meta'] = $entry['meta'];
				}

				return $entry['content'];
			}
		}

		$this->loadedContent = null;

		/** @var FolderInterface $folder */
		/** @var string $basePath */
		/** @var string $relativePath */
		[$folder, $basePath, $relativePath] = $this->picoService->getRelativePath($this->website, $absolutePath);

		$file = $folder->getFile($relativePath);
		$content = $file->getContent();

		// on local storage, the version is the hash of the bytes taken while listing; a file changed since must
		// not be stored under it (the next run lists the new bytes)
		$version = ($cacheKey !== null) ? (string) end($cacheKey) : '';
		if ((strncmp($version, 'local:', 6) === 0) && ($version !== 'local:' . hash('xxh128', $content))) {
			$cacheKey = null;
		}

		if ($cacheKey !== null) {
			$this->loadedContent = [ 'key' => $cacheKey, 'content' => $content ];
			$this->contentCache->set($cacheKey, [ 'content' => $content ]);
		}

		return $content;
	}

	/**
	 * Returns the parts of the content cache key of a content file, or null if the file isn't cached: without
	 * a memory cache, for files outside the content folder and for files whose version is unknown.
	 *
	 * The key holds the website's id and folder, the file's path in the content folder and its version (see
	 * getContentVersions()); the service adds the app version.
	 *
	 * @param string $absolutePath
	 *
	 * @return array|null
	 */
	private function getContentCacheKey(string $absolutePath): ?array
	{
		if (!$this->isContentCacheEnabled()) {
			return null;
		}

		$contentDir = (string) $this->getConfig('content_dir');
		if ((strncmp($absolutePath, $contentDir, strlen($contentDir)) !== 0)) {
			return null;
		}

		// Pico looks up 404 pages as e.g. "<content_dir>./404.md"
		$relativePath = (string) preg_replace('#(?<=^|/)(?:\./)+#', '', substr($absolutePath, strlen($contentDir)));

		$version = $this->getContentVersions()[$contentDir . $relativePath] ?? null;
		if ($version === null) {
			return null;
		}

		if ($this->contentCacheScope === null) {
			try {
				$this->contentCacheScope = [ $this->website->getId(), $this->website->getWebsitePath() ];
			} catch (\Exception $e) {
				$this->contentCacheScope = [];
			}
		}

		if ($this->contentCacheScope === []) {
			return null;
		}

		return array_merge($this->contentCacheScope, [ $relativePath, $version ]);
	}

	/**
	 * Returns whether the content cache is used in this run (not if the content files couldn't be listed).
	 *
	 * @return bool
	 */
	private function isContentCacheEnabled(): bool
	{
		return ($this->contentCache !== null) && $this->contentCache->isEnabled() && ($this->website !== null)
			&& ((string) $this->getConfig('content_dir') !== '') && ($this->getContentVersions() !== null);
	}

	/**
	 * Lists the website's content files (with the content extension) with their versions, once per run: a
	 * changed file gets a new version, so its cache entries aren't used anymore.
	 *
	 * On local storage, the version is a hash of the file's bytes on the disk, so every change is noticed,
	 * also a file written on the server before `occ files:scan` (an entry is stored only if the bytes read
	 * later have the same hash, see loadFileContent()). Otherwise the folder is listed through Nextcloud's
	 * file layer and the version is the file's etag, mtime and size from Nextcloud's file cache.
	 *
	 * If listing fails, null is returned and the run doesn't use the content cache: Pico lists and reads
	 * the content files like before, so an error never looks like a website without pages.
	 *
	 * @return array<string, string|null>|null absolute path => version (null if unknown), in ascending order;
	 *                                         null if the content folder couldn't be listed
	 */
	private function getContentVersions(): ?array
	{
		if ($this->contentVersions !== null) {
			return $this->contentVersions;
		}

		if ($this->contentVersionsFailed) {
			return null;
		}

		$this->contentVersions = [];
		clearstatcache();

		$contentDir = rtrim((string) $this->getConfig('content_dir'), '/');
		$contentExt = (string) $this->getConfig('content_ext');

		try {
			/** @var FolderInterface $folder */
			/** @var string $relativePath */
			[$folder, , $relativePath] = $this->picoService->getRelativePath($this->website, $contentDir);

			if ($folder->isLocal()) {
				$this->scanLocalContentVersions($contentDir, $contentExt);
			} else {
				$contentFolder = ($relativePath !== '') ? $folder->getFolder($relativePath) : $folder;
				$this->scanStorageContentVersions($contentFolder->fakeRoot(), $contentDir, $contentExt);
			}
		} catch (\Exception $e) {
			$this->contentVersions = null;
			$this->contentVersionsFailed = true;
		}

		return $this->contentVersions;
	}

	/**
	 * Lists a local content directory recursively like Pico's getFiles() does (ascending order).
	 *
	 * @param string $directory
	 * @param string $fileExtension
	 */
	private function scanLocalContentVersions(string $directory, string $fileExtension): void
	{
		$files = @scandir($directory, SCANDIR_SORT_ASCENDING);
		if ($files === false) {
			throw new \RuntimeException('Unable to list content directory: ' . $directory);
		}

		foreach ($files as $file) {
			// exclude hidden files/dirs starting with a .; this also excludes the special dirs . and ..
			// exclude files ending with a ~ (vim/nano backup) or # (emacs backup)
			if (($file[0] === '.') || in_array(substr($file, -1), [ '~', '#' ], true)) {
				continue;
			}

			$path = $directory . '/' . $file;
			if (is_dir($path)) {
				$this->scanLocalContentVersions($path, $fileExtension);
			} elseif (($fileExtension === '') || (substr($file, -strlen($fileExtension)) === $fileExtension)) {
				// a hash of the bytes on the disk notices every change, even one within the same second that
				// keeps the size (reading the files from the disk is cheap, unlike through Nextcloud)
				$hash = @hash_file('xxh128', $path);
				$this->contentVersions[$path] = ($hash !== false) ? 'local:' . $hash : null;
			}
		}
	}

	/**
	 * Lists a content folder recursively through Nextcloud's file layer.
	 *
	 * @param FolderInterface $folder
	 * @param string          $directory
	 * @param string          $fileExtension
	 */
	private function scanStorageContentVersions(FolderInterface $folder, string $directory, string $fileExtension): void
	{
		$folderFilter = function (NodeInterface $node) use ($fileExtension): bool {
			$fileName = $node->getName();

			// exclude hidden files/dirs starting with a .
			// exclude files ending with a ~ (vim/nano backup) or # (emacs backup)
			if (($fileName === '') || ($fileName[0] === '.') || in_array($fileName[-1], [ '~', '#' ], true)) {
				return false;
			}

			if ($node->isFile()) {
				/** @var FileInterface $node */
				if ($fileExtension && ($fileExtension !== '.' . $node->getExtension())) {
					return false;
				}
			}

			return true;
		};

		$folderIterator = new \RecursiveCallbackFilterIterator($folder, $folderFilter);
		foreach (new \RecursiveIteratorIterator($folderIterator) as $file) {
			/** @var FileInterface $file */
			$version = null;
			if ($file instanceof AbstractStorageNode) {
				try {
					$ocNode = $file->getOCNode();
					$version = 'storage:' . $ocNode->getEtag() . ':' . $ocNode->getMTime() . ':' . $ocNode->getSize();
				} catch (\Exception $e) {
					$version = null;
				}
			}

			$this->contentVersions[$directory . $file->getPath()] = $version;
		}
	}

	/**
	 * Returns the parsed and purified file meta from raw file contents.
	 *
	 * @param string $rawContent
	 * @param string[] $headers
	 *
	 * @return array
	 * @throws ParseException
	 */
	public function parseFileMeta($rawContent, array $headers): array
	{
		// the purified meta of the content file loaded last is cached with its content
		$entry = $this->loadedContent;
		if (($entry !== null) && ($entry['content'] === $rawContent)) {
			$metaKey = $this->getMetaCacheKey($headers);
			if (isset($entry['metaKey'], $entry['meta']) && ($entry['metaKey'] === $metaKey)) {
				return $entry['meta'];
			}

			$meta = $this->purifyFileMeta(parent::parseFileMeta($rawContent, $headers));

			$this->loadedContent['metaKey'] = $metaKey;
			$this->loadedContent['meta'] = $meta;
			$this->contentCache->set($entry['key'], [ 'content' => $rawContent, 'metaKey' => $metaKey, 'meta' => $meta ]);

			return $meta;
		}

		$meta = parent::parseFileMeta($rawContent, $headers);
		return $this->purifyFileMeta($meta);
	}

	/**
	 * Returns a hash of everything besides a file's content the parsed and purified meta depends on: the meta
	 * headers, the timezone, the date format and locale and the loaded plugins (they may change the YAML
	 * parser and the HTMLPurifier).
	 *
	 * @param string[] $headers
	 *
	 * @return string
	 */
	private function getMetaCacheKey(array $headers): string
	{
		return hash('sha256', serialize([
			$headers,
			date_default_timezone_get(),
			$this->getConfig('date_format'),
			setlocale(LC_TIME, '0'),
			array_keys($this->getPlugins() ?? []),
		]));
	}

	/**
	 * Purifies file meta.
	 *
	 * @param array $meta
	 *
	 * @return array
	 */
	protected function purifyFileMeta(array $meta): array
	{
		$newMeta = [];
		foreach ($meta as $key => $value) {
			if (is_array($value)) {
				$newMeta[$key] = $this->purifyFileMeta($value);
			} elseif (is_string($value)) {
				$newMeta[$key] = $this->getHtmlPurifier()->purify($value);
			} else {
				// booleans, numbers and null carry no markup; casting them to
				// string would break strict type checks in themes (e.g.
				// `meta.comments is same as(false)`)
				$newMeta[$key] = $value;
			}
		}

		return $newMeta;
	}

	/**
	 * Returns the parsed and purified contents of a page.
	 *
	 * @param string $markdown
	 * @param bool   $singleLine
	 *
	 * @return string
	 */
	public function parseFileContent($markdown, $singleLine = false): string
	{
		$content = parent::parseFileContent($markdown, $singleLine);
		return $this->purifyFileContent($content);
	}

	/**
	 * Purifies file content.
	 *
	 * @param string $content
	 *
	 * @return string
	 */
	protected function purifyFileContent(string $content): string
	{
		return $this->getHtmlPurifier()->purify($content);
	}

	/**
	 * Returns the HTMLPurifier instance.
	 *
	 * @return HTMLPurifier
	 */
	public function getHtmlPurifier(): HTMLPurifier
	{
		if ($this->htmlPurifier === null) {
			$this->htmlPurifier = new HTMLPurifier($this->getHtmlPurifierConfig());

			$this->triggerEvent('onHtmlPurifier', [&$this->htmlPurifier]);
		}

		return $this->htmlPurifier;
	}

	/**
	 * Returns the HTMLPurifier_Config instance.
	 *
	 * @return HTMLPurifier_Config
	 */
	private function getHtmlPurifierConfig(): HTMLPurifier_Config
	{
		$config = HTMLPurifier_Config::createDefault();
		$config->set('HTML.Allowed', 'h1,h2,h3,h4,h5,h6,p,br,hr,ul,ol,li,a[href|target|rel],strong,em,b,i,u,s,code[class],pre,blockquote,img[src|alt|title|width|height],table,thead,tbody,tr,th,td,dl,dt,dd,span,div');
		$config->set('Attr.AllowedFrameTargets', ['_blank']);
		$config->set('Attr.AllowedRel', ['nofollow', 'noopener', 'noreferrer']);
		// Only <code> may carry a class, and only one naming the language of a code block (for the theme's highlighting)
		$config->set('Attr.AllowedClasses', [
			'language-bash', 'language-sh', 'language-shell', 'language-console', 'language-php', 'language-sql',
			'language-javascript', 'language-js', 'language-yaml', 'language-yml', 'language-apache', 'language-nginx',
			'language-ini', 'language-dockerfile', 'language-xml', 'language-html', 'language-text', 'language-plaintext',
		]);
		// Exclude data: URIs to prevent XSS via SVG images and other vectors
		$config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
		$config->set('Cache.DefinitionImpl', null);
		// Add rel="nofollow noopener" to links with target="_blank" for security
		$config->set('HTML.TargetBlank', true);
		$config->set('HTML.Nofollow', true);
		return $config;
	}

	/**
	 * @param string $absolutePath
	 * @param string $fileExtension
	 * @param int    $order
	 *
	 * @return string[]
	 * @throws WebsiteInvalidFilesystemException
	 * @throws InvalidPathException
	 */
	public function getFiles($absolutePath, $fileExtension = '', $order = self::SORT_ASC): array
	{
		/** @var FolderInterface $folder */
		/** @var string $basePath */
		/** @var string $relativePath */
		if ($this->isContentCacheEnabled()
			&& (rtrim($absolutePath, '/') === rtrim((string) $this->getConfig('content_dir'), '/'))
			&& ($fileExtension === (string) $this->getConfig('content_ext'))
		) {
			// the content files are listed once per run, with their versions for the content cache
			$result = array_keys($this->getContentVersions());
			return ($order === self::SORT_DESC) ? array_reverse($result) : $result;
		}

		[$folder, $basePath, $relativePath] = $this->picoService->getRelativePath($this->website, $absolutePath);

		if ($folder->isLocal()) {
			return parent::getFiles($absolutePath, $fileExtension, $order);
		}

		$folderFilter = function (NodeInterface $node, int $key, FolderInterface $folder) use ($fileExtension): bool {
			$fileName = $node->getName();

			// exclude hidden files/dirs starting with a .
			// exclude files ending with a ~ (vim/nano backup) or # (emacs backup)
			if (($fileName[0] === '.') || in_array($fileName[-1], ['~', '#'], true)) {
				return false;
			}

			if ($node->isFile()) {
				/** @var FileInterface $node */
				if ($fileExtension && ($fileExtension !== '.' . $node->getExtension())) {
					return false;
				}
			}

			return true;
		};

		try {
			$folderIterator = new \RecursiveCallbackFilterIterator($folder->fakeRoot(), $folderFilter);

			$result = [];
			foreach (new \RecursiveIteratorIterator($folderIterator) as $file) {
				$result[] = $basePath . '/' . $relativePath . $file->getPath();
			}

			return ($order === self::SORT_DESC) ? array_reverse($result) : $result;
		} catch (\Exception $e) {
			return [];
		}
	}

	/**
	 * @param string $absolutePathPattern
	 * @param int    $order
	 *
	 * @return string[]
	 * @throws WebsiteInvalidFilesystemException
	 * @throws InvalidPathException
	 */
	public function getFilesGlob($absolutePathPattern, $order = self::SORT_ASC): array
	{
		/** @var FolderInterface $folder */
		/** @var string $basePath */
		/** @var string $pattern */
		[$folder, $basePath, $pattern] = $this->picoService->getRelativePath($this->website, $absolutePathPattern);

		if ($folder->isLocal()) {
			return parent::getFilesGlob($absolutePathPattern, $order);
		}

		try {
			$result = [];
			foreach (new GlobIterator($folder, $pattern) as $file) {
				$fileName = $file->getName();

				// exclude files ending with a ~ (vim/nano backup) or # (emacs backup)
				if (in_array($fileName[-1], ['~', '#'], true)) {
					continue;
				}

				$result[] = $basePath . $file->getPath();
			}

			return ($order === self::SORT_DESC) ? array_reverse($result) : $result;
		} catch (\Exception $e) {
			return [];
		}
	}
}
