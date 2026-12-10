<?php

declare(strict_types=1);

namespace OCA\TourCheck\Cron;

use OCA\TourCheck\Service\PushOutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * FM-05: drain durable outbox rows (F16 stamp proposals). Idempotent.
 */
class PushOutboxRetryJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly PushOutboxService $pushes,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		$this->pushes->drain();
	}
}
