<?php

declare(strict_types=1);

namespace OCA\TourCheck\Service;

use OCA\TourCheck\Db\PushOutbox;
use OCA\TourCheck\Db\PushOutboxMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * FM-05 outbox for TourCheck cross-app writes (F16 stamp proposal).
 * Commit-first: caller commits business fact, then stages+pushes. Drain retries.
 */
class PushOutboxService
{
	private const FACADE = 'OCA\ArbeitszeitCheck\Public\ExternalStampDraftFacade';
	private const MAX_ATTEMPTS = 20;

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly PushOutboxMapper $outbox,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	public function facadeAvailable(): bool
	{
		try {
			return $this->appManager->isEnabledForUser('arbeitszeitcheck')
				&& class_exists(self::FACADE)
				&& defined(self::FACADE . '::FACADE_VERSION')
				&& ((int)constant(self::FACADE . '::FACADE_VERSION')) >= 1;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Stage one push and attempt once. Source fact must already be committed.
	 *
	 * @param array{actorUid:string,startTs:int,endTs:?int,sourceApp:string,sourceRef:string} $payload
	 */
	public function stageAndPush(array $payload): string
	{
		$srcApp = (string)($payload['sourceApp'] ?? 'tourcheck');
		$srcRef = (string)($payload['sourceRef'] ?? '');
		$now = $this->timeFactory->getTime();
		try {
			$row = $this->outbox->insertPending($srcApp, $srcRef, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now);
		} catch (\Throwable $e) {
			$this->logger->warning('tourcheck push outbox staging failed', ['exception' => $e->getMessage(), 'srcRef' => $srcRef]);
			return 'failed';
		}
		if ($row->getStatus() === PushOutbox::STATUS_DONE) {
			return 'ok';
		}
		return $this->pushRow($row);
	}

	public function pushRow(PushOutbox $row): string
	{
		$now = $this->timeFactory->getTime();
		if (!$this->outbox->claimForDrain($row, $now)) {
			// Lost race or already handled; refresh status (FM-05 AC-2).
			$fresh = $this->outbox->findBySrc($row->getSrcApp(), $row->getSrcRef());
			return $fresh?->getStatus() === PushOutbox::STATUS_DONE ? 'ok' : 'skipped';
		}
		$row->setStatus(PushOutbox::STATUS_PROCESSING);
		if (!$this->facadeAvailable()) {
			$this->outbox->markFailed($row, 'sibling_unavailable', $now, $row->getAttempts() + 1 >= self::MAX_ATTEMPTS);
			return 'failed';
		}
		$payload = json_decode($row->getPayloadJson(), true);
		if (!is_array($payload)) {
			$this->outbox->markFailed($row, 'validation_failed', $now, true);
			return 'failed';
		}
		try {
			$facade = \OCP\Server::get(self::FACADE);
			$result = $facade->propose(
				(string)($payload['actorUid'] ?? ''),
				(int)($payload['startTs'] ?? 0),
				isset($payload['endTs']) ? (int)$payload['endTs'] : null,
				(string)($payload['sourceApp'] ?? 'tourcheck'),
				(string)($payload['sourceRef'] ?? $row->getSrcRef()),
			);
		} catch (\Throwable $e) {
			$this->logger->warning('tourcheck push outbox call failed', ['exception' => $e->getMessage(), 'srcRef' => $row->getSrcRef()]);
			$this->outbox->markFailed($row, 'sibling_unavailable', $now, $row->getAttempts() + 1 >= self::MAX_ATTEMPTS);
			return 'failed';
		}
		if ($result === null || $result === false) {
			$this->outbox->markFailed($row, 'validation_failed', $now, $row->getAttempts() + 1 >= self::MAX_ATTEMPTS);
			return 'failed';
		}
		$this->outbox->markDone($row, $now);
		return 'ok';
	}

	/**
	 * Manual retry (FM-02 AC-3): enqueue-only flip failed → pending. The
	 * next drain tick attempts the push; never pushes inline, so a down
	 * sibling cannot be hammered by clicking.
	 */
	public function retryFailed(string $srcApp, string $srcRef): bool
	{
		if ($srcApp === '' || $srcRef === '') {
			return false;
		}
		return $this->outbox->requeueFailed($srcApp, $srcRef, $this->timeFactory->getTime());
	}

	/** Retry-all variant for the aggregate FM-02 banner (enqueue-only). */
	public function retryAllFailed(string $srcApp = 'tourcheck'): int
	{
		if ($srcApp === '') {
			return 0;
		}
		return $this->outbox->requeueAllFailed($srcApp, $this->timeFactory->getTime());
	}

	public function drain(int $limit = 100): int
	{
		$done = 0;
		foreach ($this->outbox->findRetryable($limit) as $row) {
			if ($row->getAttempts() >= self::MAX_ATTEMPTS) {
				$this->outbox->markFailed($row, (string)($row->getLastError() ?? 'sibling_unavailable'), $this->timeFactory->getTime(), true);
				continue;
			}
			if ($this->pushRow($row) === 'ok') {
				$done++;
			}
		}
		return $done;
	}
}
