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

use OCA\CMSPico\Pico\PublicPages;
use PHPUnit\Framework\TestCase;

class PublicPagesTest extends TestCase
{
	private const NOW = 1796000000;

	public function testDraftsAreNotPublished(): void
	{
		$this->assertFalse(PublicPages::isPublished([ 'Draft' => true ], self::NOW));
		$this->assertFalse(PublicPages::isPublished([ 'draft' => true ], self::NOW));
		$this->assertFalse(PublicPages::isPublished([ 'Draft' => true, 'time' => self::NOW - 86400 ], self::NOW));
		$this->assertTrue(PublicPages::isDraft([ 'draft' => true ]));
	}

	public function testOnlyAYamlTrueMakesADraft(): void
	{
		foreach ([ 'true', 'yes', 1, false, null, '' ] as $value) {
			$this->assertTrue(PublicPages::isPublished([ 'Draft' => $value ], self::NOW), var_export($value, true));
			$this->assertTrue(PublicPages::isPublished([ 'draft' => $value ], self::NOW), var_export($value, true));
		}
	}

	public function testPagesDatedLaterThanNowAreNotPublished(): void
	{
		$this->assertFalse(PublicPages::isPublished([ 'time' => self::NOW + 1 ], self::NOW));
		$this->assertTrue(PublicPages::isPublished([ 'time' => self::NOW ], self::NOW));
		$this->assertTrue(PublicPages::isPublished([ 'time' => self::NOW - 1 ], self::NOW));
		$this->assertSame(self::NOW + 1, PublicPages::getScheduledTime([ 'time' => (string) (self::NOW + 1) ]));
	}

	public function testPagesWithoutDateArePublished(): void
	{
		$this->assertTrue(PublicPages::isPublished([], self::NOW));
		$this->assertTrue(PublicPages::isPublished([ 'time' => '', 'date' => '' ], self::NOW));
		$this->assertNull(PublicPages::getScheduledTime([ 'time' => '' ]));
	}

	public function testListingsApplyTheRule(): void
	{
		$page = [ 'id' => 'blog/post', 'meta' => [ 'time' => self::NOW ] ];
		$this->assertTrue(PublicPages::isListed('blog/post', $page, self::NOW));
		$this->assertFalse(PublicPages::isListed('blog/post', $page, self::NOW - 1));

		$draft = [ 'id' => 'blog/draft', 'meta' => [ 'Draft' => true ] ];
		$this->assertFalse(PublicPages::isListed('blog/draft', $draft, self::NOW));
		$this->assertFalse(PublicPages::isListed('blog/draft', $draft));
	}
}
