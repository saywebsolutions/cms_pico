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

	public function testPageTemplatesExtendBaseWithoutOwnCanonicalLink(): void
	{
		foreach (['index', 'blog-index', 'blog-tags', 'blog-tag', 'search'] as $template) {
			$source = file_get_contents(self::THEME_DIR . $template . '.twig');
			$this->assertStringContainsString('{% extends "base.twig" %}', $source, $template);
			$this->assertStringNotContainsString('canonical', $source, $template);
		}
	}
}
