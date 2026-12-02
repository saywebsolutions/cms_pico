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

namespace OCA\CMSPico\Tests\Unit\Model;

use OCA\CMSPico\AppInfo\Application;
use OCA\CMSPico\Model\Website;
use OCA\CMSPico\Service\ConfigService;
use OCA\CMSPico\Service\MiscService;
use OCA\CMSPico\Service\ThemesService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class WebsiteTest extends TestCase
{
	private const NEXTCLOUD_BASE = 'https://cloud.example.org';

	private function createWebsite(string $customDomainsValue, string $site = 'my_site'): Website
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')
			->willReturnCallback(function (string $app, string $key, string $default) use ($customDomainsValue) {
				return ($key === ConfigService::CUSTOM_DOMAINS) ? $customDomainsValue : $default;
			});
		$configService = new ConfigService($config, new NullLogger());

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')
			->willReturnCallback(function (string $route, array $parameters) {
				$this->assertSame(Application::APP_NAME . '.Pico.getPage', $route);
				return '/index.php/apps/cms_pico/pico/' . $parameters['site'] . '/' . $parameters['page'];
			});
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(function (string $url) {
				return self::NEXTCLOUD_BASE . $url;
			});

		return new Website(
			['user_id' => 'admin', 'name' => 'My Site', 'site' => $site, 'path' => '/my_site/'],
			$config,
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$urlGenerator,
			$configService,
			$this->createMock(ThemesService::class),
			$this->createMock(MiscService::class)
		);
	}

	public function testCustomDomainRequestedViaProxy(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		// requests through the pico_proxy routes are served from the domain root
		$this->assertSame('/', $website->getWebsiteUrl(true));
		$this->assertSame('https://example.com/blog/post', $website->getCanonicalUrl('blog/post'));
	}

	public function testCustomDomainRequestedViaNextcloudRoute(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		// requests through the /pico/ route use Nextcloud URLs, the canonical URL still points to the domain
		$this->assertStringStartsWith('/index.php/apps/cms_pico/pico/my_site/', $website->getWebsiteUrl(false));
		$this->assertSame('https://example.com/blog/post', $website->getCanonicalUrl('blog/post'));
	}

	public function testNoCustomDomain(): void
	{
		$website = $this->createWebsite('{"example.com": "other_site"}');

		$this->assertSame(
			self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/blog/post',
			$website->getCanonicalUrl('blog/post')
		);
	}

	public function testNoCustomDomainsConfigured(): void
	{
		$website = $this->createWebsite('');

		$this->assertSame(
			self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/about',
			$website->getCanonicalUrl('about')
		);
	}

	public function testFirstListedDomainWins(): void
	{
		$website = $this->createWebsite('{"www.example.com": "my_site", "example.com": "my_site"}');

		$this->assertSame('https://www.example.com/blog/post', $website->getCanonicalUrl('blog/post'));
	}

	public function testStartPageWithCustomDomain(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		$this->assertSame('https://example.com/', $website->getCanonicalUrl(''));
		$this->assertSame('https://example.com/', $website->getCanonicalUrl('index'));
	}

	public function testStartPageWithoutCustomDomain(): void
	{
		$website = $this->createWebsite('');

		$expected = self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/';
		$this->assertSame($expected, $website->getCanonicalUrl(''));
		$this->assertSame($expected, $website->getCanonicalUrl('index'));
	}

	public function testIndexPagesOfSubfoldersDropIndex(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		$this->assertSame('https://example.com/blog', $website->getCanonicalUrl('blog/index'));
		$this->assertSame('https://example.com/blog', $website->getCanonicalUrl('blog/'));
	}

	public function testQueryStringAndFragmentAreStripped(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		$this->assertSame('https://example.com/blog/post', $website->getCanonicalUrl('blog/post?q=x&y=1'));
		$this->assertSame('https://example.com/blog/post', $website->getCanonicalUrl('blog/post#comments'));
		$this->assertSame('https://example.com/', $website->getCanonicalUrl('?q=x'));

		$website = $this->createWebsite('');
		$this->assertSame(
			self::NEXTCLOUD_BASE . '/index.php/apps/cms_pico/pico/my_site/search',
			$website->getCanonicalUrl('search?q=pico#top')
		);
	}

	public function testPagePathIsEncodedLikeLinkFilter(): void
	{
		$website = $this->createWebsite('{"example.com": "my_site"}');

		$this->assertSame(
			'https://example.com/blog/tags/.ppk',
			$website->getCanonicalUrl('blog/tags/.ppk')
		);
		$this->assertSame(
			'https://example.com/blog/a%20b%22%3C%3E',
			$website->getCanonicalUrl('blog/a b"<>')
		);
	}
}
