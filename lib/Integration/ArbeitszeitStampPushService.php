<?php

declare(strict_types=1);

namespace OCA\TourCheck\Integration;

use OCA\ArbeitszeitCheck\Public\ExternalStampDraftFacade;
use OCA\TourCheck\Db\CheckEvent;
use OCA\TourCheck\Service\PushOutboxService;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;

/**
 * F16: TourCheck → ArbeitszeitCheck first-scan stamp proposal.
 *
 * Fail-closed by construction: AZC absent/disabled, facade missing/too
 * old, or any error → the push is staged in the durable outbox and logged,
 * never an error surfaced to the scan path. The evidence row is already
 * committed before this is called (FM-05: commit-first, post-commit push).
 * Idempotent on the 'round:{id}:start' sourceRef — owner-side dedupe in
 * AZC and outbox unique (src_app,src_ref) converge replays.
 *
 * Data minimization: only actor uid + timestamp + a stable source ref
 * cross the seam — no site, checkpoint, or client metadata.
 */
class ArbeitszeitStampPushService
{
	private const AZC_APP_ID = 'arbeitszeitcheck';
	private const SOURCE_APP = 'tourcheck';

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly PushOutboxService $outbox,
	) {
	}

	public function isAvailable(): bool
	{
		try {
			return $this->appManager->isEnabledForUser(self::AZC_APP_ID)
				&& class_exists(ExternalStampDraftFacade::class)
				&& ExternalStampDraftFacade::FACADE_VERSION >= 1;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Propose a pending stamp for the round's first evidence. Never throws —
	 * the evidence transaction already committed and must not be affected.
	 *
	 * @return bool true when AZC accepted (or deduped) the proposal
	 */
	public function proposeFirstScan(CheckEvent $event): bool
	{
		$actorUid = (string)($event->getActorUid() ?? '');
		$roundId = (int)($event->getRoundId() ?? 0);
		if ($actorUid === '' || $roundId <= 0) {
			return false;
		}
		// The scan's own timestamp is the evidence claim; server_received_at
		// is the fallback for scans without a client_ts.
		$ts = $event->getClientTs() ?? $event->getServerReceivedAt();
		$payload = [
			'actorUid' => $actorUid,
			'startTs' => (int)$ts->format('U'),
			'endTs' => null,
			'sourceApp' => self::SOURCE_APP,
			'sourceRef' => 'round:' . $roundId . ':start',
		];
		try {
			return $this->outbox->stageAndPush($payload) === 'ok';
		} catch (\Throwable $e) {
			$this->logger->info('tourcheck → arbeitszeitcheck stamp proposal failed', ['exception' => $e->getMessage()]);
			return false;
		}
	}
}
