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

use OCA\CMSPico\Pico\Core\Pico as PicoCore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An unquoted date-only `Date:` (which YAML turns into a UTC-midnight timestamp) must mean
 * that calendar day in the website's timezone, east or west of UTC.
 */
class DateOnlyMetaTest extends TestCase
{
	/** @var string */
	private $timezone;

	protected function setUp(): void
	{
		$this->timezone = date_default_timezone_get();
	}

	protected function tearDown(): void
	{
		date_default_timezone_set($this->timezone);
	}

	public static function timezones(): array
	{
		return [
			'west of UTC' => [ 'America/Los_Angeles' ],
			'east of UTC' => [ 'Asia/Tokyo' ],
		];
	}

	#[DataProvider('timezones')]
	public function testUnquotedDateOnlyKeepsTheWrittenDay(string $timezone): void
	{
		// Pico sets the website's timezone as PHP's default timezone
		date_default_timezone_set($timezone);

		$dir = sys_get_temp_dir() . '/';
		$pico = new PicoCore($dir, $dir, $dir, $dir, false);
		$pico->setConfig([ 'timezone' => $timezone, 'date_format' => '%Y-%m-%d %H:%M' ]);

		$meta = @$pico->parseFileMeta(
			"---\nTitle: Post\nDate: 2021-02-05\n---\nBody\n",
			[ 'Title' => 'title', 'Date' => 'date', 'Time' => 'time', 'Formatted Date' => 'date_formatted' ]
		);

		$this->assertSame('2021-02-05', $meta['date']);
		$this->assertSame('2021-02-05 00:00', $meta['date_formatted']);
		$this->assertIsInt($meta['time']);
		$this->assertSame('2021-02-05 00:00:00', date('Y-m-d H:i:s', $meta['time']));
	}
}
