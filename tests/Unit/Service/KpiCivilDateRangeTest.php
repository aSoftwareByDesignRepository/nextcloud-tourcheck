<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\KpiService;
use OCA\TourCheck\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * KPI date pickers speak inclusive civil dates in the site's timezone while
 * round rows are stored as UTC instants. The conversion is the boundary
 * contract that prevents both the excluded-To-day and server-timezone bugs.
 */
final class KpiCivilDateRangeTest extends TestCase
{
	private KpiService $svc;

	protected function setUp(): void
	{
		parent::setUp();
		$this->svc = new KpiService(
			$this->createMock(AccessControlService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
		);
	}

	public function testNegativeOffsetToDateBecomesNextCivilDayInUtc(): void
	{
		$range = $this->svc->inclusiveCivilRange('2026-10-01', '2026-10-20', 'America/New_York');
		self::assertSame('2026-10-01 04:00:00', $range['from']->format('Y-m-d H:i:s'));
		self::assertSame('2026-10-21 04:00:00', $range['toExclusive']->format('Y-m-d H:i:s'));
		self::assertSame('UTC', $range['from']->getTimezone()->getName());
		self::assertSame('2026-10-01', $range['periodFrom']);
		self::assertSame('2026-10-20', $range['periodTo']);
	}

	public function testDatelinePositiveOffsetToDateBecomesNextCivilDayInUtc(): void
	{
		$range = $this->svc->inclusiveCivilRange('2026-10-01', '2026-10-20', 'Pacific/Kiritimati');
		self::assertSame('2026-09-30 10:00:00', $range['from']->format('Y-m-d H:i:s'));
		self::assertSame('2026-10-20 10:00:00', $range['toExclusive']->format('Y-m-d H:i:s'));
		self::assertSame('2026-10-20', $range['periodTo']);
	}

	public function testEuropeBerlinRegressionRemainsCivilDstAware(): void
	{
		$range = $this->svc->inclusiveCivilRange('2026-10-01', '2026-11-20', 'Europe/Berlin');
		self::assertSame('2026-09-30 22:00:00', $range['from']->format('Y-m-d H:i:s'));
		self::assertSame('2026-11-20 23:00:00', $range['toExclusive']->format('Y-m-d H:i:s'));
		self::assertSame('2026-11-20', $range['periodTo']);
	}

	public function testMalformedAndInvertedRangesAreRejected(): void
	{
		foreach ([['2026-10-20', '2026-10-01'], ['not-a-date', '2026-10-01'], ['2026-02-30', '2026-10-01']] as [$from, $to]) {
			try {
				$this->svc->inclusiveCivilRange($from, $to, 'Europe/Berlin');
				self::fail("expected invalid range {$from}..{$to} to throw");
			} catch (ValidationException $e) {
				self::assertSame(['range' => 'invalid'], $e->fields);
			}
		}
	}
}
