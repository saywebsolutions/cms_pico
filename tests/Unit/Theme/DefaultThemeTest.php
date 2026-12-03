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

namespace OCA\CMSPico\Tests\Unit\Theme;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

class DefaultThemeTest extends TestCase
{
	private const THEME_DIR = __DIR__ . '/../../../appdata/themes/default/';

	private function renderBase(array $variables): string
	{
		$twig = new Environment(new ArrayLoader([
			'base.twig' => file_get_contents(self::THEME_DIR . 'base.twig'),
			'partials/nav.twig' => '',
		]), ['autoescape' => 'html', 'strict_variables' => false]);
		$twig->addFilter(new TwigFilter('link', function (string $page) {
			return '/' . $page;
		}));

		return $twig->render('base.twig', $variables);
	}

	public function testBaseTemplateHasExactlyOneCanonicalLinkInHead(): void
	{
		$html = $this->renderBase(['canonical_url' => 'https://example.com/blog/post']);

		$head = substr($html, 0, (int) strpos($html, '</head>'));
		$this->assertSame(1, substr_count($html, 'rel="canonical"'));
		$this->assertSame(1, substr_count($head, '<link rel="canonical" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;blog&#x2F;post">'));
	}

	public function testCanonicalHrefIsEscaped(): void
	{
		$html = $this->renderBase(['canonical_url' => 'https://example.com/a"b<c>&d']);

		$this->assertStringContainsString(
			'<link rel="canonical" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;a&quot;b&lt;c&gt;&amp;d">',
			$html
		);
	}

	private function renderHead(array $variables): string
	{
		$html = $this->renderBase($variables);
		return substr($html, 0, (int) strpos($html, '</head>'));
	}

	public function testOgTitleUsesPageTitle(): void
	{
		$head = $this->renderHead(['site_title' => 'My Site', 'meta' => ['title' => 'Hello']]);

		$this->assertSame(1, substr_count($head, 'property="og:title"'));
		$this->assertStringContainsString('<meta property="og:title" content="Hello">', $head);
	}

	public function testOgTitleFallsBackToSiteTitle(): void
	{
		$head = $this->renderHead(['site_title' => 'My Site', 'meta' => []]);
		$this->assertStringContainsString('<meta property="og:title" content="My&#x20;Site">', $head);

		$head = $this->renderHead(['site_title' => 'My Site', 'meta' => ['title' => '']]);
		$this->assertStringContainsString('<meta property="og:title" content="My&#x20;Site">', $head);

		$head = $this->renderHead(['site_title' => 'My Site']);
		$this->assertStringContainsString('<meta property="og:title" content="My&#x20;Site">', $head);
	}

	public function testOgSiteNameIsSiteTitle(): void
	{
		$head = $this->renderHead(['site_title' => 'Site', 'meta' => ['title' => 'Page']]);

		$this->assertSame(1, substr_count($head, 'property="og:site_name"'));
		$this->assertStringContainsString('<meta property="og:site_name" content="Site">', $head);
	}

	public function testOgUrlMatchesCanonical(): void
	{
		$head = $this->renderHead(['canonical_url' => 'https://example.com/blog/post']);

		$this->assertStringContainsString(
			'<meta property="og:url" content="https&#x3A;&#x2F;&#x2F;example.com&#x2F;blog&#x2F;post">',
			$head
		);
		$this->assertStringContainsString(
			'<link rel="canonical" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;blog&#x2F;post">',
			$head
		);
	}

	public function testOgUrlOmittedWithoutCanonical(): void
	{
		$this->assertStringNotContainsString('og:url', $this->renderHead([]));
		$this->assertStringNotContainsString('og:url', $this->renderHead(['canonical_url' => '']));
	}

	public function testOgDescriptionStripsTags(): void
	{
		$head = $this->renderHead(['meta' => ['description' => 'A <b>bold</b> text']]);

		$this->assertStringContainsString(
			'<meta property="og:description" content="A&#x20;bold&#x20;text">',
			$head
		);
	}

	public function testOgDescriptionOmittedWhenMissing(): void
	{
		$this->assertStringNotContainsString('og:description', $this->renderHead(['meta' => []]));
		$this->assertStringNotContainsString('og:description', $this->renderHead(['meta' => ['description' => '']]));
	}

	public function testOgTypeIsArticleWhenDated(): void
	{
		$head = $this->renderHead(['meta' => ['date' => '2026-01-01']]);

		$this->assertStringContainsString('<meta property="og:type" content="article">', $head);
		$this->assertStringNotContainsString('content="website"', $head);
	}

	public function testOgTypeIsWebsiteWithoutDate(): void
	{
		$this->assertStringContainsString(
			'<meta property="og:type" content="website">',
			$this->renderHead(['meta' => []])
		);
		$this->assertStringContainsString(
			'<meta property="og:type" content="website">',
			$this->renderHead(['meta' => ['date' => '']])
		);
	}

	public function testTwitterCardIsSummary(): void
	{
		$head = $this->renderHead([]);

		$this->assertSame(1, substr_count($head, 'name="twitter:card"'));
		$this->assertStringContainsString('<meta name="twitter:card" content="summary">', $head);
	}

	public function testOgTagsAreAfterCanonicalLink(): void
	{
		$head = $this->renderHead(['canonical_url' => 'https://example.com/']);

		$this->assertGreaterThan(strpos($head, 'rel="canonical"'), strpos($head, 'og:title'));
		$this->assertStringNotContainsString('og:image', $head);
	}

	public function testOgValuesAreEscaped(): void
	{
		$hostile = '"><script>&';
		$escaped = '&quot;&gt;&lt;script&gt;&amp;';
		$head = $this->renderHead([
			'site_title' => $hostile,
			'canonical_url' => $hostile,
			'meta' => ['title' => $hostile, 'description' => '"a" & \'b\' > c'],
		]);

		$this->assertStringNotContainsString('<script>', $head);
		$this->assertStringContainsString('<meta property="og:title" content="' . $escaped . '">', $head);
		$this->assertStringContainsString('<meta property="og:site_name" content="' . $escaped . '">', $head);
		$this->assertStringContainsString('<meta property="og:url" content="' . $escaped . '">', $head);
		$this->assertStringContainsString(
			'<meta property="og:description" content="&quot;a&quot;&#x20;&amp;&#x20;&#x27;b&#x27;&#x20;&gt;&#x20;c">',
			$head
		);
	}

	public function testPageTemplatesExtendBaseWithoutOwnCanonicalLink(): void
	{
		foreach (['index', 'blog-index', 'blog-tags', 'blog-tag', 'search'] as $template) {
			$source = file_get_contents(self::THEME_DIR . $template . '.twig');
			$this->assertStringContainsString('{% extends "base.twig" %}', $source, $template);
			$this->assertStringNotContainsString('canonical', $source, $template);
			$this->assertStringNotContainsString('og:', $source, $template);
		}
	}

	private const NAMED_COLOURS = [
		'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond',
		'blue', 'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate', 'coral', 'cornflowerblue',
		'cornsilk', 'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen', 'darkgrey',
		'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon',
		'darkseagreen', 'darkslateblue', 'darkslategray', 'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink',
		'deepskyblue', 'dimgray', 'dimgrey', 'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia',
		'gainsboro', 'ghostwhite', 'gold', 'goldenrod', 'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink',
		'indianred', 'indigo', 'ivory', 'khaki', 'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue',
		'lightcoral', 'lightcyan', 'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey', 'lightpink',
		'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray', 'lightslategrey', 'lightsteelblue',
		'lightyellow', 'lime', 'limegreen', 'linen', 'magenta', 'maroon', 'mediumaquamarine', 'mediumblue',
		'mediumorchid', 'mediumpurple', 'mediumseagreen', 'mediumslateblue', 'mediumspringgreen', 'mediumturquoise',
		'mediumvioletred', 'midnightblue', 'mintcream', 'mistyrose', 'moccasin', 'navajowhite', 'navy', 'oldlace',
		'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod', 'palegreen', 'paleturquoise',
		'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue', 'purple', 'rebeccapurple',
		'red', 'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell', 'sienna',
		'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen', 'steelblue', 'tan', 'teal',
		'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke', 'yellow', 'yellowgreen',
	];

	private function readStylesheet(): string
	{
		return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::THEME_DIR . 'style.css'));
	}

	/**
	 * Finds the block opened by the first match of $selectorPattern and returns
	 * [offset of the selector, offset after the closing brace, block body].
	 */
	private function findBlock(string $css, string $selectorPattern): ?array
	{
		if (!preg_match($selectorPattern, $css, $match, PREG_OFFSET_CAPTURE)) {
			return null;
		}
		$start = $match[0][1];
		$open = strpos($css, '{', $start);
		if ($open === false) {
			return null;
		}
		$depth = 0;
		for ($i = $open, $length = strlen($css); $i < $length; $i++) {
			if ($css[$i] === '{') {
				$depth++;
			} elseif ($css[$i] === '}') {
				$depth--;
				if ($depth === 0) {
					return [$start, $i + 1, substr($css, $open + 1, $i - $open - 1)];
				}
			}
		}
		return null;
	}

	private function rootBlock(string $css): array
	{
		$block = $this->findBlock($css, '/(?<![\w-]):root\s*\{/');
		$this->assertNotNull($block, 'style.css has no :root block');
		return $block;
	}

	private function darkBlock(string $css): array
	{
		$block = $this->findBlock($css, '/@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\s*\{/');
		$this->assertNotNull($block, 'style.css has no @media (prefers-color-scheme: dark) block');
		return $block;
	}

	/** @return array<string, string> custom property name => value */
	private function customProperties(string $body): array
	{
		preg_match_all('/(--[\w-]+)\s*:\s*([^;{}]+);/', $body, $matches, PREG_SET_ORDER);
		$properties = [];
		foreach ($matches as $match) {
			$properties[$match[1]] = trim($match[2]);
		}
		return $properties;
	}

	/** @return string[] the literal colours found in declaration values of $css */
	private function literalColours(string $css): array
	{
		preg_match_all('/[\w-]+\s*:\s*([^;{}]+)(?:;|(?=\}))/', $css, $matches);
		$found = [];
		$named = '/(?<![\w-])(' . implode('|', self::NAMED_COLOURS) . ')(?![\w-])/i';
		foreach ($matches[1] as $value) {
			$value = (string) preg_replace('/var\(\s*--[\w-]+\s*\)/', '', $value);
			if (preg_match_all('/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\s*\(/i', $value, $hits)) {
				array_push($found, ...$hits[0]);
			}
			if (preg_match_all($named, $value, $hits)) {
				array_push($found, ...$hits[0]);
			}
		}
		return $found;
	}

	private function hexToLuminance(string $hex): float
	{
		$hex = ltrim($hex, '#');
		if (strlen($hex) === 3) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$channels = [];
		foreach ([0, 2, 4] as $offset) {
			$c = hexdec(substr($hex, $offset, 2)) / 255;
			$channels[] = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
		}
		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	private function contrast(string $foreground, string $background): float
	{
		$a = $this->hexToLuminance($foreground);
		$b = $this->hexToLuminance($background);
		return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
	}

	public function testRootDeclaresLightAndDarkColorScheme(): void
	{
		[, , $body] = $this->rootBlock($this->readStylesheet());
		$this->assertMatchesRegularExpression('/(?<![\w-])color-scheme\s*:\s*light\s+dark\s*;/', $body);
	}

	public function testDarkBlockRedefinesAllRootColourProperties(): void
	{
		$css = $this->readStylesheet();
		[, , $rootBody] = $this->rootBlock($css);
		[, , $darkBody] = $this->darkBlock($css);

		$this->assertMatchesRegularExpression('/^\s*:root\s*\{/', $darkBody);
		$root = $this->customProperties($rootBody);
		$dark = $this->customProperties($darkBody);
		$this->assertNotEmpty($root);
		ksort($root);
		ksort($dark);
		$this->assertSame(array_keys($root), array_keys($dark));
		foreach (['--color-bg', '--color-text', '--color-link'] as $name) {
			$this->assertNotSame($root[$name], $dark[$name], $name);
		}
	}

	public function testLightValuesAreUnchanged(): void
	{
		[, , $body] = $this->rootBlock($this->readStylesheet());
		$root = $this->customProperties($body);

		$this->assertSame('#fff', $root['--color-bg']);
		$this->assertSame('#333', $root['--color-text']);
		$this->assertSame('#0066cc', $root['--color-link']);
		$this->assertSame('#666', $root['--color-muted']);
		$this->assertSame('#f5f5f5', $root['--color-code-bg']);
		$this->assertSame('#ddd', $root['--color-border']);
		$this->assertSame('#eee', $root['--color-border-light']);
		$this->assertSame('#f0f0f0', $root['--color-tag-bg']);
		$this->assertSame('#555', $root['--color-tag-text']);
		$this->assertSame('#999', $root['--color-footer']);
		$this->assertSame('#1a1a1a', $root['--color-title']);
		$this->assertSame('rgba(130, 180, 220, 0.15)', $root['--color-grid']);
	}

	public function testNoLiteralColourOutsideCustomPropertyBlocks(): void
	{
		$css = $this->readStylesheet();
		[$darkStart, $darkEnd] = $this->darkBlock($css);
		$css = substr($css, 0, $darkStart) . substr($css, $darkEnd);
		[$rootStart, $rootEnd] = $this->rootBlock($css);
		$rest = substr($css, 0, $rootStart) . substr($css, $rootEnd);

		$this->assertStringContainsString('var(--color-text)', $rest);
		$this->assertSame([], $this->literalColours($rest));
	}

	public function testColourCheckDetectsLiterals(): void
	{
		$this->assertSame(
			['#fff', 'rgba(', 'Red'],
			$this->literalColours('#x a { color: #fff; border: 1px solid rgba(0, 0, 0, 0.1); background: Red }')
		);
		$this->assertSame([], $this->literalColours('#search-input { color: var(--color-text); background: transparent; }'));
	}

	public function testBodyTextAndLinksMeetContrastInBothSchemes(): void
	{
		$css = $this->readStylesheet();
		[, , $rootBody] = $this->rootBlock($css);
		[, , $darkBody] = $this->darkBlock($css);

		foreach (['light' => $this->customProperties($rootBody), 'dark' => $this->customProperties($darkBody)] as $scheme => $p) {
			foreach (['--color-text', '--color-link'] as $name) {
				$this->assertGreaterThanOrEqual(
					4.5,
					$this->contrast($p[$name], $p['--color-bg']),
					$scheme . ' ' . $name . ' on --color-bg'
				);
			}
		}
	}

	public function testRemarkThemeFollowsDeviceColourScheme(): void
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'index.twig');
		preg_match('#<script nonce="\{\{ config.csp_nonce \}\}">\s*var remark_config = \{.*?\};\s*</script>#s', $source, $match);
		$this->assertNotEmpty($match, 'inline remark_config script with nonce not found');
		$script = $match[0];

		$this->assertDoesNotMatchRegularExpression('/theme\s*:\s*[\'"]light[\'"]\s*,/', $script);
		$this->assertStringContainsString("matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'", $script);
		$this->assertStringNotContainsString('localStorage', $source);
		$this->assertStringNotContainsString('sessionStorage', $source);
		$this->assertStringNotContainsString('document.cookie', $source);
	}

	public function testSearchInlineStyleUsesThemeProperties(): void
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'search.twig');
		$this->assertSame(1, preg_match('#<style nonce="\{\{ config.csp_nonce \}\}">(.*?)</style>#s', $source, $match));
		$style = $match[1];

		$this->assertSame([], $this->literalColours($style));
		$this->assertMatchesRegularExpression('/mark\s*\{[^}]*var\(--color-mark-bg\)/', $style);
		$this->assertMatchesRegularExpression('/#search-input\s*\{[^}]*var\(--color-input-bg\)/', $style);
	}
}
