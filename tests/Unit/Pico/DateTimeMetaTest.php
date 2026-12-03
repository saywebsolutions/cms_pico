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
 * A `Date:` with a time of day keeps its exact moment, even when that moment is midnight UTC.
 */
class DateTimeMetaTest extends TestCase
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

	public static function dates(): array
	{
		$midnightUtc = gmmktime(0, 0, 0, 2, 5, 2021);
		return [
			'UTC midnight, west of UTC' => [ 'America/Los_Angeles', '2021-02-05T00:00:00Z', $midnightUtc, '2021-02-04 16:00:00' ],
			'UTC midnight, east of UTC' => [ 'Asia/Tokyo', '2021-02-05T00:00:00Z', $midnightUtc, '2021-02-05 09:00:00' ],
			'offset, west of UTC' => [ 'America/Los_Angeles', '2021-02-05T09:00:00+09:00', $midnightUtc, '2021-02-04 16:00:00' ],
			'space-separated with zone, west of UTC' => [ 'America/Los_Angeles', '2021-02-05 00:00:00 Z', $midnightUtc, '2021-02-04 16:00:00' ],
		];
	}

	/**
	 * A date with a time of day but without a timezone means that moment in the website's timezone,
	 * whether it is written quoted or unquoted, with or without seconds.
	 */
	public static function datesWithoutZone(): array
	{
		return [
			'unquoted, space-separated, west of UTC' => [ 'America/Los_Angeles', '2026-12-10 09:30:00', '2026-12-10 09:30:00' ],
			'unquoted, space-separated, east of UTC' => [ 'Europe/Berlin', '2026-12-10 09:30:00', '2026-12-10 09:30:00' ],
			'unquoted, T-separated' => [ 'Europe/Berlin', '2026-12-10T09:30:00', '2026-12-10 09:30:00' ],
			'unquoted, midnight' => [ 'Asia/Tokyo', '2026-12-10 00:00:00', '2026-12-10 00:00:00' ],
			'unquoted, with comment' => [ 'Europe/Berlin', '2026-12-10 09:30:00 # later', '2026-12-10 09:30:00' ],
			'quoted' => [ 'Europe/Berlin', "'2026-12-10 09:30:00'", '2026-12-10 09:30:00' ],
			'without seconds' => [ 'Europe/Berlin', '2026-12-10 09:30', '2026-12-10 09:30' ],
		];
	}

	#[DataProvider('datesWithoutZone')]
	public function testDateTimeWithoutZoneIsInWebsiteTimezone(string $timezone, string $raw, string $date): void
	{
		date_default_timezone_set($timezone);

		$dir = sys_get_temp_dir() . '/';
		$pico = new PicoCore($dir, $dir, $dir, $dir, false);
		$pico->setConfig([ 'timezone' => $timezone, 'date_format' => '%Y-%m-%d %H:%M' ]);

		$meta = @$pico->parseFileMeta(
			"---\nTitle: Post\nDate: " . $raw . "\n---\nBody\n",
			[ 'Title' => 'title', 'Date' => 'date', 'Time' => 'time', 'Formatted Date' => 'date_formatted' ]
		);

		$expected = (new \DateTimeImmutable('2026-12-10 ' . substr($date, 11), new \DateTimeZone($timezone)))->getTimestamp();
		$this->assertSame($expected, $meta['time']);
		$this->assertSame($date, $meta['date']);
	}

	#[DataProvider('dates')]
	public function testDateWithTimeOfDayKeepsItsMoment(string $timezone, string $raw, int $time, string $date): void
	{
		date_default_timezone_set($timezone);

		$dir = sys_get_temp_dir() . '/';
		$pico = new PicoCore($dir, $dir, $dir, $dir, false);
		$pico->setConfig([ 'timezone' => $timezone, 'date_format' => '%Y-%m-%d %H:%M' ]);

		$meta = @$pico->parseFileMeta(
			"---\nTitle: Post\nDate: " . $raw . "\n---\nBody\n",
			[ 'Title' => 'title', 'Date' => 'date', 'Time' => 'time', 'Formatted Date' => 'date_formatted' ]
		);

		$this->assertSame($time, $meta['time']);
		$this->assertSame($date, $meta['date']);
	}

	public function testDatesSortByTime(): void
	{
		date_default_timezone_set('America/Los_Angeles');

		$dir = sys_get_temp_dir() . '/';
		$pico = new PicoCore($dir, $dir, $dir, $dir, false);
		$pico->setConfig([ 'timezone' => 'America/Los_Angeles', 'date_format' => '%Y-%m-%d' ]);
		$headers = [ 'Title' => 'title', 'Date' => 'date', 'Time' => 'time', 'Formatted Date' => 'date_formatted' ];

		$earlier = @$pico->parseFileMeta("---\nDate: 2021-02-05\n---\n", $headers);
		$later = @$pico->parseFileMeta("---\nDate: 2021-02-06\n---\n", $headers);

		$this->assertLessThan($later['time'], $earlier['time']);
	}
}
