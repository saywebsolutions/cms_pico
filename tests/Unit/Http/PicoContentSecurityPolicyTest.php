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

namespace OCA\CMSPico\Tests\Unit\Http;

use OCA\CMSPico\Http\PicoContentSecurityPolicy;
use OCA\CMSPico\Service\ConfigService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class PicoContentSecurityPolicyTest extends TestCase
{
	/** @var string value of the comments_url app setting */
	private $commentsUrl = '';

	/** @var ContainerInterface|null the server container before this test */
	private $previousServer;

	/** @var bool whether this test put its stand-in server container in place */
	private $serverReplaced = false;

	protected function setUp(): void
	{
		$this->commentsUrl = '';

		// PicoContentSecurityPolicy reads the app settings through \OC::$server; without a running server,
		// these tests provide a stand-in
		if (!class_exists('OC')) {
			class_alias(CspServerStandIn::class, 'OC');
		}

		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')->willReturnCallback(function (string $key): string {
			return ($key === ConfigService::COMMENTS_URL) ? $this->commentsUrl : '';
		});

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn (string $id): bool => $id === ConfigService::class);
		$container->method('get')->willReturnCallback(function (string $id) use ($configService) {
			if ($id !== ConfigService::class) {
				throw new \RuntimeException('Unexpected service in test: ' . $id);
			}
			return $configService;
		});

		$this->previousServer = \OC::$server;
		\OC::$server = $container;
		$this->serverReplaced = true;
	}

	protected function tearDown(): void
	{
		if ($this->serverReplaced) {
			\OC::$server = $this->previousServer;
			$this->serverReplaced = false;
		}
	}

	/** @return array<string,string> directive => sources */
	private function directives(): array
	{
		$directives = [];
		foreach (explode(';', (new PicoContentSecurityPolicy())->buildPolicy()) as $directive) {
			$directive = trim($directive);
			if ($directive === '') {
				continue;
			}
			$parts = explode(' ', $directive, 2);
			$directives[$parts[0]] = $parts[1] ?? '';
		}
		return $directives;
	}

	public function testScriptsOnlyFromTheWebsiteWithoutInlineCodeOrNonce(): void
	{
		$directives = $this->directives();

		$this->assertArrayHasKey('script-src', $directives);
		$this->assertSame("'self'", $directives['script-src']);
		$this->assertStringNotContainsString('unsafe-inline', $directives['script-src']);
		$this->assertStringNotContainsString('unsafe-eval', $directives['script-src']);
		$this->assertStringNotContainsString('nonce-', $directives['script-src']);
		$this->assertStringNotContainsString('strict-dynamic', $directives['script-src']);
	}

	public function testScriptsAlsoFromTheCommentsOrigin(): void
	{
		$this->commentsUrl = 'https://comments.example:8443/remark42/';
		$directives = $this->directives();

		$this->assertSame("'self' https://comments.example:8443", $directives['script-src']);
		$this->assertStringNotContainsString('unsafe-inline', $directives['script-src']);
		$this->assertStringContainsString('https://comments.example:8443', $directives['connect-src']);
		$this->assertStringContainsString('https://comments.example:8443', $directives['frame-src']);
	}

	public function testOtherDirectivesAreAsBefore(): void
	{
		$directives = $this->directives();

		$this->assertSame("'self' 'unsafe-inline'", $directives['style-src']);
		$this->assertSame("'self' blob:", $directives['img-src']);
		$this->assertSame("'self' data:", $directives['font-src']);
		$this->assertSame("'self'", $directives['connect-src']);
		$this->assertSame("'self'", $directives['media-src']);
		$this->assertSame("'self'", $directives['frame-src']);
		$this->assertSame("'self'", $directives['frame-ancestors']);
		$this->assertArrayNotHasKey('object-src', $directives, 'no object source allowed');
	}
}

/**
 * Stand-in for Nextcloud's \OC class (aliased to it in PicoContentSecurityPolicyTest::setUp()) when no server is loaded.
 */
class CspServerStandIn
{
	/** @var ContainerInterface|null */
	public static $server;
}
