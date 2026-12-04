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

namespace OCA\CMSPico\Controller;

use OCA\CMSPico\AppInfo\Application;
use OCA\CMSPico\Exceptions\AssetInvalidPathException;
use OCA\CMSPico\Exceptions\AssetNotFoundException;
use OCA\CMSPico\Exceptions\AssetNotPermittedException;
use OCA\CMSPico\Exceptions\FilesystemNotLocalException;
use OCA\CMSPico\Exceptions\PageInvalidPathException;
use OCA\CMSPico\Exceptions\PageNotFoundException;
use OCA\CMSPico\Exceptions\PageNotPermittedException;
use OCA\CMSPico\Exceptions\PicoRuntimeException;
use OCA\CMSPico\Exceptions\ThemeNotCompatibleException;
use OCA\CMSPico\Exceptions\ThemeNotFoundException;
use OCA\CMSPico\Exceptions\WebsiteInvalidFilesystemException;
use OCA\CMSPico\Exceptions\WebsiteInvalidOwnerException;
use OCA\CMSPico\Exceptions\WebsiteNotFoundException;
use OCA\CMSPico\Exceptions\WebsiteNotPermittedException;
use OCA\CMSPico\Http\InternalServerErrorResponse;
use OCA\CMSPico\Http\NotFoundResponse;
use OCA\CMSPico\Http\NotModifiedResponse;
use OCA\CMSPico\Http\NotPermittedResponse;
use OCA\CMSPico\Http\PicoAssetResponse;
use OCA\CMSPico\Http\PicoErrorResponse;
use OCA\CMSPico\Http\PicoPageResponse;
use OCA\CMSPico\Http\ServiceUnavailableResponse;
use OCA\CMSPico\Service\HttpCacheService;
use OCA\CMSPico\Service\PageCacheService;
use OCA\CMSPico\Service\WebsitesService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lock\LockedException;

class PicoController extends Controller
{
	/**
	 * Waits (in milliseconds) before each new render attempt of a page whose
	 * render met a locked file; about a second in total.
	 *
	 * @var int[]
	 */
	private const LOCKED_RETRY_DELAYS = [ 100, 300, 600 ];

	/** @var int seconds a client should wait before asking again for a page that stayed locked */
	private const LOCKED_RETRY_AFTER = 5;

	/** @var string page ID browsers ask for a website's icon */
	private const FAVICON_PAGE = 'favicon.ico';

	/** @var string[] assets answering /favicon.ico, in order of preference (formats browsers accept there) */
	private const FAVICON_ASSETS = [ 'favicon.ico', 'favicon.png' ];

	/** @var IURLGenerator */
	private $urlGenerator;

	/** @var IUserSession */
	private $userSession;

	/** @var IL10N */
	private $l10n;

	/** @var WebsitesService */
	private $websitesService;

	/** @var PageCacheService */
	private $pageCacheService;

	/** @var HttpCacheService */
	private $httpCacheService;

	/**
	 * PicoController constructor.
	 *
	 * @param IRequest         $request
	 * @param IURLGenerator    $urlGenerator
	 * @param IUserSession     $userSession
	 * @param IL10N            $l10n
	 * @param WebsitesService  $websitesService
	 * @param PageCacheService $pageCacheService
	 * @param HttpCacheService $httpCacheService
	 */
	public function __construct(
		IRequest $request,
		IURLGenerator $urlGenerator,
		IUserSession $userSession,
		IL10N $l10n,
		WebsitesService $websitesService,
		PageCacheService $pageCacheService,
		HttpCacheService $httpCacheService
	) {
		parent::__construct(Application::APP_NAME, $request);

		$this->urlGenerator = $urlGenerator;
		$this->userSession = $userSession;
		$this->l10n = $l10n;
		$this->websitesService = $websitesService;
		$this->pageCacheService = $pageCacheService;
		$this->httpCacheService = $httpCacheService;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $site
	 * @param string $page
	 * @param bool   $proxyRequest
	 *
	 * @return Response
	 */
	public function getPage(string $site, string $page, bool $proxyRequest = false): Response
	{
		if ($page === self::FAVICON_PAGE) {
			// browsers ask for /favicon.ico on their own; answer it from the website's assets, never with a page
			return $this->getAssetResponse($site, self::FAVICON_ASSETS, '', true);
		}

		$userId = $this->userSession->isLoggedIn() ? $this->userSession->getUser()->getUID() : null;

		try {
			$cachedPage = $this->pageCacheService->get($site, $page, $userId, $proxyRequest);
			if ($cachedPage !== null) {
				$response = new PicoPageResponse($cachedPage['html'], $cachedPage['notFound'], $cachedPage['contentType']);
				$response->addHeader('X-Pico-Cache', 'HIT');

				$httpCacheable = !$cachedPage['notFound'] && (($cachedPage['httpCacheable'] ?? false) === true);
				return $this->withHttpCache($response, $cachedPage['html'], $httpCacheable, $userId, $cachedPage['expires'] ?? null);
			}

			$retryDelays = self::LOCKED_RETRY_DELAYS;
			while (true) {
				try {
					$picoPage = $this->websitesService->getPage($site, $page, $userId, $proxyRequest);
					$output = $picoPage->render();
					$notFound = $picoPage->is404Content();
					$contentType = $picoPage->getContentType();
					$nextPublishTime = $picoPage->getNextPublishTime();
					$httpCacheable = !$notFound && $picoPage->isHttpCacheable();
					break;
				} catch (LockedException $e) {
					// a content file is locked for a moment (e.g. many parallel renders); try again shortly
					if (!$retryDelays) {
						return new ServiceUnavailableResponse($this->l10n->t(
							'The requested website page is busy right now. Please try again in a moment.'
						), self::LOCKED_RETRY_AFTER);
					}

					$this->waitBeforeRetry(array_shift($retryDelays));
				}
			}

			$this->pageCacheService->set(
				$site,
				$page,
				$userId,
				$proxyRequest,
				$output,
				$notFound,
				$contentType,
				$nextPublishTime,
				$httpCacheable
			);

			$response = new PicoPageResponse($output, $notFound, $contentType);
			$response->addHeader('X-Pico-Cache', 'MISS');

			return $this->withHttpCache($response, $output, $httpCacheable, $userId, $nextPublishTime);
		} catch (WebsiteNotFoundException | WebsiteInvalidOwnerException $e) {
			return new NotFoundResponse($this->l10n->t(
				'The requested website could not be found on the server. Maybe the website was deleted?'
			));
		} catch (WebsiteInvalidFilesystemException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'The file and directory structure of this website appears to be broken and thus could not be accessed.'
			));
		} catch (WebsiteNotPermittedException $e) {
			if ($userId === null) {
				return new RedirectResponse($this->urlGenerator->linkToRoute(
					'core.login.showLoginForm',
					[ 'redirect_url' => $this->request->getRequestUri() ]
				));
			}

			return new NotPermittedResponse($this->l10n->t(
				'You don\'t have access to this private website. Maybe the share was deleted or has expired?'
			));
		} catch (FilesystemNotLocalException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'This website is hosted on a non-local storage and thus could not be accessed.'
			));
		} catch (ThemeNotFoundException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'This website uses a theme that could not be found on the server and thus could not be built.'
			));
		} catch (ThemeNotCompatibleException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'This website uses a incompatible theme and thus could not be built.'
			));
		} catch (PageInvalidPathException | PageNotFoundException $e) {
			return new NotFoundResponse($this->l10n->t(
				'The requested website page could not be found on the server. Maybe the page was deleted?'
			));
		} catch (PageNotPermittedException $e) {
			return new NotPermittedResponse($this->l10n->t(
				'You don\'t have access to this website page. Maybe the share was deleted or has expired?'
			));
		} catch (PicoRuntimeException $e) {
			$errorMessage = $this->l10n->t(
				'The requested website page could not be built, so that the server was unable to complete your request.'
			);
			return new PicoErrorResponse($errorMessage, $e);
		}
	}

	/**
	 * Lets a cache in front of Nextcloud keep a page for a short time (see HttpCacheService), if it may: an
	 * anonymous GET request of a page that is HTTP-cacheable (see PicoPage::isHttpCacheable()), with a max-age
	 * above 0. Every other response keeps Nextcloud's default no-store and gets no ETag.
	 *
	 * @param PicoPageResponse $response
	 * @param string           $body
	 * @param bool             $httpCacheable
	 * @param string|null      $userId
	 * @param int|null         $nextPublishTime
	 *
	 * @return Response
	 */
	private function withHttpCache(
		PicoPageResponse $response,
		string $body,
		bool $httpCacheable,
		?string $userId,
		?int $nextPublishTime
	): Response {
		if (!$httpCacheable || ($userId !== null) || ($this->request->getMethod() !== 'GET')) {
			return $response;
		}

		$maxAge = $this->httpCacheService->getMaxAge($nextPublishTime);
		if ($maxAge <= 0) {
			return $response;
		}

		return $this->httpCacheService->apply($response, $body, $maxAge);
	}

	/**
	 * Waits before a page render is tried again after it met a locked file.
	 *
	 * @param int $milliseconds
	 */
	protected function waitBeforeRetry(int $milliseconds): void
	{
		usleep($milliseconds * 1000);
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $site
	 * @param string $asset
	 * @param string $assetsETag
	 *
	 * @return Response
	 */
	public function getAsset(string $site, string $asset, string $assetsETag = ''): Response
	{
		return $this->getAssetResponse($site, [ $asset ], $assetsETag, false);
	}

	/**
	 * Answers with the first of the given assets of a website that exists.
	 *
	 * @param string   $site
	 * @param string[] $assets        candidate asset names, in order of preference
	 * @param string   $assetsETag
	 * @param bool     $emptyNotFound answer with an empty plain 404 (instead of an HTML page) if none exists
	 *
	 * @return Response
	 */
	protected function getAssetResponse(string $site, array $assets, string $assetsETag, bool $emptyNotFound): Response
	{
		$userId = $this->userSession->isLoggedIn() ? $this->userSession->getUser()->getUID() : null;

		try {
			$picoAsset = null;
			$notFoundException = null;
			foreach ($assets as $asset) {
				try {
					$picoAsset = $this->websitesService->getAsset($site, $asset, $userId);
					break;
				} catch (AssetInvalidPathException | AssetNotFoundException $e) {
					$notFoundException = $e;
				}
			}

			if ($picoAsset === null) {
				if ($emptyNotFound) {
					return new DataDisplayResponse('', Http::STATUS_NOT_FOUND, [ 'Content-Type' => 'text/plain' ]);
				}

				throw $notFoundException ?? new AssetNotFoundException($site, '');
			}

			$response = new PicoAssetResponse($picoAsset, (bool) $assetsETag);

			$assetETag = $picoAsset->getETag();
			$clientETag = $this->request->getHeader('If-None-Match');
			if ($assetETag && $clientETag) {
				if (preg_match('/^"?' . preg_quote($assetETag, '/') . '(?>"?$|-)/', $clientETag)) {
					return new NotModifiedResponse($response);
				}
			}

			return $response;
		} catch (WebsiteNotFoundException | WebsiteInvalidOwnerException $e) {
			return new NotFoundResponse($this->l10n->t(
				'The requested website could not be found on the server. Maybe the website was deleted?'
			));
		} catch (WebsiteInvalidFilesystemException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'The file and directory structure of this website appears to be broken und thus could not be accessed.'
			));
		} catch (WebsiteNotPermittedException $e) {
			if ($userId === null) {
				return new RedirectResponse($this->urlGenerator->linkToRoute(
					'core.login.showLoginForm',
					[ 'redirect_url' => $this->request->getRequestUri() ]
				));
			}

			return new NotPermittedResponse($this->l10n->t(
				'You don\'t have access to this private website. Maybe the share was deleted or has expired?'
			));
		} catch (FilesystemNotLocalException $e) {
			return new InternalServerErrorResponse($this->l10n->t(
				'This website is hosted on a non-local storage and thus could not be accessed.'
			));
		} catch (AssetInvalidPathException | AssetNotFoundException $e) {
			return new NotFoundResponse($this->l10n->t(
				'The requested website asset could not be found on the server. Maybe the asset was deleted?'
			));
		} catch (AssetNotPermittedException $e) {
			return new NotPermittedResponse($this->l10n->t(
				'You don\'t have access to this website asset. Maybe the share was deleted or has expired?'
			));
		}
	}
}
