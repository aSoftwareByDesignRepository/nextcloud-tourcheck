<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Repair;

use OCA\TourCheck\Repair\EnsureCronJobs;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class EnsureCronJobsTest extends TestCase
{
	public function testRegistersOnlyMissingJobs(): void
	{
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('has')->willReturnCallback(
			static fn (string $job, $argument): bool => $job === 'OCA\\TourCheck\\Cron\\WebhookDeliveryJob'
		);
		$jobs->expects(self::exactly(10))->method('add');
		$out = $this->createMock(IOutput::class);
		$out->expects(self::exactly(10))->method('info');

		(new EnsureCronJobs($jobs))->run($out);
	}

	public function testIdempotentWhenAllJobsExist(): void
	{
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('has')->willReturn(true);
		$jobs->expects(self::never())->method('add');
		$out = $this->createMock(IOutput::class);
		$out->expects(self::never())->method('info');

		(new EnsureCronJobs($jobs))->run($out);
	}
}
