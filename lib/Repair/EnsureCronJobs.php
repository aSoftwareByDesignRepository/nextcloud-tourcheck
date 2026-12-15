<?php

declare(strict_types=1);

namespace OCA\TourCheck\Repair;

use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Background-job registration is install-time state in Nextcloud. Instances
 * installed before a job was added to info.xml never receive that row by a
 * plain app update, so make registration idempotently part of install and
 * post-migration repair.
 *
 * Job class names are inlined: repair steps run while the previous release's
 * classes may already be loaded, so this class must not depend on constants
 * introduced by the current release.
 */
class EnsureCronJobs implements IRepairStep
{
	private const JOBS = [
		'OCA\\TourCheck\\Cron\\GenerateOccurrencesJob',
		'OCA\\TourCheck\\Cron\\MissedDetectionJob',
		'OCA\\TourCheck\\Cron\\AnchorSenderJob',
		'OCA\\TourCheck\\Cron\\ReportScheduleJob',
		'OCA\\TourCheck\\Cron\\RetentionPurgeJob',
		'OCA\\TourCheck\\Cron\\PositionPurgeJob',
		'OCA\\TourCheck\\Cron\\EscalationSweepJob',
		'OCA\\TourCheck\\Cron\\ManDownSweepJob',
		'OCA\\TourCheck\\Cron\\WebhookDeliveryJob',
		'OCA\\TourCheck\\Cron\\PushOutboxRetryJob',
		'OCA\\TourCheck\\Cron\\ImportantDigestJob',
	];

	public function __construct(
		private readonly IJobList $jobList,
	) {
	}

	public function getName(): string
	{
		return 'Ensure TourCheck background jobs are registered';
	}

	public function run(IOutput $output): void
	{
		foreach (self::JOBS as $job) {
			if (!$this->jobList->has($job, null)) {
				$this->jobList->add($job);
				$output->info('Registered background job ' . $job);
			}
		}
	}
}
