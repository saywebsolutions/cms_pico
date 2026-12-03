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
use OCA\CMSPico\Files\FileInterface;
use OCA\CMSPico\Files\FolderInterface;
use OCA\CMSPico\Files\Glob\GlobIterator;
use OCA\CMSPico\Files\NodeInterface;
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Model\WebsiteRequest;
use OCA\CMSPico\Pico\Core\Pico as PicoCore;
use OCA\CMSPico\Pico\FeedBuilder;
use OCA\CMSPico\Pico\PublicPages;
use OCA\CMSPico\Pico\SitemapBuilder;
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

	/**
	 * @var string[] favicon file names in the website's assets folder (in order of preference) => content type;
	 *               no SVG: uploaded SVGs are served as text/plain attachments (they can carry script)
	 */
	private const FAVICON_FILES = [
		'favicon.png' => 'image/png',
		'favicon.ico' => 'image/x-icon',
	];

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
	 * Adds the canonical URL of the current page and of the website's feed to the template variables, and the
	 * URL and content type of the website's icon (favicon_url, favicon_type; null without an icon), i.e. the first
	 * of favicon.png and favicon.ico in the website's assets folder.
	 *
	 * @return array template variables
	 */
	protected function getTwigVariables(): array
	{
		$twigVariables = parent::getTwigVariables();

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

		if ($this->website !== null) {
			$page = $this->currentPage['id'] ?? (string) $this->requestUrl;
			$twigVariables['canonical_url'] = $this->website->getCanonicalUrl($page);
			$twigVariables['feed_url'] = $this->website->getCanonicalUrl('feed');

			if ($this->builtinDocument !== null) {
				$twigVariables['sitemap_url'] = $this->website->getCanonicalUrl('sitemap.xml');
				$twigVariables['sitemap_entries'] = ($this->builtinDocument === 'sitemap.xml')
					? (new SitemapBuilder($this->website))->getEntries($this->getPages() ?? [])
					: [];

				if ($this->builtinDocument === 'feed') {
					$author = $this->getConfig('author');
					$author = is_string($author) ? trim($author) : '';
					$twigVariables['feed'] = (new FeedBuilder($this->website))->getFeed(
						$this->getPages() ?? [],
						(string) $this->getConfig('site_title'),
						($author !== '') ? $author : null
					);
				}
			}
		}

		return $twigVariables;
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
	 * Serves the built-in sitemap.xml, robots.txt and Atom feed (`feed`) if the website's content has no such page.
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
		/** @var FolderInterface $folder */
		/** @var string $basePath */
		/** @var string $relativePath */
		[$folder, $basePath, $relativePath] = $this->picoService->getRelativePath($this->website, $absolutePath);

		$file = $folder->getFile($relativePath);
		return $file->getContent();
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
		$meta = parent::parseFileMeta($rawContent, $headers);
		return $this->purifyFileMeta($meta);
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
		$config->set('HTML.Allowed', 'h1,h2,h3,h4,h5,h6,p,br,hr,ul,ol,li,a[href|target|rel],strong,em,b,i,u,s,code,pre,blockquote,img[src|alt|title|width|height],table,thead,tbody,tr,th,td,dl,dt,dd,span,div');
		$config->set('Attr.AllowedFrameTargets', ['_blank']);
		$config->set('Attr.AllowedRel', ['nofollow', 'noopener', 'noreferrer']);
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
