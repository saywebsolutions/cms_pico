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

namespace OCA\CMSPico\Tests\Unit\Pico;

use OCA\CMSPico\Pico;
use OCA\CMSPico\Service\PicoService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the HTML cleaner Pico runs over page content: <code> may name the language of a code block
 * (for the default theme's highlighting) from a fixed list; nothing else carries a class.
 */
class HtmlPurifierTest extends TestCase
{
	private const LANGUAGE_CLASSES = [
		'language-bash', 'language-sh', 'language-shell', 'language-console', 'language-php', 'language-sql',
		'language-javascript', 'language-js', 'language-yaml', 'language-yml', 'language-apache', 'language-nginx',
		'language-ini', 'language-dockerfile', 'language-xml', 'language-html', 'language-text', 'language-plaintext',
	];

	private function purify(string $html): string
	{
		$dir = sys_get_temp_dir() . '/cms_pico_purifier';
		$pico = new Pico($dir, $dir . '/config/', $dir . '/plugins/', $dir . '/themes/', false, $this->createMock(PicoService::class));
		return $pico->getHtmlPurifier()->purify($html);
	}

	public static function languageClassProvider(): array
	{
		return array_combine(self::LANGUAGE_CLASSES, array_map(fn (string $class) => [$class], self::LANGUAGE_CLASSES));
	}

	#[DataProvider('languageClassProvider')]
	public function testListedLanguageClassStaysOnCode(string $class): void
	{
		$html = '<pre><code class="' . $class . '">echo 1;' . "\n" . '</code></pre>';
		$this->assertSame($html, $this->purify($html));
	}

	public function testListHasExactlyEighteenClasses(): void
	{
		$this->assertCount(18, array_unique(self::LANGUAGE_CLASSES));
	}

	public static function droppedClassProvider(): array
	{
		return [
			'unknown language' => ['language-python'],
			'other class' => ['foo'],
			'highlighter class' => ['hljs'],
			'language without prefix' => ['php'],
		];
	}

	#[DataProvider('droppedClassProvider')]
	public function testOtherClassesAreDroppedFromCode(string $class): void
	{
		$this->assertSame('<pre><code>x</code></pre>', $this->purify('<pre><code class="' . $class . '">x</code></pre>'));
	}

	public function testOnlyTheListedClassIsKeptOfSeveral(): void
	{
		$this->assertSame(
			'<pre><code class="language-php">x</code></pre>',
			$this->purify('<pre><code class="language-php foo">x</code></pre>')
		);
	}

	public static function otherElementProvider(): array
	{
		return [
			'pre' => ['<pre class="language-php">x</pre>', '<pre>x</pre>'],
			'span' => ['<p><span class="language-php">x</span></p>', '<p><span>x</span></p>'],
			'div' => ['<div class="language-php">x</div>', '<div>x</div>'],
			'p' => ['<p class="language-php">x</p>', '<p>x</p>'],
			'a' => ['<p><a href="/page" class="language-php">x</a></p>', '<p><a href="/page">x</a></p>'],
			'p with other class' => ['<p class="foo">x</p>', '<p>x</p>'],
			'inline code with other class' => ['<p><code class="foo">x</code></p>', '<p><code>x</code></p>'],
		];
	}

	#[DataProvider('otherElementProvider')]
	public function testOtherElementsKeepNoClass(string $html, string $expected): void
	{
		$this->assertSame($expected, $this->purify($html));
	}

	public function testLinksStillGetRelAndTarget(): void
	{
		$purified = $this->purify('<p><a href="https://example.org/" target="_blank">x</a></p>');
		$this->assertStringContainsString('target="_blank"', $purified);
		$this->assertMatchesRegularExpression('/rel="[^"]*noopener[^"]*"/', $purified);
		$this->assertMatchesRegularExpression('/rel="[^"]*nofollow[^"]*"/', $purified);
	}

	public function testDataUrisStayExcluded(): void
	{
		$purified = $this->purify('<p><img src="data:image/svg+xml;base64,PHN2Zy8+" alt="x"></p>');
		$this->assertStringNotContainsString('data:', $purified);
	}
}
