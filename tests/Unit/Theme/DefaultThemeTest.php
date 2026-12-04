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
use Twig\TwigFunction;

class DefaultThemeTest extends TestCase
{
	private const THEME_DIR = __DIR__ . '/../../../appdata/themes/default/';

	/** Verbatim copies of the templates as they were before the language support. */
	private const TEMPLATES = ['base', 'index', 'search', 'blog-index', 'blog-tags', 'blog-tag', 'partials/nav', 'partials/post-item', 'partials/post-nav', 'partials/comment-counts'];

	/**
	 * Renders a real template of the default theme.
	 */
	private function render(string $template, array $variables, array $pages = [], array $folders = [], array $sources = []): string
	{
		$templates = [];
		foreach (self::TEMPLATES as $name) {
			$templates[$name . '.twig'] = $sources[$name] ?? (string) file_get_contents(self::THEME_DIR . $name . '.twig');
		}
		$twig = new Environment(new ArrayLoader($templates), ['autoescape' => 'html', 'strict_variables' => false]);
		$twig->addFilter(new TwigFilter('link', function (string $page) {
			return '/' . $page;
		}));
		$twig->addFilter(new TwigFilter('sort_by', function ($items) {
			return $items;
		}));
		$twig->addFunction(new TwigFunction('pages', function (string $start = '') use ($pages, $folders) {
			if (isset($folders[$start])) {
				return $folders[$start];
			}
			return $start === 'blog' ? $pages : [];
		}));

		return $twig->render($template . '.twig', $variables);
	}

	private function renderBase(array $variables): string
	{
		return $this->render('base', $variables);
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

	public function testHeadAnnouncesTheAtomFeed(): void
	{
		$head = $this->renderHead(['site_title' => 'My Site', 'feed_url' => 'https://example.com/feed']);

		$this->assertSame(1, substr_count($head, 'type="application/atom+xml"'));
		$this->assertStringContainsString(
			'<link rel="alternate" type="application/atom+xml" title="My&#x20;Site" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;feed">',
			$head
		);
	}

	public function testFeedLinkIsEscapedAndOmittedWithoutFeedUrl(): void
	{
		$head = $this->renderHead(['site_title' => '"><script>&', 'feed_url' => 'https://example.com/"feed']);
		$this->assertStringContainsString(
			'title="&quot;&gt;&lt;script&gt;&amp;" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;&quot;feed">',
			$head
		);

		$this->assertStringNotContainsString('application/atom+xml', $this->renderHead(['site_title' => 'My Site']));
	}

	public static function faviconProvider(): array
	{
		return [
			'png' => [
				'https://example.com/assets-abc/favicon.png',
				'image/png',
				'<link rel="icon" type="image&#x2F;png" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;assets-abc&#x2F;favicon.png">',
			],
			'ico' => [
				'https://example.com/assets-abc/favicon.ico',
				'image/x-icon',
				'<link rel="icon" type="image&#x2F;x-icon" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;assets-abc&#x2F;favicon.ico">',
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('faviconProvider')]
	public function testHeadLinksTheWebsiteIcon(string $url, string $type, string $expectedLink): void
	{
		$html = $this->renderBase(['site_title' => 'My Site', 'favicon_url' => $url, 'favicon_type' => $type]);
		$head = substr($html, 0, (int) strpos($html, '</head>'));

		$this->assertSame(1, substr_count($html, 'rel="icon"'));
		$this->assertStringContainsString($expectedLink, $head);
	}

	public function testIconLinkIsEscaped(): void
	{
		$head = $this->renderHead(['favicon_url' => 'https://example.com/"><script>&', 'favicon_type' => 'image/png"x']);

		$this->assertStringContainsString(
			'<link rel="icon" type="image&#x2F;png&quot;x" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;&quot;&gt;&lt;script&gt;&amp;">',
			$head
		);
	}

	public function testNoIconLinkWithoutWebsiteIcon(): void
	{
		$this->assertStringNotContainsString('rel="icon"', $this->renderBase(['site_title' => 'My Site']));
		$this->assertStringNotContainsString(
			'rel="icon"',
			$this->renderBase(['site_title' => 'My Site', 'favicon_url' => null, 'favicon_type' => null])
		);
	}

	private const LOGO = ['logo_url' => 'https://example.com/assets-abc/logo.png', 'logo_width' => 163, 'logo_height' => 96];

	/**
	 * @return string the header element as rendered, from its start tag up to its end tag
	 */
	private function headerElement(string $html): string
	{
		$this->assertSame(1, preg_match('#<header[ >].*?</header>#s', $html, $match));
		return $match[0];
	}

	public function testHeaderHomeLinkShowsTheLogo(): void
	{
		$html = $this->renderPage('about', ['site_title' => 'My Site'] + self::LOGO);
		$header = $this->headerElement($html);

		$this->assertStringStartsWith('<header class="has-logo">', $header);
		$this->assertSame(1, substr_count($html, '<h1'));
		$this->assertSame(1, preg_match('#<h1>(.*?)</h1>#s', $header, $h1));
		$this->assertSame(
			'<a href="/"><img src="https&#x3A;&#x2F;&#x2F;example.com&#x2F;assets-abc&#x2F;logo.png" alt="My&#x20;Site"'
				. ' width="163" height="96"></a>',
			$h1[1]
		);
		// the image takes the place of the title text
		$this->assertSame('', trim(strip_tags($h1[1])));
		$this->assertStringNotContainsString('>My Site<', $header);
		$this->assertSame(1, substr_count($html, '<img'));
	}

	public function testLogoNeedsUrlAndSize(): void
	{
		foreach (['logo_url', 'logo_width', 'logo_height'] as $missing) {
			$html = $this->renderPage('about', ['site_title' => 'My Site', $missing => null] + self::LOGO);
			$this->assertStringNotContainsString('<img', $html, $missing);
			$this->assertStringContainsString('<h1><a href="/">My Site</a></h1>', $html, $missing);
		}
	}

	public function testHeaderWithoutLogoIsUnchanged(): void
	{
		// the header as rendered before the logo, byte for byte
		$expected = "<header>\n        <h1><a href=\"/\">My Site</a></h1>\n        <nav>\n    <ul>\n"
			. "        <li><a href=\"/\">Home</a></li>\n"
			. "        <li><a href=\"/blog\">Blog</a></li>\n"
			. "        <li><a href=\"/blog/tags\">Tags</a></li>\n"
			. "        <li><a href=\"/blog/search\">Search</a></li>\n"
			. "    </ul>\n</nav>\n"
			. "        <p class=\"lang-switch\"><span lang=\"en\" aria-current=\"true\">EN</span>"
			. "<a href=\"&#x2F;fr&#x2F;about\" lang=\"fr\" hreflang=\"fr\">FR</a>"
			. "<a href=\"&#x2F;es&#x2F;about\" lang=\"es\" hreflang=\"es\">ES</a></p>\n"
			. "        <button type=\"button\" id=\"theme-toggle\" aria-label=\"Switch&#x20;colour&#x20;scheme\" hidden>"
			. "<svg viewBox=\"0 0 16 16\" width=\"16\" height=\"16\" aria-hidden=\"true\">"
			. "<circle cx=\"8\" cy=\"8\" r=\"6.5\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.5\"/>"
			. "<path d=\"M8 1.5a6.5 6.5 0 0 1 0 13z\" fill=\"currentColor\"/></svg></button>\n"
			. "    </header>";
		foreach ([[], ['logo_url' => null, 'logo_width' => null, 'logo_height' => null]] as $variables) {
			$html = $this->renderPage('about', ['site_title' => 'My Site'] + $variables);
			$header = $this->headerElement($html);

			$this->assertSame($expected, $header);
			$this->assertStringContainsString("<body>\n    " . $expected . "\n\n    <main>", $html);
			$this->assertSame(1, substr_count($html, '<h1'));
			$this->assertStringNotContainsString('<img', $html);
			$this->assertStringNotContainsString('has-logo', $html);
		}
	}

	public function testLogoAttributesAreEscaped(): void
	{
		$html = $this->renderPage('about', [
			'site_title' => 'A "B" <C> & D',
			'logo_url' => 'https://example.com/"><script>alert(1)</script>',
			'logo_width' => '163" onload="x',
			'logo_height' => "96' onerror='y",
		]);
		$header = $this->headerElement($html);

		$this->assertSame(1, preg_match('#<h1><a href="/"><img ([^>]*)></a></h1>#', $header, $match));
		$this->assertSame(
			'src="https&#x3A;&#x2F;&#x2F;example.com&#x2F;&quot;&gt;&lt;script&gt;alert&#x28;1&#x29;&lt;&#x2F;script&gt;"'
				. ' alt="A&#x20;&quot;B&quot;&#x20;&lt;C&gt;&#x20;&amp;&#x20;D"'
				. ' width="163&quot;&#x20;onload&#x3D;&quot;x" height="96&#x27;&#x20;onerror&#x3D;&#x27;y"',
			$match[1]
		);
		$this->assertStringNotContainsString('<script>alert', $html);
		$this->assertSame(0, preg_match('/<[^>]+\son[a-z]+=/i', $html), 'inline event handler attribute found');
	}

	public function testLogoStyleKeepsProportionsWithoutFilter(): void
	{
		$css = $this->readStylesheet();
		$img = $this->findBlock($css, '/header\.has-logo h1 img\s*\{/');
		$this->assertNotNull($img);
		$this->assertMatchesRegularExpression('/max-height\s*:\s*48px/', $img[2]);
		$this->assertMatchesRegularExpression('/(?<![\w-])width\s*:\s*auto/', $img[2]);
		$this->assertMatchesRegularExpression('/(?<![\w-])height\s*:\s*auto/', $img[2]);
		$this->assertMatchesRegularExpression('/max-width\s*:\s*100%/', $img[2]);
		$this->assertStringNotContainsString('filter', $css);
		$this->assertStringNotContainsString('logo', (string) preg_replace('/header\.has-logo/', '', $css), 'no second logo file or scheme variant');
	}

	public function testOnlyTheHeaderWithLogoIsWiderThanTheTextColumn(): void
	{
		$css = $this->readStylesheet();
		$body = $this->findBlock($css, '/(?<![\w.-])body\s*\{/');
		$this->assertMatchesRegularExpression('/max-width\s*:\s*1000px/', $body[2]);
		// header, main and footer keep the text column of before (800px body less its 2rem padding on each side)
		$this->assertMatchesRegularExpression('/padding\s*:\s*2rem\s*;/', $body[2]);
		$column = $this->findBlock($css, '/(?<![\w.-])header,\s*main,\s*footer\s*\{/');
		$this->assertNotNull($column);
		$this->assertMatchesRegularExpression('/max-width\s*:\s*calc\(800px - 4rem\)/', $column[2]);
		$this->assertMatchesRegularExpression('/margin-left\s*:\s*auto/', $column[2]);
		$this->assertMatchesRegularExpression('/margin-right\s*:\s*auto/', $column[2]);

		$header = $this->findBlock($css, '/header\.has-logo\s*\{/');
		$this->assertNotNull($header);
		$this->assertMatchesRegularExpression('/max-width\s*:\s*none/', $header[2]);
		$plain = $this->findBlock($css, '/(?<![\w.-])header\s*\{/');
		$this->assertMatchesRegularExpression('/flex-wrap\s*:\s*wrap/', $plain[2], 'the header wraps on a phone');
		$this->assertMatchesRegularExpression('/margin-bottom\s*:\s*2rem/', $plain[2]);

		// the logo shares the row: the title's own row is only for the header without a logo
		$h1 = $this->findBlock($css, '/header\.has-logo h1\s*\{/');
		$this->assertNotNull($h1);
		$this->assertMatchesRegularExpression('/flex-basis\s*:\s*auto/', $h1[2]);
		$this->assertMatchesRegularExpression('/min-width\s*:\s*0/', $h1[2]);
		$this->assertMatchesRegularExpression('/max-width\s*:\s*100%/', $h1[2]);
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

	/**
	 * @return array<string, array{0: string, 1: string}> custom property name => [light value, dark value]
	 */
	private function lightDarkPairs(string $body): array
	{
		$pairs = [];
		foreach ($this->customProperties($body) as $name => $value) {
			$this->assertSame(1, preg_match('/^light-dark\((.*)\)$/s', $value, $match), $name . ' is not light-dark()');
			$depth = 0;
			$split = null;
			for ($i = 0, $length = strlen($match[1]); $i < $length; $i++) {
				$char = $match[1][$i];
				if ($char === '(') {
					$depth++;
				} elseif ($char === ')') {
					$depth--;
				} elseif ($char === ',' && $depth === 0) {
					$this->assertNull($split, $name . ' has more than two values');
					$split = $i;
				}
			}
			$this->assertNotNull($split, $name . ' has only one value');
			$pairs[$name] = [trim(substr($match[1], 0, $split)), trim(substr($match[1], $split + 1))];
		}
		return $pairs;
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

	public function testSchemeChoiceSetsColorSchemeOnRoot(): void
	{
		$css = $this->readStylesheet();
		foreach (['light', 'dark'] as $scheme) {
			$block = $this->findBlock($css, '/(?<![\w-]):root\[data-theme="' . $scheme . '"\]\s*\{/');
			$this->assertNotNull($block, $scheme . ' rule missing');
			$this->assertMatchesRegularExpression('/^\s*color-scheme\s*:\s*' . $scheme . '\s*;\s*$/', $block[2]);
		}
	}

	public function testDeviceMediaBlockIsGone(): void
	{
		$this->assertStringNotContainsString('prefers-color-scheme', $this->readStylesheet());
	}

	public function testEachColourPropertyIsDefinedOnceWithLightDark(): void
	{
		$css = $this->readStylesheet();
		[, , $body] = $this->rootBlock($css);
		$pairs = $this->lightDarkPairs($body);

		$this->assertCount(20, $pairs);
		foreach (array_keys($pairs) as $name) {
			$this->assertStringStartsWith('--color-', $name);
			$this->assertSame(1, preg_match_all('/' . preg_quote($name, '/') . '\s*:/', $css), $name);
		}
		foreach (['--color-bg', '--color-text', '--color-link'] as $name) {
			$this->assertNotSame($pairs[$name][0], $pairs[$name][1], $name);
		}
	}

	public function testLightAndDarkValuesAreUnchanged(): void
	{
		[, , $body] = $this->rootBlock($this->readStylesheet());

		$this->assertSame([
			'--color-bg' => ['#fff', '#121212'],
			'--color-text' => ['#333', '#e0e0e0'],
			'--color-link' => ['#0066cc', '#6cb4ff'],
			'--color-muted' => ['#666', '#aaa'],
			'--color-title' => ['#1a1a1a', '#f0f0f0'],
			'--color-date' => ['#707070', '#999'],
			'--color-excerpt' => ['#555', '#bbb'],
			'--color-footer' => ['#707070', '#888'],
			'--color-code-bg' => ['#f5f5f5', '#1e1e1e'],
			'--color-border' => ['#ddd', '#444'],
			'--color-border-light' => ['#eee', '#2a2a2a'],
			'--color-tag-bg' => ['#f0f0f0', '#2a2a2a'],
			'--color-tag-text' => ['#555', '#ccc'],
			'--color-tag-hover-bg' => ['#0066cc', '#6cb4ff'],
			'--color-tag-hover-text' => ['#fff', '#121212'],
			'--color-grid' => ['rgba(130, 180, 220, 0.15)', 'rgba(130, 180, 220, 0.08)'],
			'--color-mark-bg' => ['#fff3cd', '#665200'],
			'--color-mark-text' => ['#000', '#fff'],
			'--color-input-bg' => ['#fff', '#1e1e1e'],
			'--color-input-text' => ['#000', '#e0e0e0'],
		], $this->lightDarkPairs($body));
	}

	public function testNoLiteralColourOutsideRoot(): void
	{
		$css = $this->readStylesheet();
		[$rootStart, $rootEnd] = $this->rootBlock($css);
		$rest = substr($css, 0, $rootStart) . substr($css, $rootEnd);

		$this->assertStringContainsString('var(--color-text)', $rest);
		$this->assertStringNotContainsString('light-dark(', $rest);
		$this->assertSame([], $this->literalColours($rest));
	}

	public function testToggleButtonStyle(): void
	{
		$css = $this->readStylesheet();
		$button = $this->findBlock($css, '/#theme-toggle\s*\{/');
		$this->assertNotNull($button);
		$this->assertMatchesRegularExpression('/margin-left\s*:\s*auto/', $button[2]);
		$this->assertMatchesRegularExpression('/border\s*:\s*0/', $button[2]);
		$this->assertMatchesRegularExpression('/background\s*:\s*none/', $button[2]);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-muted\)/', $button[2]);
		$this->assertDoesNotMatchRegularExpression('/display\s*:/', $button[2], 'display would override [hidden]');

		$hover = $this->findBlock($css, '/#theme-toggle:hover\s*\{/');
		$this->assertNotNull($hover);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-link\)/', $hover[2]);

		$focus = $this->findBlock($css, '/#theme-toggle:focus-visible\s*\{/');
		$this->assertNotNull($focus);
		$this->assertMatchesRegularExpression('/outline\s*:[^;]*var\(--color-[\w-]+\)/', $focus[2]);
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
		[, , $rootBody] = $this->rootBlock($this->readStylesheet());
		$pairs = $this->lightDarkPairs($rootBody);

		foreach (['light' => 0, 'dark' => 1] as $scheme => $index) {
			foreach (['--color-text', '--color-link'] as $name) {
				$this->assertGreaterThanOrEqual(
					4.5,
					$this->contrast($pairs[$name][$index], $pairs['--color-bg'][$index]),
					$scheme . ' ' . $name . ' on --color-bg'
				);
			}
		}
	}

	public function testThemeUsesNoNonceAndNoInlineCode(): void
	{
		foreach (self::TEMPLATES as $name) {
			$source = (string) file_get_contents(self::THEME_DIR . $name . '.twig');
			$this->assertStringNotContainsString('csp_nonce', $source, $name);
			$this->assertStringNotContainsString('nonce', $source, $name);
			$this->assertStringNotContainsString('<style', $source, $name);
			preg_match_all('#<script\b([^>]*)>#', $source, $scripts);
			foreach ($scripts[1] as $attributes) {
				if (trim($attributes) === 'type="application/ld+json"') {
					continue;
				}
				$this->assertMatchesRegularExpression('#\ssrc="[^"]+"#', $attributes, $name . ': inline script');
			}
		}

		$config = ['csp_nonce' => 'n0nce', 'comments_url' => 'https://c.example', 'nextcloud_site' => 'web'];
		$pages = [
			['index', ['meta' => ['title' => 'Post', 'date' => '2026-01-01'], 'content' => '<pre><code class="language-php">echo 1;</code></pre>']],
			['blog-index', ['meta' => ['title' => 'Blog']]],
			['blog-tag', ['meta' => ['title' => 'a', 'tag' => 'a']]],
			['blog-tags', ['meta' => ['title' => 'Tags']]],
			['search', ['meta' => ['title' => 'Search']]],
		];
		foreach ($pages as [$template, $variables]) {
			$html = $this->render($template, $variables + ['config' => $config, 'theme_url' => '/t'], self::listedPosts());
			$this->assertStringNotContainsString('n0nce', $html, $template);
			$this->assertStringNotContainsString('nonce=', $html, $template);
			$this->assertStringNotContainsString('<style', $html, $template);
			$this->assertSame(0, preg_match('#<script(?![^>]*\ssrc=")(?! type="application/ld\+json")[^>]*>#', $html), $template . ': inline script');
		}
	}

	public function testRemarkThemeFollowsShownColourScheme(): void
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'index.twig');
		$script = $this->themeScript('comments.js');
		$this->assertSame(1, preg_match('#window\.remark_config = \{.*?\};#s', $script, $match), 'remark_config not found in comments.js');
		$config = $match[0];

		$this->assertDoesNotMatchRegularExpression('/theme\s*:\s*[\'"]light[\'"]\s*,/', $config);
		$this->assertMatchesRegularExpression(
			"/theme\\s*:\\s*document\\.documentElement\\.getAttribute\\('data-theme'\\)\\s*\\|\\|\\s*\\(window\\.matchMedia && "
				. "window\\.matchMedia\\('\\(prefers-color-scheme: dark\\)'\\)\\.matches \\? 'dark' : 'light'\\),/",
			$config
		);
		$this->assertStringNotContainsString('localStorage', $source);
		$this->assertStringNotContainsString('localStorage', $script);
		$this->assertStringNotContainsString('sessionStorage', $source);
		$this->assertStringNotContainsString('document.cookie', $source);
	}

	public function testRemarkGetsItsConfigFromAFileBeforeEmbedJs(): void
	{
		$config = ['comments_url' => 'https://c.example', 'nextcloud_site' => 'web'];
		$html = $this->render('index', ['theme_url' => '/t', 'meta' => ['title' => 'Post', 'date' => '2026-01-01'], 'config' => $config]);

		$this->assertStringContainsString(
			'<div id="remark42" data-host="https&#x3A;&#x2F;&#x2F;c.example" data-site-id="web"></div>' . "\n"
				. '        <script defer src="/t/comments.js"></script>' . "\n"
				. '        <script defer src="https://c.example/web/embed.js"></script>',
			$html
		);

		$script = $this->themeScript('comments.js');
		$this->assertStringContainsString("document.getElementById('remark42')", $script);
		$this->assertStringContainsString("host: element.getAttribute('data-host')", $script);
		$this->assertStringContainsString("site_id: element.getAttribute('data-site-id')", $script);
		$this->assertStringContainsString('url: window.location.origin + window.location.pathname,', $script);
		$this->assertStringContainsString("locale: 'sv-SE'", $script);
	}

	public function testRemarkAttributesAreEscaped(): void
	{
		$config = ['comments_url' => 'https://c.example/"><script>', 'nextcloud_site' => 'w"b'];
		$html = $this->render('index', ['meta' => ['title' => 'Post'], 'config' => $config]);

		$this->assertStringContainsString('data-host="https&#x3A;&#x2F;&#x2F;c.example&#x2F;&quot;&gt;&lt;script&gt;"', $html);
		$this->assertStringContainsString('data-site-id="w&quot;b"', $html);
		$this->assertStringNotContainsString('"><script>', $html);
	}

	/** @return string a script file of the theme */
	private function themeScript(string $name): string
	{
		$this->assertFileExists(self::THEME_DIR . $name);
		return (string) file_get_contents(self::THEME_DIR . $name);
	}

	public function testHeaderHasOneHiddenColourSchemeButtonAfterNav(): void
	{
		$html = $this->renderBase(['config' => ['csp_nonce' => 'n0nce']]);
		$header = substr($html, (int) strpos($html, '<header>'), (int) strpos($html, '</header>') - (int) strpos($html, '<header>'));

		$this->assertSame(1, substr_count($html, '<button'));
		$this->assertSame(1, preg_match('#<button ([^>]*)>(.*?)</button>#s', $header, $match));
		$this->assertStringContainsString('type="button"', $match[1]);
		$this->assertStringContainsString('aria-label="Switch&#x20;colour&#x20;scheme"', $match[1]);
		$this->assertMatchesRegularExpression('/(?<![\w-])hidden(?![\w-])/', $match[1]);
		// One drawn icon in the text colour, the same in both schemes; no text, no image file.
		$this->assertSame(1, preg_match('#^<svg [^>]*aria-hidden="true"[^>]*>.*</svg>$#s', $match[2]));
		$this->assertStringContainsString('currentColor', $match[2]);
		$this->assertSame('', trim(strip_tags($match[2])));

		$source = (string) file_get_contents(self::THEME_DIR . 'base.twig');
		$this->assertGreaterThan(strpos($source, '{% include "partials/nav.twig" %}'), strpos($source, '<button'));
		$this->assertLessThan(strpos($source, '</header>'), strpos($source, '<button'));
	}

	public function testHeadScriptAppliesStoredChoiceBeforeStylesheet(): void
	{
		$head = $this->renderHead(['theme_url' => '/t']);

		$tag = '<script src="/t/theme-init.js"></script>';
		$this->assertSame(1, substr_count($head, $tag), 'loaded without defer or async, so it runs before the page is drawn');
		$this->assertLessThan(strpos($head, '<link rel="stylesheet" href="/t/style.css">'), strpos($head, $tag));
		$script = $this->themeScript('theme-init.js');
		$this->assertMatchesRegularExpression("/try\\s*\\{.*localStorage\\.getItem\\('theme'\\).*\\}\\s*catch/s", $script);
		$this->assertStringContainsString("=== 'light'", $script);
		$this->assertStringContainsString("=== 'dark'", $script);
		$this->assertStringContainsString("document.documentElement.setAttribute('data-theme'", $script);
		$this->assertStringNotContainsString('Content-Security-Policy', $head);
	}

	public function testToggleScriptSwitchesAndStoresScheme(): void
	{
		$html = $this->renderBase(['theme_url' => '/t']);
		$body = substr($html, (int) strpos($html, '<body>'));

		$this->assertSame(1, preg_match('#</footer>\s*<script defer src="/t/theme-toggle.js"></script>\s*</body>#s', $body));
		$script = $this->themeScript('theme-toggle.js');
		$this->assertStringContainsString("getElementById('theme-toggle')", $script);
		$this->assertStringContainsString("addEventListener('click'", $script);
		$this->assertStringContainsString("root.getAttribute('data-theme')", $script);
		$this->assertStringContainsString("matchMedia('(prefers-color-scheme: dark)')", $script);
		$this->assertStringContainsString("root.setAttribute('data-theme', scheme)", $script);
		$this->assertMatchesRegularExpression("/try\\s*\\{\\s*localStorage\\.setItem\\('theme', scheme\\);\\s*\\}\\s*catch/", $script);
		$this->assertStringContainsString('button.hidden = false', $script);
		$this->assertMatchesRegularExpression('/if \(window\.REMARK42\) \{\s*window\.REMARK42\.changeTheme\(scheme\);/', $script);
		$this->assertSame(0, preg_match('/<[^>]+\son[a-z]+=/i', $html), 'inline event handler attribute found');
	}

	public function testSearchStylesAreInTheStylesheetAndUseThemeProperties(): void
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'search.twig');
		$this->assertStringNotContainsString('<style', $source);

		$css = $this->readStylesheet();
		$mark = $this->findBlock($css, '/#search-results mark\s*\{/');
		$input = $this->findBlock($css, '/#search-input\s*\{/');
		$this->assertNotNull($mark);
		$this->assertNotNull($input);
		$this->assertSame([], $this->literalColours($mark[2] . $input[2]));
		$this->assertMatchesRegularExpression('/background\s*:\s*var\(--color-mark-bg\)/', $mark[2]);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-mark-text\)/', $mark[2]);
		$this->assertMatchesRegularExpression('/background\s*:\s*var\(--color-input-bg\)/', $input[2]);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-input-text\)/', $input[2]);
		// marks elsewhere (e.g. in a post) look as before: only the search results' marks are styled
		$this->assertDoesNotMatchRegularExpression('/(^|[},]\s*)mark\s*\{/', $css);
	}

	private const TRANSLATED_PAGES = [
		'index' => ['url' => '/'],
		'fr/index' => ['url' => '/fr'],
		'about' => ['url' => '/about'],
		'fr/about' => ['url' => '/fr/about'],
		'es/about' => ['url' => '/es/about'],
		'contact' => ['url' => '/contact'],
		'es/contact' => ['url' => '/es/contact'],
		'blog/post' => ['url' => '/blog/post'],
	];

	private function renderPage(?string $id, array $variables = [], string $template = 'base'): string
	{
		$variables += ['pages' => self::TRANSLATED_PAGES];
		if ($id !== null) {
			$variables += ['current_page' => ['id' => $id]];
		}
		return $this->render($template, $variables);
	}

	private function header(string $html): string
	{
		$start = (int) strpos($html, '<header>');
		return substr($html, $start, (int) strpos($html, '</header>') - $start);
	}

	/** @return array<string, string> hreflang => href, as printed */
	private function alternates(string $html): array
	{
		preg_match_all('#<link rel="alternate" hreflang="([^"]*)" href="([^"]*)">#', $html, $matches, PREG_SET_ORDER);
		$links = [];
		foreach ($matches as $match) {
			$this->assertArrayNotHasKey($match[1], $links, 'hreflang printed twice: ' . $match[1]);
			$links[$match[1]] = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
		}
		return $links;
	}

	public function testEnglishTextsAreTodaysStrings(): void
	{
		$html = $this->renderPage('about', ['config' => ['comments_url' => 'https://c.example']], 'index');
		$this->assertStringContainsString('<li><a href="/">Home</a></li>', $html);
		$this->assertStringContainsString('<li><a href="/blog">Blog</a></li>', $html);
		$this->assertStringContainsString('<li><a href="/blog/tags">Tags</a></li>', $html);
		$this->assertStringContainsString('<li><a href="/blog/search">Search</a></li>', $html);
		$this->assertStringContainsString('aria-label="Switch&#x20;colour&#x20;scheme"', $html);
		$this->assertStringContainsString('<h2>Comments</h2>', $html);
		$this->assertStringContainsString('<h1>Search</h1>', $this->renderPage('blog/search', [], 'search'));
		$this->assertStringContainsString('>All tags</a>', $this->renderPage('blog/tags/x', [], 'blog-tag'));
	}

	public static function translatedTextsProvider(): array
	{
		return [
			'fr' => ['fr/about', 'Accueil', 'Étiquettes', 'Recherche', 'Toutes les étiquettes', 'Commentaires', 'Changer de jeu de couleurs'],
			'es' => ['es/about', 'Inicio', 'Etiquetas', 'Buscar', 'Todas las etiquetas', 'Comentarios', 'Cambiar el esquema de colores'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('translatedTextsProvider')]
	public function testFixedTextsFollowThePageLanguage(
		string $id,
		string $home,
		string $tags,
		string $search,
		string $allTags,
		string $comments,
		string $toggle
	): void {
		$html = $this->renderPage($id, ['config' => ['comments_url' => 'https://c.example']], 'index');
		$nav = substr($html, (int) strpos($html, '<nav>'), (int) strpos($html, '</nav>') - (int) strpos($html, '<nav>'));
		$this->assertStringContainsString('>' . $home . '</a>', $nav);
		$this->assertStringContainsString('<a href="/blog">Blog</a>', $nav);
		$this->assertStringContainsString('<a href="/blog/tags">' . $tags . '</a>', $nav);
		$this->assertStringContainsString('<a href="/blog/search">' . $search . '</a>', $nav);
		$this->assertStringNotContainsString('Home', $nav);
		$this->assertStringContainsString('<h2>' . $comments . '</h2>', $html);
		$this->assertSame(1, preg_match('#<button [^>]*aria-label="([^"]*)"#', $html, $label));
		$this->assertSame($toggle, html_entity_decode($label[1], ENT_QUOTES | ENT_HTML5));

		$this->assertStringContainsString('<h1>' . $search . '</h1>', $this->renderPage($id, [], 'search'));
		$this->assertStringContainsString('>' . $allTags . '</a>', $this->renderPage($id, [], 'blog-tag'));
	}

	public static function pageLanguageProvider(): array
	{
		return [
			'fr home file' => ['fr/index', 'fr'],
			'fr folder id' => ['fr', 'fr'],
			'fr page' => ['fr/about', 'fr'],
			'fr deep page' => ['fr/a/b', 'fr'],
			'es home file' => ['es/index', 'es'],
			'es folder id' => ['es', 'es'],
			'es page' => ['es/about', 'es'],
			'english page' => ['about', 'en'],
			'english index' => ['index', 'en'],
			'blog post' => ['blog/post', 'en'],
			'fr prefix without slash' => ['french/page', 'en'],
			'fr inside path' => ['blog/fr/page', 'en'],
			'es prefix without slash' => ['esx', 'en'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('pageLanguageProvider')]
	public function testHtmlLangFollowsThePage(string $id, string $lang): void
	{
		$this->assertStringStartsWith("<!DOCTYPE html>\n<html lang=\"" . $lang . "\">\n", $this->renderPage($id));
	}

	public function testPageWithoutCurrentPageIsEnglishWithoutTranslations(): void
	{
		$html = $this->renderPage(null, ['canonical_url' => 'https://example.com/missing']);
		$this->assertStringStartsWith("<!DOCTYPE html>\n<html lang=\"en\">\n", $html);
		$this->assertStringContainsString('<meta property="og:locale" content="en_US">', $html);
		$this->assertStringContainsString('<li><a href="/">Home</a></li>', $html);
		$this->assertStringNotContainsString('hreflang', $html);
		$this->assertStringNotContainsString('lang-switch', $html);
	}

	public function testHomeLinkGoesToTheLanguageHome(): void
	{
		foreach (['fr/about' => '/fr', 'es/contact' => '/es', 'about' => '/', 'fr' => '/fr'] as $id => $home) {
			$html = $this->renderPage($id);
			$this->assertSame(1, preg_match('#<nav>\s*<ul>\s*<li><a href="([^"]*)">#', $html, $match), $id);
			$this->assertSame($home, $match[1], $id);
			$this->assertStringContainsString('<a href="/blog">', $html, $id);
			$this->assertStringContainsString('<a href="/blog/tags">', $html, $id);
			$this->assertStringContainsString('<a href="/blog/search">', $html, $id);
		}
		$source = (string) file_get_contents(self::THEME_DIR . 'partials/nav.twig');
		$this->assertStringContainsString("{{ (lang == 'en' ? '' : lang)|link }}", $source);
	}

	public static function translationProvider(): array
	{
		return [
			'english with fr and es' => ['about', ['en', 'fr', 'es']],
			'french with en and es' => ['fr/about', ['en', 'fr', 'es']],
			'spanish without fr' => ['es/contact', ['en', 'es']],
			'english without fr' => ['contact', ['en', 'es']],
			'index and fr/index' => ['index', ['en', 'fr']],
			'fr/index and index' => ['fr/index', ['en', 'fr']],
			'fr folder id and index' => ['fr', ['en', 'fr']],
			'blog post' => ['blog/post', []],
			'unknown page' => ['nowhere', []],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('translationProvider')]
	public function testTranslationsCountOnlyWhenThePageExists(string $id, array $languages): void
	{
		$html = $this->renderPage($id, ['canonical_url' => 'https://example.com/']);
		preg_match_all('#<(?:a|span) [^>]*lang="(\w+)"#', $this->header($html), $matches);
		$this->assertSame($languages, $matches[1]);
	}

	public function testHreflangLinksForEachLanguageAndXDefault(): void
	{
		$html = $this->renderPage('fr/about', ['canonical_url' => 'https://example.com/fr/about']);
		$head = substr($html, 0, (int) strpos($html, '</head>'));

		$this->assertSame([
			'en' => 'https://example.com/about',
			'fr' => 'https://example.com/fr/about',
			'es' => 'https://example.com/es/about',
			'x-default' => 'https://example.com/about',
		], $this->alternates($head));
		$this->assertSame(4, substr_count($html, 'rel="alternate"'));
		$this->assertGreaterThan(strpos($head, 'rel="canonical"'), strpos($head, 'rel="alternate"'));
	}

	public function testNoXDefaultWithoutEnglishPage(): void
	{
		$pages = ['fr/x' => ['url' => '/fr/x'], 'es/x' => ['url' => '/es/x']];
		$html = $this->renderPage('es/x', ['pages' => $pages, 'canonical_url' => 'https://example.com/es/x']);
		$this->assertSame([
			'fr' => 'https://example.com/fr/x',
			'es' => 'https://example.com/es/x',
		], $this->alternates($html));
	}

	public function testHreflangHrefsUseTheCanonicalHostAndPathStyle(): void
	{
		$base = 'https://cloud.example/index.php/apps/cms_pico/pico/web/';
		$html = $this->renderPage('index', ['canonical_url' => $base]);
		$this->assertSame(['en' => $base, 'fr' => $base . 'fr', 'x-default' => $base], $this->alternates($html));

		$html = $this->renderPage('fr/index', ['canonical_url' => $base . 'fr']);
		$this->assertSame(['en' => $base, 'fr' => $base . 'fr', 'x-default' => $base], $this->alternates($html));

		$html = $this->renderPage('fr', ['canonical_url' => 'https://example.com/fr']);
		$this->assertSame([
			'en' => 'https://example.com/',
			'fr' => 'https://example.com/fr',
			'x-default' => 'https://example.com/',
		], $this->alternates($html));

		$html = $this->renderPage('es/contact', ['canonical_url' => 'https://example.com/es/contact']);
		$this->assertSame([
			'en' => 'https://example.com/contact',
			'es' => 'https://example.com/es/contact',
			'x-default' => 'https://example.com/contact',
		], $this->alternates($html));
	}

	public function testHreflangPathsAreEncodedLikeTheCanonicalUrl(): void
	{
		$pages = [
			'a b/café/index' => ['url' => '/x'],
			'fr/a b/café/index' => ['url' => '/fr/x'],
		];
		$html = $this->renderPage('fr/a b/café/index', [
			'pages' => $pages,
			'canonical_url' => 'https://example.com/fr/' . rawurlencode('a b') . '/' . rawurlencode('café'),
		]);
		$this->assertSame([
			'en' => 'https://example.com/a%20b/caf%C3%A9',
			'fr' => 'https://example.com/fr/a%20b/caf%C3%A9',
			'x-default' => 'https://example.com/a%20b/caf%C3%A9',
		], $this->alternates($html));
	}

	public function testNoHreflangWithoutCanonicalUrl(): void
	{
		foreach ([[], ['canonical_url' => '']] as $variables) {
			$html = $this->renderPage('fr/about', $variables);
			$this->assertStringNotContainsString('hreflang="x-default"', $html);
			$this->assertStringNotContainsString('rel="alternate"', $html);
			$this->assertStringContainsString('class="lang-switch"', $html);
		}
	}

	public function testSwitcherBetweenNavAndToggle(): void
	{
		$html = $this->renderPage('fr/about', ['canonical_url' => 'https://example.com/fr/about']);
		$header = $this->header($html);

		$this->assertSame(1, substr_count($html, 'class="lang-switch"'));
		$this->assertSame(1, preg_match('#</nav>\s*<p class="lang-switch">(.*?)</p>\s*<button #s', $header, $match));
		preg_match_all('#<(a|span) ([^>]*)>([^<]*)</\1>#', $match[1], $items, PREG_SET_ORDER);
		$this->assertCount(3, $items);
		$this->assertSame(['EN', 'FR', 'ES'], array_column($items, 3));

		$this->assertSame('a', $items[0][1]);
		$this->assertSame('href="&#x2F;about" lang="en" hreflang="en"', $items[0][2]);
		$this->assertSame('span', $items[1][1]);
		$this->assertSame('lang="fr" aria-current="true"', $items[1][2]);
		$this->assertSame('a', $items[2][1]);
		$this->assertSame('href="&#x2F;es&#x2F;about" lang="es" hreflang="es"', $items[2][2]);
		$this->assertSame(1, substr_count($html, 'aria-current'));
		$this->assertSame('', trim((string) preg_replace('#<(a|span) [^>]*>[^<]*</\1>#', '', $match[1])));
	}

	public function testSwitcherStyle(): void
	{
		$css = $this->readStylesheet();
		[, , $rootBody] = $this->rootBlock($css);
		$defined = array_keys($this->customProperties($rootBody));

		$switch = $this->findBlock($css, '/\.lang-switch\s*\{/');
		$this->assertNotNull($switch);
		$this->assertMatchesRegularExpression('/display\s*:\s*inline-flex/', $switch[2]);
		$this->assertMatchesRegularExpression('/margin-left\s*:\s*auto/', $switch[2]);

		$link = $this->findBlock($css, '/\.lang-switch a\s*\{/');
		$this->assertNotNull($link);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-muted\)/', $link[2]);
		$this->assertMatchesRegularExpression('/text-decoration\s*:\s*none/', $link[2]);
		$hover = $this->findBlock($css, '/\.lang-switch a:hover\s*\{/');
		$this->assertNotNull($hover);
		$this->assertMatchesRegularExpression('/color\s*:\s*var\(--color-link\)/', $hover[2]);

		// The toggle stays the last item, at the far right, next to the switcher.
		$next = $this->findBlock($css, '/\.lang-switch \+ #theme-toggle\s*\{/');
		$this->assertNotNull($next);
		$this->assertDoesNotMatchRegularExpression('/margin-left\s*:\s*auto/', $next[2]);
		$this->assertGreaterThan($this->findBlock($css, '/#theme-toggle\s*\{/')[0], $next[0]);

		preg_match_all('/\.lang-switch[^{]*\{([^}]*)\}/', $css, $blocks);
		$this->assertNotEmpty($blocks[1]);
		foreach ($blocks[1] as $body) {
			$this->assertSame([], $this->literalColours($body));
			$this->assertStringNotContainsString('--color-', (string) preg_replace('/var\(--color-[\w-]+\)/', '', $body));
			preg_match_all('/var\((--[\w-]+)\)/', $body, $used);
			foreach ($used[1] as $name) {
				$this->assertContains($name, $defined);
			}
		}
	}

	public static function untranslatedPageProvider(): array
	{
		$post = [
			'current_page' => ['id' => 'blog/post'],
			'pages' => self::TRANSLATED_PAGES,
			'canonical_url' => 'https://example.com/blog/post',
			'site_title' => 'Site',
			'theme_url' => '/theme',
			'meta' => ['title' => 'Post', 'description' => 'About it', 'date' => '2026-01-01', 'tags' => ['a']],
			'config' => ['csp_nonce' => 'n0nce', 'comments_url' => 'https://c.example', 'nextcloud_site' => 'web'],
			'content' => '<p>Body</p>',
		];
		return [
			'blog post' => ['index', $post, 'article'],
			'search page' => ['search', ['current_page' => ['id' => 'blog/search']] + $post, 'article'],
			'tag page' => ['blog-tag', ['current_page' => ['id' => 'blog/tags/a'], 'meta' => ['title' => 'a', 'tag' => 'a']] + $post, 'website'],
			'english page without translation' => ['index', ['current_page' => ['id' => 'nowhere'], 'meta' => []] + $post, 'website'],
			'missing page' => ['index', ['current_page' => null, 'canonical_url' => '', 'meta' => []] + $post, 'website'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('untranslatedPageProvider')]
	public function testPageWithoutTranslationHasNoLanguageLinks(string $template, array $variables, string $type): void
	{
		$html = $this->render($template, $variables);

		$this->assertStringContainsString('<html lang="en">', $html);
		$this->assertStringContainsString('<meta property="og:type" content="' . $type . '">', $html);
		$this->assertStringNotContainsString('hreflang', $html);
		$this->assertStringNotContainsString('lang-switch', $html);
	}

	public static function ogLocaleProvider(): array
	{
		return [
			'en' => ['about', 'en_US'],
			'fr' => ['fr/about', 'fr_FR'],
			'es' => ['es/about', 'es_ES'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('ogLocaleProvider')]
	public function testOgLocaleFollowsThePageLanguage(string $id, string $locale): void
	{
		$html = $this->renderPage($id);
		$head = substr($html, 0, (int) strpos($html, '</head>'));

		$this->assertSame(1, substr_count($html, 'og:locale'));
		$this->assertStringContainsString(
			'<meta property="og:type" content="website">' . "\n" . '    <meta property="og:locale" content="' . $locale . '">',
			$head
		);
		$this->assertLessThan(strpos($head, 'twitter:card'), strpos($head, 'og:locale'));
	}

	public function testLanguageAttributesAreEscaped(): void
	{
		$pages = self::TRANSLATED_PAGES;
		$pages['es/about'] = ['url' => '/es/"><script>'];
		$html = $this->renderPage('fr/about', ['pages' => $pages, 'canonical_url' => 'https://example.com/fr/about']);

		$this->assertStringNotContainsString('<script>', $html);
		$this->assertStringContainsString('href="&#x2F;es&#x2F;&quot;&gt;&lt;script&gt;" lang="es" hreflang="es"', $html);
		$this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="https&#x3A;&#x2F;&#x2F;example.com&#x2F;about">', $html);

		$source = (string) file_get_contents(self::THEME_DIR . 'base.twig');
		preg_match_all('/(?:lang|hreflang|href|aria-label|content)="(\{\{[^"]*\}\})"/', $source, $printed);
		foreach ($printed[1] as $value) {
			if (preg_match('/lang|code|path|pages\[/', $value)) {
				$this->assertStringEndsWith("|e('html_attr') }}", $value);
			}
		}
		$this->assertGreaterThanOrEqual(8, count(array_filter($printed[1], fn ($v) => (bool) preg_match('/lang|code|path|pages\[/', $v))));
		$this->assertStringContainsString('<html lang="{{ lang|e(\'html_attr\') }}">', $source);
		$this->assertStringContainsString('aria-label="{{ lang_texts.toggle|e(\'html_attr\') }}"', $source);
	}

	private const POST = [
		'current_page' => ['id' => 'blog/post'],
		'canonical_url' => 'https://example.com/blog/post',
		'site_title' => 'Site',
		'meta' => [
			'title' => 'A post',
			'description' => 'About <b>it</b>',
			'author' => 'Ann Author',
			'date' => '2026-01-02',
			'time' => 1767312000,
			'date_formatted' => '02/01/2026',
		],
		'config' => ['csp_nonce' => 'n0nce', 'author' => 'Site Author'],
	];

	/** @return array[] the decoded JSON-LD blocks of the head */
	private function jsonLd(string $html): array
	{
		$head = substr($html, 0, (int) strpos($html, '</head>'));
		$this->assertSame(
			substr_count($html, 'application/ld+json'),
			substr_count($head, 'application/ld+json'),
			'JSON-LD outside <head>'
		);
		preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $head, $matches);
		$blocks = [];
		foreach ($matches[1] as $json) {
			$blocks[] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		}
		return $blocks;
	}

	public function testPostHasOneBlogPostingWithThePageValues(): void
	{
		$blocks = $this->jsonLd($this->render('index', self::POST));

		$this->assertCount(1, $blocks);
		$this->assertSame([
			'@context' => 'https://schema.org',
			'@type' => 'BlogPosting',
			'headline' => 'A post',
			'description' => 'About it',
			'datePublished' => '2026-01-02',
			'author' => ['@type' => 'Person', 'name' => 'Ann Author'],
			'url' => 'https://example.com/blog/post',
			'mainEntityOfPage' => 'https://example.com/blog/post',
			'inLanguage' => 'en',
		], $blocks[0]);
	}

	public function testBlogPostingFollowsThePageLanguageAndSiteAuthor(): void
	{
		$variables = self::POST;
		$variables['current_page'] = ['id' => 'fr/blog/post'];
		unset($variables['meta']['author']);
		$blocks = $this->jsonLd($this->render('index', $variables));

		$this->assertSame('fr', $blocks[0]['inLanguage']);
		$this->assertSame(['@type' => 'Person', 'name' => 'Site Author'], $blocks[0]['author']);

		$variables['current_page'] = ['id' => 'es/post'];
		$this->assertSame('es', $this->jsonLd($this->render('index', $variables))[0]['inLanguage']);
	}

	public function testBlogPostingLeavesOutWhatThePageLacks(): void
	{
		foreach ([null, ''] as $missing) {
			$variables = self::POST;
			$variables['canonical_url'] = $missing;
			$variables['config'] = ['csp_nonce' => 'n0nce', 'author' => $missing];
			$variables['meta']['title'] = $missing;
			$variables['meta']['description'] = $missing;
			$variables['meta']['author'] = $missing;
			$blocks = $this->jsonLd($this->render('index', $variables));

			$this->assertCount(1, $blocks);
			$this->assertSame([
				'@context' => 'https://schema.org',
				'@type' => 'BlogPosting',
				'datePublished' => '2026-01-02',
				'inLanguage' => 'en',
			], $blocks[0]);
		}

		$variables = self::POST;
		unset($variables['canonical_url'], $variables['config'], $variables['meta']['title'],
			$variables['meta']['description'], $variables['meta']['author']);
		$this->assertSame(
			['@context', '@type', 'datePublished', 'inLanguage'],
			array_keys($this->jsonLd($this->render('index', $variables))[0])
		);

		$variables = self::POST;
		$variables['meta']['description'] = '<br>';
		$this->assertArrayNotHasKey('description', $this->jsonLd($this->render('index', $variables))[0]);
	}

	public function testDateWithTimeOfDayIsFullIso8601(): void
	{
		$variables = self::POST;
		$variables['meta']['date'] = '2026-01-02 10:30:00';
		$variables['meta']['time'] = (new \DateTimeImmutable('2026-01-02 10:30:00'))->getTimestamp();
		$html = $this->render('index', $variables);
		$expected = (new \DateTimeImmutable('2026-01-02 10:30:00'))->format('c');

		$this->assertMatchesRegularExpression('/^2026-01-02T10:30:00[+-]\d\d:\d\d$/', $expected);
		$this->assertSame($expected, $this->jsonLd($html)[0]['datePublished']);
		$this->assertSame(1, preg_match('#<time datetime="([^"]*)">02/01/2026</time>#', $html, $match));
		$this->assertSame($expected, html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5));
	}

	public function testDateWithoutPicoTimeUsesTheRawDate(): void
	{
		$variables = self::POST;
		unset($variables['meta']['time']);
		$html = $this->render('index', $variables);

		$this->assertSame('2026-01-02', $this->jsonLd($html)[0]['datePublished']);
		$this->assertStringContainsString('<time datetime="2026-01-02">02/01/2026</time>', $html);
	}

	public function testPostShowsTheDateAsTimeElementUnderTheTitle(): void
	{
		$html = $this->render('index', self::POST);

		$this->assertSame(1, substr_count($html, '<time'));
		$this->assertMatchesRegularExpression(
			'#<h1>A post</h1>\s*<p class="date"><time datetime="2026-01-02">02/01/2026</time></p>#',
			$html
		);
	}

	public function testPageWithoutDateHasNoBlogPostingAndNoTime(): void
	{
		foreach ([null, ''] as $date) {
			$variables = self::POST;
			$variables['meta']['date'] = $date;
			$variables['meta']['time'] = '';
			$variables['meta']['date_formatted'] = '';
			$html = $this->render('index', $variables);

			$this->assertStringNotContainsString('ld+json', $html);
			$this->assertStringNotContainsString('BlogPosting', $html);
			$this->assertStringNotContainsString('<time', $html);
		}
		$this->assertStringNotContainsString('ld+json', $this->render('base', self::POST));
	}

	public function testNonPostTemplatesHaveNoBlogPosting(): void
	{
		foreach (['blog-index', 'blog-tags', 'blog-tag', 'search'] as $template) {
			$html = $this->render($template, self::POST);
			$this->assertStringNotContainsString('ld+json', $html, $template);
			$this->assertStringNotContainsString('BlogPosting', $html, $template);
		}
	}

	public function testHostileTitleCannotBreakOut(): void
	{
		$hostile = '"</script><script>alert(1)</script>&';
		$variables = self::POST;
		$variables['meta']['title'] = $hostile;
		$variables['meta']['description'] = $hostile . "'";
		$variables['meta']['author'] = $hostile;
		$variables['canonical_url'] = 'https://example.com/"</script>&';
		$html = $this->render('index', $variables);
		$clean = $this->render('index', self::POST);

		$this->assertSame(substr_count($clean, '<script'), substr_count($html, '<script'));
		$this->assertSame(substr_count($clean, '</script>'), substr_count($html, '</script>'));
		$this->assertStringNotContainsString('alert(1)</script>', $html);

		$block = $this->jsonLd($html)[0];
		$this->assertSame($hostile, $block['headline']);
		$this->assertSame('"alert(1)&\'', $block['description']);
		$this->assertSame($hostile, $block['author']['name']);
		$this->assertSame('https://example.com/"</script>&', $block['url']);

		preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $match);
		$this->assertStringContainsString('\\u0022\\u003C/script\\u003E', $match[1]);
		foreach (['<', '>', '&', "'"] as $char) {
			$this->assertStringNotContainsString($char, $match[1]);
		}
	}

	public function testJsonLdIsADataBlockWithoutNewInlineCode(): void
	{
		$html = $this->render('index', self::POST);
		$before = $this->render('index', ['meta' => ['date' => ''] + self::POST['meta']] + self::POST);

		$this->assertSame(1, substr_count($html, '<script type="application/ld+json">'));
		preg_match_all('#<script(?! type="application/ld\+json")[^>]*>#', $html, $executable);
		preg_match_all('#<script[^>]*>#', $before, $executableBefore);
		$this->assertSame($executableBefore[0], $executable[0]);
		$this->assertSame(0, preg_match('/<[^>]+\son[a-z]+=/i', $html), 'inline event handler attribute found');
	}

	public function testPostItemShowsTheDateAsTimeElement(): void
	{
		$pages = [
			['url' => '/blog/a', 'title' => 'A', 'date' => '2026-01-02', 'time' => 1767312000, 'date_formatted' => 'Jan 2', 'meta' => ['date' => '2026-01-02']],
			['url' => '/blog/b', 'title' => 'B', 'date' => '2026-01-03 10:30:00',
				'time' => (new \DateTimeImmutable('2026-01-03 10:30:00'))->getTimestamp(), 'date_formatted' => 'Jan 3',
				'meta' => ['date' => '2026-01-03 10:30:00']],
		];
		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog']], $pages);

		$this->assertStringContainsString('<p class="date"><time datetime="2026-01-02">Jan 2</time></p>', $html);
		$iso = (new \DateTimeImmutable('2026-01-03 10:30:00'))->format('c');
		$this->assertSame(1, preg_match('#<time datetime="([^"]*)">Jan 3</time>#', $html, $match));
		$this->assertSame($iso, html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5));
		$this->assertStringNotContainsString('ld+json', $html);
	}

	/** @return array[] $count dated posts, oldest first (the template reverses them; sort_by is a no-op here) */
	private static function blogPosts(int $count): array
	{
		$pages = [];
		for ($i = 1; $i <= $count; $i++) {
			$pages['blog/post-' . $i] = self::postPage('blog/post-' . $i, 'Post ' . $i, $i);
		}
		return $pages;
	}

	public function testBlogIndexPaginationMarkup(): void
	{
		$pages = self::blogPosts(45);

		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'blog_page' => 2, 'blog_posts_per_page' => 20], $pages);
		$this->assertSame(20, substr_count($html, '<article class="post">'));
		$this->assertStringContainsString('<a href="/blog/post-25">Post 25</a>', $html);
		$this->assertStringContainsString('<a href="/blog/post-6">Post 6</a>', $html);
		$this->assertStringNotContainsString('<a href="/blog/post-26">', $html);
		$this->assertStringNotContainsString('<a href="/blog/post-5">', $html);
		$this->assertStringContainsString(
			"<nav class=\"pagination\" aria-label=\"Blog&#x20;pages\">\n"
			. "        <a class=\"pagination-newer\" href=\"/blog\" rel=\"prev\">Newer posts</a>\n"
			. "        <span class=\"pagination-position\">Page 2 of 3</span>\n"
			. "        <a class=\"pagination-older\" href=\"/blog/page/3\" rel=\"next\">Older posts</a>\n"
			. "    </nav>",
			$html
		);

		// without the variables (another app version), the first page of 20
		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog']], $pages);
		$this->assertSame(20, substr_count($html, '<article class="post">'));
		$this->assertStringContainsString('<a href="/blog/post-45">Post 45</a>', $html);
		$this->assertStringContainsString('Page 1 of 3', $html);
		$this->assertStringNotContainsString('rel="prev"', $html);

		// undated pages are neither listed nor counted
		$pages = self::blogPosts(20) + ['blog/undated' => self::postPage('blog/undated', 'Undated', null)];
		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'blog_page' => 1, 'blog_posts_per_page' => 20], $pages);
		$this->assertSame(20, substr_count($html, '<article class="post">'));
		$this->assertStringNotContainsString('pagination', $html);
		$this->assertStringNotContainsString('Older posts', $html);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('blogPaginationLanguageProvider')]
	public function testBlogIndexPaginationTextsInTheLanguage(string $id, string $label, string $newer, string $position, string $older): void
	{
		$html = $this->render('blog-index', [
			'meta' => ['title' => 'Blog'],
			'current_page' => ['id' => $id],
			'blog_page' => 2,
			'blog_posts_per_page' => 20,
		], self::blogPosts(45));

		$this->assertStringContainsString('<nav class="pagination" aria-label="' . $label . '">', $html);
		$this->assertStringContainsString('rel="prev">' . $newer . '</a>', $html);
		$this->assertStringContainsString('<span class="pagination-position">' . $position . '</span>', $html);
		$this->assertStringContainsString('rel="next">' . $older . '</a>', $html);
	}

	public static function blogPaginationLanguageProvider(): array
	{
		return [
			'en' => ['blog/index', 'Blog&#x20;pages', 'Newer posts', 'Page 2 of 3', 'Older posts'],
			'fr' => ['fr/blog/index', 'Pages&#x20;du&#x20;blog', 'Articles plus récents', 'Page 2 sur 3', 'Articles plus anciens'],
			'es' => ['es/blog/index', 'P&#x00E1;ginas&#x20;del&#x20;blog', 'Entradas más recientes', 'Página 2 de 3', 'Entradas anteriores'],
		];
	}

	/** A page as Pico hands it to the theme, for the post navigation tests. */
	private static function postPage(string $id, string $title, ?int $day, array $tags = [], array $extra = []): array
	{
		$time = $day === null ? 0 : (new \DateTimeImmutable('2026-01-01'))->modify('+' . $day . ' days')->getTimestamp();
		$meta = ['date' => $day === null ? '' : date('Y-m-d', $time)];
		if ($tags !== []) {
			$meta['tags'] = $tags;
		}
		$page = ['id' => $id, 'url' => '/' . $id, 'title' => $title, 'time' => $time, 'hidden' => false, 'meta' => $meta];
		return array_replace_recursive($page, $extra);
	}

	/** @param array[] $pages keyed by id, the folder of the current page */
	private function renderPost(string $id, array $pages, array $extra = []): string
	{
		$current = $pages[$id];
		$folder = implode('/', array_slice(explode('/', $id), 0, -1));
		$variables = [
			'current_page' => $current,
			'meta' => $current['meta'] + ['title' => $current['title'], 'time' => $current['time'], 'date_formatted' => 'd'],
			'content' => '<p>Body</p>',
			'config' => ['comments_url' => 'https://c.example', 'csp_nonce' => 'n0nce'],
		] + $extra;
		return $this->render('index', $variables, [], [$folder => $pages]);
	}

	/** @return array{label: string, links: array<string, array{string, string}>, related: string[], html: string}|null */
	private function postNav(string $html): ?array
	{
		$this->assertLessThanOrEqual(1, substr_count($html, '<nav class="post-nav"'));
		if (!preg_match('#<nav class="post-nav" aria-label="([^"]*)">(.*?)</nav>#s', $html, $match)) {
			return null;
		}
		$links = [];
		preg_match_all('#<li class="post-nav-(newer|older)"><span class="post-nav-label">([^<]*)</span> <a href="([^"]*)">([^<]*)</a></li>#', $match[2], $items, PREG_SET_ORDER);
		foreach ($items as $item) {
			$links[$item[1]] = [$item[3], $item[4], $item[2]];
		}
		$related = [];
		if (preg_match('#<ul class="post-nav-related">(.*?)</ul>#s', $match[2], $list)) {
			preg_match_all('#<li><a href="([^"]*)">[^<]*</a></li>#', $list[1], $hrefs);
			$related = $hrefs[1];
		}
		return [
			'label' => html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5),
			'links' => $links,
			'related' => $related,
			'html' => $match[2],
		];
	}

	/** @return array[] five posts of blog/, a page without date and the index, keyed by id, not in date order */
	private static function blogFolder(): array
	{
		$pages = [];
		foreach ([
			self::postPage('blog/c', 'Third', 3),
			self::postPage('blog/a', 'First', 1),
			self::postPage('blog/e', 'Fifth', 5),
			self::postPage('blog/about', 'About', null),
			self::postPage('blog/b', 'Second', 2),
			self::postPage('blog/d', 'Fourth', 4),
		] as $page) {
			$pages[$page['id']] = $page;
		}
		return $pages;
	}

	public function testPostNavLinksTheNextNewerAndOlderPostWithTitles(): void
	{
		$nav = $this->postNav($this->renderPost('blog/c', self::blogFolder()));

		$this->assertNotNull($nav);
		$this->assertSame('Post navigation', $nav['label']);
		$this->assertSame([
			'newer' => ['/blog/d', 'Fourth', 'Newer post'],
			'older' => ['/blog/b', 'Second', 'Older post'],
		], $nav['links']);
		$this->assertSame([], $nav['related']);
		$this->assertStringNotContainsString('<h2>', $nav['html']);
		$this->assertStringNotContainsString('/blog/c"', $nav['html']);
	}

	public function testPostNavFollowsTimeNotTheOrderOfPages(): void
	{
		$pages = self::blogFolder();
		$pages['blog/a']['time'] = $pages['blog/e']['time'] + 60;
		$nav = $this->postNav($this->renderPost('blog/e', $pages));

		$this->assertSame(['newer' => ['/blog/a', 'First', 'Newer post'], 'older' => ['/blog/d', 'Fourth', 'Older post']], $nav['links']);
	}

	public function testNewestAndOldestPostHaveOnlyOneLink(): void
	{
		$newest = $this->postNav($this->renderPost('blog/e', self::blogFolder()));
		$this->assertSame(['older' => ['/blog/d', 'Fourth', 'Older post']], $newest['links']);
		$this->assertStringNotContainsString('Newer post', $newest['html']);

		$oldest = $this->postNav($this->renderPost('blog/a', self::blogFolder()));
		$this->assertSame(['newer' => ['/blog/b', 'Second', 'Newer post']], $oldest['links']);
		$this->assertStringNotContainsString('Older post', $oldest['html']);

	}

	public function testNoNavWithoutNewerOlderOrRelatedPost(): void
	{
		$html = $this->renderPost('blog/x', ['blog/x' => self::postPage('blog/x', 'X', 1, ['php'])]);
		$this->assertNull($this->postNav($html));
		$this->assertStringNotContainsString('post-nav', $html);
		$this->assertStringContainsString('<section id="comments">', $html);

		$pages = [
			'blog/x' => self::postPage('blog/x', 'X', 1, ['php']),
			'blog/hidden' => self::postPage('blog/hidden', 'Hidden', 2, ['php'], ['hidden' => true]),
			'blog/about' => self::postPage('blog/about', 'About', null, ['php']),
		];
		$this->assertStringNotContainsString('post-nav', $this->renderPost('blog/x', $pages));
	}

	public function testRelatedPostsByMostSharedTagsThenNewestCappedAtThree(): void
	{
		$pages = [];
		foreach ([
			self::postPage('blog/post', 'Post', 10, ['PHP', 'Twig', 'CSS', 'php']),
			self::postPage('blog/one-new', 'One new', 9, ['php', 'Other']),
			self::postPage('blog/two-old', 'Two old', 2, ['twig', 'CSS']),
			self::postPage('blog/two-new', 'Two new', 8, ['Php', 'css']),
			self::postPage('blog/three', 'Three', 1, ['css', 'twig', 'PHP']),
			self::postPage('blog/one-old', 'One old', 3, ['CSS']),
			self::postPage('blog/dupes', 'Dupes', 7, ['php', 'PHP', 'Php']),
			self::postPage('blog/none', 'None', 11, ['go']),
			self::postPage('blog/untagged', 'Untagged', 12),
		] as $page) {
			$pages[$page['id']] = $page;
		}

		$nav = $this->postNav($this->renderPost('blog/post', $pages));
		$this->assertSame(['/blog/three', '/blog/two-new', '/blog/two-old'], $nav['related']);
		$this->assertStringContainsString('<h2>Related posts</h2>', $nav['html']);
		$this->assertStringContainsString('<li><a href="/blog/three">Three</a></li>', $nav['html']);

		unset($pages['blog/three'], $pages['blog/two-old']);
		$nav = $this->postNav($this->renderPost('blog/post', $pages));
		$this->assertSame(['/blog/two-new', '/blog/one-new', '/blog/dupes'], $nav['related']);

		unset($pages['blog/two-new'], $pages['blog/one-new']);
		$nav = $this->postNav($this->renderPost('blog/post', $pages));
		$this->assertSame(['/blog/dupes', '/blog/one-old'], $nav['related']);
	}

	public function testNoRelatedPartWithoutTagsOrSharedTag(): void
	{
		$pages = self::blogFolder();
		$pages['blog/a']['meta']['tags'] = ['php'];
		$pages['blog/b']['meta']['tags'] = ['css'];

		$nav = $this->postNav($this->renderPost('blog/c', $pages));
		$this->assertSame([], $nav['related']);
		$this->assertStringNotContainsString('Related posts', $nav['html']);

		$pages['blog/c']['meta']['tags'] = ['go', 'rust'];
		$nav = $this->postNav($this->renderPost('blog/c', $pages));
		$this->assertSame([], $nav['related']);
		$this->assertStringNotContainsString('Related posts', $nav['html']);
		$this->assertStringNotContainsString('post-nav-related', $nav['html']);
		$this->assertCount(2, $nav['links']);
	}

	public function testHiddenAndRestrictedPagesAreLeftOut(): void
	{
		$pages = [];
		foreach ([
			self::postPage('blog/post', 'Post', 10, ['php']),
			self::postPage('blog/hidden', 'Hidden', 11, ['php'], ['hidden' => true]),
			self::postPage('blog/_underscore', 'Underscore', 12, ['php']),
			self::postPage('blog/members', 'Members', 13, ['php'], ['meta' => ['access' => 'members']]),
			self::postPage('blog/admins', 'Admins', 9, ['php'], ['meta' => ['access' => ['admin', 'staff']]]),
			self::postPage('blog/mixed', 'Mixed', 14, ['php'], ['meta' => ['access' => 'members, public']]),
			self::postPage('blog/public-list', 'Public list', 8, ['php'], ['meta' => ['access' => ['public']]]),
			self::postPage('blog/old', 'Old', 2, ['php']),
		] as $page) {
			$pages[$page['id']] = $page;
		}

		$nav = $this->postNav($this->renderPost('blog/post', $pages));
		$this->assertSame([
			'newer' => ['/blog/mixed', 'Mixed', 'Newer post'],
			'older' => ['/blog/public-list', 'Public list', 'Older post'],
		], $nav['links']);
		$this->assertSame(['/blog/mixed', '/blog/public-list', '/blog/old'], $nav['related']);
		foreach (['Hidden', 'Underscore', 'Members', 'Admins'] as $title) {
			$this->assertStringNotContainsString($title, $nav['html']);
		}
	}

	public function testNothingOnAPageWithoutDate(): void
	{
		$pages = self::blogFolder();
		foreach ([null, ''] as $date) {
			$pages['blog/c']['meta']['date'] = $date;
			$html = $this->renderPost('blog/c', $pages);

			$this->assertNull($this->postNav($html));
			$this->assertStringNotContainsString('post-nav', $html);
			$this->assertStringNotContainsString('Newer post', $html);
			$this->assertStringNotContainsString('Fourth', $html);
		}
		$html = $this->render('index', ['current_page' => ['id' => 'about'], 'meta' => ['title' => 'About']], [], ['' => self::blogFolder()]);
		$this->assertStringNotContainsString('post-nav', $html);
	}

	public function testPostNavIsAfterTheContentAndBeforeTheComments(): void
	{
		$html = $this->renderPost('blog/c', self::blogFolder());

		$nav = (int) strpos($html, '<nav class="post-nav"');
		$this->assertGreaterThan((int) strpos($html, '<p>Body</p>'), $nav);
		$this->assertLessThan((int) strpos($html, '<section id="comments">'), $nav);
		$this->assertStringNotContainsString('<script', $this->postNav($html)['html']);
		$this->assertSame(0, preg_match('/<[^>]+\son[a-z]+=/i', $html), 'inline event handler attribute found');
	}

	public function testPostNavStaysInTheLanguageOfThePost(): void
	{
		$fr = [];
		foreach ([
			self::postPage('fr/blog/a', 'Premier', 1, ['php']),
			self::postPage('fr/blog/b', 'Deuxième', 2, ['php']),
			self::postPage('fr/blog/c', 'Troisième', 3, ['php']),
		] as $page) {
			$fr[$page['id']] = $page;
		}
		$html = $this->render('index', [
			'current_page' => $fr['fr/blog/b'],
			'meta' => $fr['fr/blog/b']['meta'] + ['title' => 'Deuxième', 'time' => $fr['fr/blog/b']['time']],
		], self::blogFolder(), ['fr/blog' => $fr]);
		$nav = $this->postNav($html);

		$this->assertSame('Navigation entre les articles', $nav['label']);
		$this->assertSame([
			'newer' => ['/fr/blog/c', 'Troisième', 'Article plus récent'],
			'older' => ['/fr/blog/a', 'Premier', 'Article plus ancien'],
		], $nav['links']);
		$this->assertStringContainsString('<h2>Articles similaires</h2>', $nav['html']);
		$this->assertStringNotContainsString('/blog/d', $nav['html']);

		$es = ['es/blog/a' => self::postPage('es/blog/a', 'Uno', 1), 'es/blog/b' => self::postPage('es/blog/b', 'Dos', 2)];
		$nav = $this->postNav($this->renderPost('es/blog/b', $es));
		$this->assertSame('Navegación entre entradas', $nav['label']);
		$this->assertSame(['older' => ['/es/blog/a', 'Uno', 'Entrada anterior']], $nav['links']);
	}

	public function testPostNavStyleUsesThemeColoursAndWraps(): void
	{
		$css = $this->readStylesheet();
		$nav = $this->findBlock($css, '/\.post-nav\s*\{/');
		$this->assertNotNull($nav);
		$this->assertStringContainsString('var(--color-border)', $nav[2]);
		$list = $this->findBlock($css, '/main \.post-nav ul\s*\{/');
		$this->assertStringContainsString('flex-wrap: wrap', $list[2]);
		$item = $this->findBlock($css, '/main \.post-nav li\s*\{/');
		$this->assertStringContainsString('min-width: 0', $item[2]);
		$this->assertStringContainsString('overflow-wrap: anywhere', $item[2]);
		$narrow = $this->findBlock($css, '/@media \(max-width: 30rem\)\s*\{/');
		$this->assertNotNull($narrow);
		$this->assertMatchesRegularExpression('/main \.post-nav ul\s*\{[^}]*flex-direction: column/', $narrow[2]);
		$this->assertMatchesRegularExpression('/main \.post-nav li\s*\{[^}]*flex: 0 0 auto/', $narrow[2], 'stacked items must not take the 14rem basis as height');
		preg_match_all('/[^{}]*post-nav[^{}]*\{([^}]*)\}/', $css, $blocks);
		$this->assertNotEmpty($blocks[1]);
		foreach ($blocks[1] as $body) {
			$this->assertSame([], $this->literalColours($body));
		}
	}

	/** Three tagged posts as Pico hands them to the lists; post 1 has an excerpt. */
	private static function listedPosts(array $extra = []): array
	{
		$pages = [];
		for ($i = 1; $i <= 3; $i++) {
			$pages['blog/post-' . $i] = self::postPage('blog/post-' . $i, 'Post ' . $i, $i, ['a'], ['date_formatted' => 'd' . $i] + ($extra[$i] ?? []));
		}
		$pages['blog/post-1']['description'] = 'About';
		return $pages;
	}

	private const COMMENTS_CONFIG = ['csp_nonce' => 'n0nce', 'comments_url' => 'https://c.example', 'nextcloud_site' => 'web'];

	/** @return array<string, array{string, array}> the list pages: the blog index (both pages) and a tag page */
	public static function postListProvider(): array
	{
		return [
			'blog index page 1' => ['blog-index', ['meta' => ['title' => 'Blog'], 'blog_page' => 1, 'blog_posts_per_page' => 2]],
			'blog index page 2' => ['blog-index', ['meta' => ['title' => 'Blog'], 'blog_page' => 2, 'blog_posts_per_page' => 2]],
			'tag page' => ['blog-tag', ['meta' => ['title' => 'a', 'tag' => 'a']]],
		];
	}

	/** @return string[] the comment-count script tags of a page */
	private function commentCountScripts(string $html): array
	{
		preg_match_all('#<script[^>]*comment-counts\.js[^>]*>(?:(?!</script>).)*</script>#s', $html, $match);
		return $match[0];
	}

	/** @return string the decoded value of an attribute of a tag */
	private function attribute(string $tag, string $name): string
	{
		$this->assertSame(1, preg_match('#\s' . preg_quote($name, '#') . '="([^"]*)"#', $tag, $match), $name . ' missing');
		return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('postListProvider')]
	public function testListedPostsCarryTheirThreadAndThePageHasOneCountScript(string $template, array $variables): void
	{
		$html = $this->render($template, $variables + ['config' => self::COMMENTS_CONFIG, 'theme_url' => '/t'], self::listedPosts());

		preg_match_all('#<article class="post">\s*<h2><a href="([^"]*)">#', $html, $links);
		preg_match_all('#<p class="date" data-comments-thread="([^"]*)"><time#', $html, $threads);
		$this->assertNotEmpty($links[1]);
		$decoded = array_map(fn ($v) => html_entity_decode($v, ENT_QUOTES | ENT_HTML5), $threads[1]);
		$this->assertSame($links[1], $decoded, 'every listed post carries its page.url');

		$scripts = $this->commentCountScripts($html);
		$this->assertCount(1, $scripts);
		$tag = $scripts[0];
		$this->assertStringStartsWith('<script defer src="/t/comment-counts.js" ', $tag);
		$this->assertStringEndsWith('></script>', $tag);
		$this->assertSame(3, substr_count($html, '<script'), 'the two theme scripts and the count script');
		$this->assertSame('https://c.example/api/v1/counts?site=web', $this->attribute($tag, 'data-endpoint'));

		$script = $this->themeScript('comment-counts.js');
		$this->assertStringContainsString('document.currentScript', $script);
		$this->assertStringContainsString("script.getAttribute('data-endpoint')", $script);
		$this->assertSame(1, substr_count($script, 'fetch('), 'one request for the whole list');
		$this->assertStringContainsString('fetch(endpoint, {', $script);
		$this->assertStringContainsString("method: 'POST'", $script);
		$this->assertStringContainsString('body: JSON.stringify(urls)', $script);
		$this->assertStringNotContainsString('innerHTML', $script);
		$this->assertStringContainsString(".catch(function () {})", $script);
		$this->assertDoesNotMatchRegularExpression('#https?://#', $script, 'no request anywhere but the endpoint from the page');
		$this->assertStringContainsString("'#comments'", $script);
	}

	public function testThreadInTheListIsTheThreadThePostPageGivesRemark42(): void
	{
		$pages = self::listedPosts();
		$list = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'config' => self::COMMENTS_CONFIG], $pages);
		$post = $this->renderPost('blog/post-2', $pages);

		// the post page: its own address, origin + path
		$this->assertStringContainsString('/comments.js"></script>', $post);
		$this->assertStringContainsString('url: window.location.origin + window.location.pathname,', $this->themeScript('comments.js'));
		// the list: the post's page.url (the address the post page is opened at) ...
		$this->assertSame(1, preg_match('#<a href="/blog/post-2">Post 2</a></h2>\s*<p class="date" data-comments-thread="([^"]*)">#', $list, $match));
		$this->assertSame($pages['blog/post-2']['url'], html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5));
		// ... resolved against the list's address and cut down to origin + path in the same way
		$this->assertCount(1, $this->commentCountScripts($list));
		$script = $this->themeScript('comment-counts.js');
		$this->assertStringContainsString("var u = new URL(href, location.href);", $script);
		$this->assertStringContainsString('var thread = u.origin + u.pathname;', $script);
		$this->assertStringContainsString("link.href = item.getAttribute('data-comments-thread') + '#comments';", $script);
	}

	public function testListsWithoutCommentsUrlAreUnchanged(): void
	{
		$pages = self::listedPosts();
		$index = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'blog_page' => 2, 'blog_posts_per_page' => 2, 'config' => ['csp_nonce' => 'n0nce']], $pages);
		$tag = $this->render('blog-tag', ['meta' => ['title' => 'a', 'tag' => 'a'], 'config' => ['csp_nonce' => 'n0nce']], $pages);

		$this->assertStringContainsString("<main>\n"
			. "                    <h1>Blog</h1>\n"
			. "    <section class=\"blog-posts\">\n"
			. "            <article class=\"post\">\n"
			. "    <h2><a href=\"/blog/post-1\">Post 1</a></h2>    <p class=\"date\"><time datetime=\"2026-01-02\">d1</time></p>\n"
			. "        <p class=\"excerpt\">About</p>\n"
			. "    </article>\n"
			. "        </section>\n"
			. "\n"
			. "    <nav class=\"pagination\" aria-label=\"Blog&#x20;pages\">\n"
			. "        <a class=\"pagination-newer\" href=\"/blog\" rel=\"prev\">Newer posts</a>\n"
			. "        <span class=\"pagination-position\">Page 2 of 2</span>\n"
			. "    </nav>\n"
			. "    </main>", $index);
		$this->assertStringContainsString("<main>\n"
			. "                    <h1>a</h1>\n"
			. "    <p class=\"tag-page-nav\"><a href=\"/blog/tags\">All tags</a></p>\n"
			. "\n"
			. "    <section class=\"blog-posts\">\n"
			. "                        <article class=\"post\">\n"
			. "    <h2><a href=\"/blog/post-3\">Post 3</a></h2>    <p class=\"date\"><time datetime=\"2026-01-04\">d3</time></p>\n"
			. "    </article>\n"
			. "                            <article class=\"post\">\n"
			. "    <h2><a href=\"/blog/post-2\">Post 2</a></h2>    <p class=\"date\"><time datetime=\"2026-01-03\">d2</time></p>\n"
			. "    </article>\n"
			. "                            <article class=\"post\">\n"
			. "    <h2><a href=\"/blog/post-1\">Post 1</a></h2>    <p class=\"date\"><time datetime=\"2026-01-02\">d1</time></p>\n"
			. "        <p class=\"excerpt\">About</p>\n"
			. "    </article>\n"
			. "                </section>\n"
			. "    </main>", $tag);
		foreach ([$index, $tag] as $html) {
			$this->assertStringNotContainsString('data-comments-thread', $html);
			$this->assertSame([], $this->commentCountScripts($html));
			$this->assertSame(2, substr_count($html, '<script'));
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('postListProvider')]
	public function testPostWithoutCommentsCarriesNoThread(string $template, array $variables): void
	{
		$pages = self::listedPosts([2 => ['meta' => ['comments' => false]]]);
		$html = $this->render($template, $variables + ['config' => self::COMMENTS_CONFIG], $pages);

		$this->assertSame(0, preg_match('#href="/blog/post-2">Post 2</a></h2>\s*<p class="date" data-#', $html));
		$this->assertStringNotContainsString('data-comments-thread="&#x2F;blog&#x2F;post-2"', $html);
		$this->assertSame(substr_count($html, 'data-comments-thread=') > 0 ? 1 : 0, count($this->commentCountScripts($html)));

		// no post allows comments: no script at all
		$none = self::listedPosts(array_fill(1, 3, ['meta' => ['comments' => false]]));
		$html = $this->render($template, $variables + ['config' => self::COMMENTS_CONFIG], $none);
		$this->assertStringNotContainsString('data-comments-thread', $html);
		$this->assertSame([], $this->commentCountScripts($html));
		$this->assertSame(2, substr_count($html, '<script'));
	}

	public static function commentCountTextsProvider(): array
	{
		return [
			'en' => ['blog/index', '1 comment', '%d comments'],
			'fr' => ['fr/blog/index', '1 commentaire', '%d commentaires'],
			'es' => ['es/blog/index', '1 comentario', '%d comentarios'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('commentCountTextsProvider')]
	public function testCountTextsComeFromTheThemeLanguage(string $id, string $one, string $other): void
	{
		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'current_page' => ['id' => $id], 'config' => self::COMMENTS_CONFIG], self::listedPosts());

		$tag = $this->commentCountScripts($html)[0];
		$this->assertSame($one, $this->attribute($tag, 'data-text-one'));
		$this->assertSame($other, $this->attribute($tag, 'data-text-other'));

		$script = $this->themeScript('comment-counts.js');
		$this->assertStringContainsString("one: script.getAttribute('data-text-one')", $script);
		$this->assertStringContainsString("other: script.getAttribute('data-text-other')", $script);
		$this->assertStringContainsString("count === 1 ? texts.one : texts.other.replace('%d', String(count))", $script);
		$this->assertStringContainsString('!(count >= 1)', $script);
	}

	public function testCountScriptAttributesAreEscaped(): void
	{
		$config = ['comments_url' => 'https://c.example/"</script>', 'nextcloud_site' => 'w&b'];
		$html = $this->render('blog-index', ['meta' => ['title' => 'Blog'], 'config' => $config], self::listedPosts());

		$this->assertStringNotContainsString('"</script>', $html);
		$tag = $this->commentCountScripts($html)[0];
		$this->assertSame('https://c.example/"</script>/api/v1/counts?site=w%26b', $this->attribute($tag, 'data-endpoint'));
	}

	/* Code highlighting */

	private const HIGHLIGHT_LANGUAGES = ['bash', 'php', 'sql', 'javascript', 'yaml', 'apache', 'nginx', 'ini', 'dockerfile', 'xml'];

	private const HIGHLIGHT_SCRIPT_TAG = '<script defer src="/themes/default/highlight.min.js"></script>';

	private const HIGHLIGHT_INIT_TAG = '<script defer src="/themes/default/code-highlight.js"></script>';

	private const HIGHLIGHT_STYLE_TAG = '<link rel="stylesheet" href="/themes/default/highlight.css">';

	private function renderIndex(string $content, array $extra = [], array $sources = []): string
	{
		$variables = [
			'meta' => ['title' => 'A page'],
			'content' => $content,
			'theme_url' => '/themes/default',
			'config' => ['csp_nonce' => 'n0nce'],
		];
		return $this->render('index', array_replace($variables, $extra), [], [], $sources);
	}

	private function indexBeforeHighlighting(): string
	{
		return (string) file_get_contents(__DIR__ . '/fixtures/index-before-highlighting.twig');
	}

	public static function pageWithoutCodeBlockProvider(): array
	{
		return [
			'no content' => ['', []],
			'paragraphs' => ['<p>Hello</p><p>World</p>', []],
			'inline code' => ['<p>Run <code>ls -la</code> and <code class="language-php">echo 1;</code></p>', []],
			'word pre' => ['<p>A preview of the preamble</p>', []],
			'post with comments' => [
				'<p>Body <code>x</code></p>',
				[
					'meta' => ['title' => 'Post', 'date' => '2024-05-01', 'date_formatted' => 'May 1, 2024'],
					'config' => ['csp_nonce' => 'n0nce', 'comments_url' => 'https://c.example', 'nextcloud_site' => 'web'],
				],
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('pageWithoutCodeBlockProvider')]
	public function testPageWithoutCodeBlockRendersAsBefore(string $content, array $extra): void
	{
		$expected = $this->renderIndex($content, $extra, ['index' => $this->indexBeforeHighlighting()]);
		$html = $this->renderIndex($content, $extra);

		$this->assertSame($expected, $html);
		$this->assertStringNotContainsString('highlight.min.js', $html);
		$this->assertStringNotContainsString('hljs', $html);
		$this->assertStringNotContainsString('--hl-', $html);
		$this->assertStringNotContainsString('highlight.css', $html);
		$this->assertStringNotContainsString('code-highlight.js', $html);
	}

	public function testPageWithCodeBlockLoadsScriptAndColours(): void
	{
		$content = '<p>Run <code>ls</code>:</p><pre><code>ls -la /tmp' . "\n" . '</code></pre>';
		$html = $this->renderIndex($content);
		$head = substr($html, 0, (int) strpos($html, '</head>'));
		$afterMain = substr($html, (int) strpos($html, '</main>'));

		$this->assertSame(1, substr_count($html, self::HIGHLIGHT_SCRIPT_TAG));
		$this->assertStringContainsString(self::HIGHLIGHT_SCRIPT_TAG, $afterMain);
		$this->assertSame(1, substr_count($html, 'highlight.min.js'));

		$this->assertSame(1, substr_count($html, self::HIGHLIGHT_STYLE_TAG));
		$this->assertStringContainsString(self::HIGHLIGHT_STYLE_TAG, $head);
		$this->assertLessThan(strpos($head, self::HIGHLIGHT_STYLE_TAG), (int) strpos($head, '/style.css'), 'colours come after the stylesheet');
		$style = $this->highlightStyle();
		$this->assertStringContainsString('.hljs-keyword', $style);
		$this->assertStringContainsString('--hl-keyword', $style);

		$init = $this->highlightInitScript($html);
		$this->assertStringContainsString('hljs.highlight(text, {language: language, ignoreIllegals: true})', $init);

		// the content itself is printed unchanged
		$this->assertStringContainsString($content, $html);
	}

	public function testLabelledCodeBlockAlsoLoadsHighlighting(): void
	{
		$html = $this->renderIndex('<pre><code class="language-php">&lt;?php echo 1;</code></pre>');
		$this->assertSame(1, substr_count($html, self::HIGHLIGHT_SCRIPT_TAG));
	}

	public function testWithCodeBlockOnlyStyleAndScriptsAreAdded(): void
	{
		$content = '<pre><code>ls</code></pre>';
		$expected = $this->renderIndex($content, [], ['index' => $this->indexBeforeHighlighting()]);
		$html = $this->renderIndex($content);

		$html = str_replace(self::HIGHLIGHT_STYLE_TAG, '', $html, $styles);
		$html = (string) preg_replace('#' . preg_quote(self::HIGHLIGHT_SCRIPT_TAG, '#') . '\s*' . preg_quote(self::HIGHLIGHT_INIT_TAG, '#') . '#s', '', $html, 1, $scripts);
		$this->assertSame([1, 1], [$styles, $scripts]);
		$this->assertSame(
			(string) preg_replace('#\s+#', ' ', $expected),
			(string) preg_replace('#\s+#', ' ', $html)
		);
	}

	public function testOnlyIndexTemplateLoadsHighlighting(): void
	{
		foreach (self::TEMPLATES as $name) {
			$source = (string) file_get_contents(self::THEME_DIR . $name . '.twig');
			if ($name === 'index') {
				$this->assertSame(1, substr_count($source, 'highlight.min.js'));
			} else {
				$this->assertStringNotContainsString('highlight.min.js', $source, $name);
			}
		}
	}

	private function highlightInitScript(string $html): string
	{
		$this->assertSame(1, preg_match('#' . preg_quote(self::HIGHLIGHT_SCRIPT_TAG, '#') . '\s*' . preg_quote(self::HIGHLIGHT_INIT_TAG, '#') . '#s', $html));
		return $this->themeScript('code-highlight.js');
	}

	/** @return string the init script (code-highlight.js), which index.twig loads right after highlight.min.js */
	private function highlightSource(): string
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'index.twig');
		$this->assertSame(1, preg_match('#<script defer src="\{\{ theme_url \}\}/highlight.min.js"></script>\s*<script defer src="\{\{ theme_url \}\}/code-highlight.js"></script>#s', $source));
		return $this->themeScript('code-highlight.js');
	}

	public function testInitScriptHighlightsOnlyLabelledBlocksAndNeverGuesses(): void
	{
		$script = $this->highlightSource();

		foreach (['highlightAuto', 'highlightAll', 'highlightElement', 'relevance', 'MIN_RELEVANCE', 'DETECTED'] as $word) {
			$this->assertStringNotContainsString($word, $script);
		}
		$this->assertSame(1, substr_count($script, 'hljs.highlight('));
		$this->assertStringContainsString('hljs.highlight(text, {language: language, ignoreIllegals: true})', $script);
		// no known label leaves the language empty, and an empty language returns before anything is changed
		$this->assertStringContainsString("var language = '';", $script);
		$this->assertMatchesRegularExpression("/if \\(language === ''\\) \\{\\s*return;\\s*\\}.*hljs\\.highlight\\(/s", $script);
		// the script never touches the class of a block
		$this->assertStringNotContainsString('classList', $script);
		$this->assertStringNotContainsString('removeAttribute', $script);
		$this->assertStringNotContainsString('className =', $script);
	}

	public function testInitScriptMapsTheLabelsOfTheCleanerList(): void
	{
		$script = $this->highlightSource();
		$this->assertSame(1, preg_match('/var LABELS = \{(.*?)\};/s', $script, $labels));
		preg_match_all("/(\w+): '(\w*)'/", $labels[1], $pairs, PREG_SET_ORDER);
		$map = [];
		foreach ($pairs as $pair) {
			$map[$pair[1]] = $pair[2];
		}
		ksort($map);

		$this->assertSame([
			'apache' => 'apache', 'bash' => 'bash', 'console' => '', 'dockerfile' => 'dockerfile', 'html' => 'xml',
			'ini' => 'ini', 'javascript' => 'javascript', 'js' => 'javascript', 'nginx' => 'nginx', 'php' => 'php',
			'plaintext' => '', 'sh' => 'bash', 'shell' => 'bash', 'sql' => 'sql', 'text' => '', 'xml' => 'xml',
			'yaml' => 'yaml', 'yml' => 'yaml',
		], $map);
		foreach (array_unique(array_filter($map)) as $language) {
			$this->assertContains($language, self::HIGHLIGHT_LANGUAGES);
		}

		// exactly the labels the HTML cleaner lets through on <code>
		$pico = (string) file_get_contents(__DIR__ . '/../../../lib/Pico.php');
		$this->assertSame(1, preg_match("/'Attr\\.AllowedClasses', \\[(.*?)\\]/s", $pico, $allowed));
		preg_match_all("/'language-(\w+)'/", $allowed[1], $classes);
		$cleaner = $classes[1];
		sort($cleaner);
		$this->assertSame(array_keys($map), $cleaner);
	}

	public function testInitScriptLeavesBlocksAloneOnAnyFailure(): void
	{
		$script = $this->highlightSource();

		$this->assertStringContainsString("document.querySelectorAll('main pre > code')", $script, 'only code blocks, never inline code');
		$this->assertStringContainsString('if (!hljs || !hljs.highlight) {', $script);
		$this->assertStringContainsString('if (code.children.length) {', $script);
		$this->assertStringContainsString("if (language === '') {", $script);
		// each block saves its markup first and gets it back on any error or when the text changed
		$this->assertMatchesRegularExpression('/var html = code\.innerHTML;.*try \{.*\} catch \(e\) \{\s*code\.innerHTML = html;/s', $script);
		$this->assertStringContainsString('if (code.textContent !== text) {', $script);
		$this->assertStringContainsString("document.addEventListener('DOMContentLoaded', run);", $script);
	}

	public function testHighlightingAddsNoElementsNoHandlersAndNoRequests(): void
	{
		$script = $this->highlightSource();
		foreach (['createElement', 'appendChild', 'insertBefore', 'insertAdjacent', 'button', 'clipboard', 'line', 'fetch', 'XMLHttpRequest', 'http', 'eval('] as $word) {
			$this->assertStringNotContainsStringIgnoringCase($word, $script);
		}

		$html = $this->renderIndex('<pre><code>ls</code></pre>');
		$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'no inline event handlers');
		$this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#', $html, 'nothing from another host');
		$this->assertStringNotContainsString('@font-face', $html);
		$this->assertStringNotContainsString('@import', $html);
		$this->assertStringNotContainsString('url(', $html);
	}

	/** @return string highlight.css (the token colours) without comments; index.twig has no <style> */
	private function highlightStyle(): string
	{
		$source = (string) file_get_contents(self::THEME_DIR . 'index.twig');
		$this->assertStringNotContainsString('<style', $source);
		$this->assertSame(1, substr_count($source, '<link rel="stylesheet" href="{{ theme_url }}/highlight.css">'));
		return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::THEME_DIR . 'highlight.css'));
	}

	public function testTokenColoursOnlySetColourFromThemeProperties(): void
	{
		$style = $this->highlightStyle();
		$root = $this->rootBlock($style);
		$rules = substr($style, 0, $root[0]) . substr($style, $root[1]);
		$pairs = $this->lightDarkPairs($root[2]);

		$this->assertGreaterThanOrEqual(6, count($pairs));
		$this->assertSame([], $this->literalColours($rules));
		$this->assertStringNotContainsString('light-dark(', $rules);

		preg_match_all('/([^{}]+)\{([^{}]*)\}/', $rules, $blocks, PREG_SET_ORDER);
		$this->assertNotEmpty($blocks);
		$used = [];
		foreach ($blocks as $block) {
			foreach (explode(',', $block[1]) as $selector) {
				$this->assertMatchesRegularExpression('/^\.hljs-[\w-]+(\.[\w-]+)*( \.hljs-[\w-]+)?$/', trim($selector), 'only token classes');
			}
			$this->assertSame(1, preg_match('/^\s*color: var\((--hl-[\w-]+)\);\s*$/', $block[2], $declaration), 'only a colour: ' . $block[2]);
			$this->assertArrayHasKey($declaration[1], $pairs);
			$used[$declaration[1]] = true;
		}
		$this->assertEqualsCanonicalizing(array_keys($pairs), array_keys($used));
	}

	public function testEveryTokenColourMeetsContrastOnTheCodeBackground(): void
	{
		[, , $rootBody] = $this->rootBlock($this->readStylesheet());
		$codeBackground = $this->lightDarkPairs($rootBody)['--color-code-bg'];
		$this->assertSame(['#f5f5f5', '#1e1e1e'], $codeBackground);

		$pairs = $this->lightDarkPairs($this->rootBlock($this->highlightStyle())[2]);
		$this->assertNotEmpty($pairs);
		foreach ($pairs as $name => $values) {
			$this->assertStringStartsWith('--hl-', $name);
			foreach (['light' => 0, 'dark' => 1] as $scheme => $index) {
				$this->assertMatchesRegularExpression('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', $values[$index], $name);
				$this->assertGreaterThanOrEqual(
					4.5,
					$this->contrast($values[$index], $codeBackground[$index]),
					$scheme . ' ' . $name . ' on --color-code-bg'
				);
			}
		}
	}

	public function testVendoredHighlightJsHasVersionSourceAndLicence(): void
	{
		$file = (string) file_get_contents(self::THEME_DIR . 'highlight.min.js');
		$this->assertStringStartsWith('/*!', $file);
		$header = substr($file, 0, (int) strpos($file, '*/'));

		$this->assertStringContainsString('highlight.js 11.11.1', $header);
		$this->assertStringContainsString('https://github.com/highlightjs/highlight.js', $header);
		$this->assertStringContainsString('https://registry.npmjs.org/@highlightjs/cdn-assets/-/cdn-assets-11.11.1.tgz', $header);
		$this->assertStringContainsString('BSD-3-Clause', $header);
		$this->assertStringContainsString('BSD 3-Clause License', $header);
		$this->assertStringContainsString('Copyright (c) 2006, Ivan Sagalaev.', $header);
		$this->assertStringContainsString('THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS"', $header);

		$body = substr($file, strlen($header));
		$this->assertStringStartsWith("*/\nvar hljs=function(){", $body);
		$this->assertStringContainsString('n.versionString="11.11.1"', $body);
		$this->assertStringNotContainsString('export{', $body);
		preg_match_all('/hljs\.registerLanguage\("(\w+)"/', $body, $languages);
		$this->assertSame(self::HIGHLIGHT_LANGUAGES, $languages[1]);
		foreach (['fetch(', 'XMLHttpRequest', 'import(', 'eval(', 'new Function'] as $word) {
			$this->assertStringNotContainsString($word, $body);
		}
	}

	/* Search page */

	private const SEARCH_SCRIPT_TAG = '<script defer src="/themes/default/search.js"></script>';

	private function renderSearch(string $id = 'blog/search'): string
	{
		$post = self::postPage('blog/secret-post', 'A very secret post title', 3, ['news'], ['description' => 'Its description']);
		return $this->render('search', [
			'current_page' => ['id' => $id],
			'meta' => ['title' => 'Search'],
			'theme_url' => '/themes/default',
			'config' => ['csp_nonce' => 'n0nce'],
			'pages' => self::TRANSLATED_PAGES,
		], ['blog/secret-post' => $post]);
	}

	public function testSearchPageNeitherLoadsLunrNorListsPosts(): void
	{
		$html = $this->renderSearch();
		$this->assertStringNotContainsString('lunr', $html);
		$this->assertStringNotContainsString('A very secret post title', $html);
		$this->assertStringNotContainsString('Its description', $html);
		$this->assertStringNotContainsString('secret-post', $html);
		$this->assertStringNotContainsString('var posts', $html);
		$this->assertFileDoesNotExist(self::THEME_DIR . 'lunr.min.js');

		$source = (string) file_get_contents(self::THEME_DIR . 'search.twig');
		$this->assertStringNotContainsString('pages(', $source);
		$this->assertStringNotContainsString('lunr', $source);
	}

	public function testSearchPageLoadsOnlyItsScriptFromAFile(): void
	{
		$html = $this->renderSearch();
		$this->assertSame(1, substr_count($html, self::SEARCH_SCRIPT_TAG));
		$this->assertStringContainsString(self::SEARCH_SCRIPT_TAG, substr($html, (int) strpos($html, '</main>')));
		$this->assertSame(0, preg_match('/<script(?![^>]*\ssrc=")(?![^>]*type="application\/ld\+json")[^>]*>/', $html), 'inline script');
		$this->assertStringNotContainsString('nonce', $html);
		$this->assertStringNotContainsString('<style', $html);
		// the theme toggle and the search script; no inline search code
		$this->assertSame(3, substr_count($html, '<script'));

		$this->assertSame(1, preg_match('#<form id="search-form" role="search" hidden data-endpoint="([^"]*)"#', $html, $form));
		$this->assertSame('/search.json', html_entity_decode($form[1], ENT_QUOTES | ENT_HTML5));
		$this->assertStringContainsString('<input type="search" id="search-input" name="q"', $html);

		foreach (self::TEMPLATES as $name) {
			$source = (string) file_get_contents(self::THEME_DIR . $name . '.twig');
			$this->assertSame($name === 'search' ? 1 : 0, substr_count($source, '/search.js"'), $name);
			$this->assertSame($name === 'search' ? 1 : 0, substr_count($source, 'search.json'), $name);
		}
	}

	public static function searchTextsProvider(): array
	{
		return [
			'en' => ['blog/search', 'Search needs JavaScript. Please turn it on in your browser to search the posts.', 'No results found.', 'Search posts…'],
			'fr' => ['fr/blog/search', 'La recherche nécessite JavaScript. Activez-le dans votre navigateur pour rechercher dans les articles.', 'Aucun résultat.', 'Rechercher des articles…'],
			'es' => ['es/blog/search', 'La búsqueda necesita JavaScript. Actívalo en tu navegador para buscar en las entradas.', 'No se encontraron resultados.', 'Buscar entradas…'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('searchTextsProvider')]
	public function testWithoutJavaScriptTheSearchPageSaysItNeedsIt(string $id, string $noscript, string $noResults, string $placeholder): void
	{
		$html = $this->renderSearch($id);
		$this->assertStringContainsString('<noscript><p class="search-noscript">' . htmlspecialchars($noscript, ENT_NOQUOTES) . '</p></noscript>', $html);

		$this->assertSame(1, preg_match('#<form [^>]*\bhidden\b[^>]*data-no-results="([^"]*)" data-error="([^"]*)">#', $html, $form));
		$this->assertSame($noResults, html_entity_decode($form[1], ENT_QUOTES | ENT_HTML5));
		$this->assertNotSame('', $form[2]);
		$this->assertSame(1, preg_match('#placeholder="([^"]*)"#', $html, $input));
		$this->assertSame($placeholder, html_entity_decode($input[1], ENT_QUOTES | ENT_HTML5));
	}

	public function testSearchScriptBuildsResultsWithoutHtml(): void
	{
		$script = (string) file_get_contents(self::THEME_DIR . 'search.js');

		foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', 'RegExp(', 'DOMParser', 'createContextualFragment', 'jQuery', '$('] as $word) {
			$this->assertStringNotContainsString($word, $script);
		}
		$this->assertStringContainsString('.textContent = ', $script);
		$this->assertStringContainsString("document.createElement('mark')", $script);
		$this->assertStringContainsString('document.createTextNode(', $script);
		// the only regular expressions are fixed ones
		preg_match_all('#(?<![\w)\]])/(?![/*])((?:\\\\.|\[[^\]]*\]|[^/\n\\\\])+)/[gimsuy]*#', $script, $regexes);
		$this->assertSame(['[\p{L}\p{N}]+', '^(https?:\/\/|\/(?!\/))'], $regexes[1]);
	}

	public function testSearchScriptLoadsTheDocumentOnceAndNeverSendsTheQuery(): void
	{
		$script = (string) file_get_contents(self::THEME_DIR . 'search.js');

		// one request, to the endpoint from the page as it is: no query string is ever added
		$this->assertSame(1, substr_count($script, 'fetch('));
		$this->assertStringContainsString('fetch(endpoint, ', $script);
		$this->assertStringContainsString("form.getAttribute('data-endpoint')", $script);
		$this->assertStringNotContainsString('encodeURIComponent', $script);
		$this->assertStringNotContainsString("'q='", $script);
		$this->assertStringNotContainsString("'?'", $script);
		$this->assertStringNotContainsString('://', $script);
		// loaded once, again only after a failure, and only when the visitor types or arrives with ?q=
		$this->assertSame(1, substr_count($script, 'if (!loading) {'));
		$this->assertStringContainsString('loading = null;', $script);
		$this->assertStringContainsString('if (posts === null) {', $script);
		$this->assertStringContainsString("input.addEventListener('input', function () {", $script);
		$this->assertSame(3, substr_count($script, 'load()'));
		$this->assertSame(0, substr_count(substr($script, (int) strpos($script, 'form.hidden = false;')), 'load()'));
	}

	public function testSearchScriptMatchesRanksAndCutsLikeTheTicket(): void
	{
		$script = (string) file_get_contents(self::THEME_DIR . 'search.js');

		$this->assertStringContainsString('var MAX_RESULTS = 50;', $script);
		$this->assertStringContainsString('var SNIPPET_LENGTH = 160;', $script);
		$this->assertStringContainsString('var MAX_TERMS = 8;', $script);
		$this->assertStringContainsString('var MAX_QUERY_LENGTH = 100;', $script);
		$this->assertStringContainsString('found.slice(0, MAX_RESULTS)', $script);
		// case ignored, a word also finds longer words that start with it
		$this->assertStringContainsString('match[0].toLowerCase()', $script);
		$this->assertStringContainsString('return word.lastIndexOf(term, 0) === 0;', $script);
		// more words, then title, then tags and description, then the document's order (newest first)
		$this->assertStringContainsString(
			'return (b.count - a.count) || (b.titleCount - a.titleCount) || (b.metaCount - a.metaCount)' . "\n"
				. '                || (a.post.order - b.post.order);',
			$script
		);
		$this->assertStringContainsString("metaWords: words(description + ' ' + tags.join(' '))", $script);
		// snippet around the first match in the text, else the description, else the start of the text
		$this->assertStringContainsString('excerpt = snippet(post.text, text.first);', $script);
		$this->assertStringContainsString('excerpt = post.description;', $script);
		$this->assertStringContainsString('excerpt = snippet(post.text, 0);', $script);
	}

	public function testSearchScriptWaitsAndFollowsTheAddress(): void
	{
		$script = (string) file_get_contents(self::THEME_DIR . 'search.js');

		$this->assertStringContainsString('var DELAY = 300;', $script);
		$this->assertStringContainsString('var MIN_LENGTH = 2;', $script);
		$this->assertStringContainsString('timer = setTimeout(show, DELAY);', $script);
		$this->assertStringContainsString('clearTimeout(timer)', $script);
		// results always follow what the box holds when they are shown
		$this->assertStringContainsString("function show() {\n        var query = input.value.trim();", $script);
		$this->assertStringContainsString('load().then(show, ', $script);
		$this->assertStringContainsString("new URLSearchParams(window.location.search).get('q')", $script);
		$this->assertStringContainsString("address.searchParams.set('q', query)", $script);
		$this->assertStringContainsString('history.replaceState(', $script);
		$this->assertStringContainsString('form.hidden = false;', $script);
	}
}
