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
}
