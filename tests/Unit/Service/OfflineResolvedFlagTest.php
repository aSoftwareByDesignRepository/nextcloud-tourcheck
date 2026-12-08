<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Db\CheckEvent;
use OCA\TourCheck\Db\CheckEventMapper;
use OCA\TourCheck\Db\Checkpoint;
use OCA\TourCheck\Db\CheckpointToken;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\RoundService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\TokenService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Offline-checklist provenance flag (mobile spec offline-checklist-capture
 * FM-02): `offline_resolved` is guard-supplied advisory metadata — stored
 * verbatim for reviewers, but it must never gate grading, validation, or the
 * replay-mismatch contract (a malicious guard can strip or set it freely).
 */
final class OfflineResolvedFlagTest extends TestCase
{
	private CheckEventMapper&MockObject $events;
	private TokenService&MockObject $tokens;
	private RoundService&MockObject $rounds;
	private ChainService&MockObject $chain;
	private AccessControlService&MockObject $acl;
	private EventService $svc;
	private \DateTime $now;

	protected function setUp(): void
	{
		parent::setUp();
		$this->now = new \DateTime('2026-10-20T12:00:00Z');
		$this->events = $this->createMock(CheckEventMapper::class);
		$this->tokens = $this->createMock(TokenService::class);
		$this->rounds = $this->createMock(RoundService::class);
		$this->chain = $this->createMock(ChainService::class);
		$this->acl = $this->createMock(AccessControlService::class);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getLateSyncDays')->willReturn(7);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(fn () => clone $this->now);
		$db = $this->createMock(IDBConnection::class);

		$this->svc = new EventService(
			$this->events,
			$this->tokens,
			$this->rounds,
			$this->chain,
			$settings,
			$this->acl,
			$time,
			$db,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function checkpoint(): Checkpoint
	{
		$cp = new Checkpoint();
		$cp->setId(55);
		$cp->setSiteId(7);
		return $cp;
	}

	private function happyPath(): void
	{
		$this->events->method('findByClientEventId')->willReturn(null);
		$token = new CheckpointToken();
		$token->setKind('qr');
		$this->tokens->method('resolve')->willReturn([$this->checkpoint(), $token]);
		$this->acl->method('assertCanViewSite')->willReturn('worker1');
		$this->rounds->method('attach')->willReturn([null, null]);
		$this->events->method('insert')->willReturnCallback(static fn (CheckEvent $e) => $e);
	}

	private function input(array $over = []): array
	{
		return array_merge([
			'token' => 'tck_dummy',
			'client_event_id' => 'ce_flag1',
			'client_ts' => '2026-10-20T11:00:00+00:00',
			'method' => 'auto',
			'method_claim' => 'scan_qr',
			'actor_uid' => 'worker1',
		], $over);
	}

	public function testFlagStoredVerbatim(): void
	{
		$this->happyPath();
		$inserted = null;
		$this->events->expects($this->once())->method('insert')
			->willReturnCallback(static function (CheckEvent $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});

		$r = $this->svc->ingest($this->input(['offline_resolved' => true]));

		self::assertFalse($r['replayed']);
		self::assertSame(1, (int)$inserted->getOfflineResolved());
		self::assertSame(1, $r['event']->jsonSerialize()['offlineResolved']);
	}

	public function testFlagAbsentDefaultsToZero(): void
	{
		$this->happyPath();
		$r = $this->svc->ingest($this->input());
		self::assertSame(0, (int)$r['event']->getOfflineResolved());
	}

	public function testFlagDoesNotAffectReplayComparison(): void
	{
		// Flag flips are not evidence divergence — replaying with a different
		// self-report must NOT journal a replay_mismatch.
		$stored = new CheckEvent();
		$stored->setId(42);
		$stored->setSiteId(7);
		$stored->setCheckpointId(55);
		$stored->setClientEventId('ce_flag1');
		$stored->setActorUid('worker1');
		$stored->setMethod('scan_qr');
		$stored->setClientTs(new \DateTime('2026-10-20T11:00:00+00:00'));
		$stored->setOfflineResolved(0);
		$this->events->method('findByClientEventId')->willReturn($stored);
		$this->acl->method('assertCanViewSite')->willReturn('worker1');
		$this->chain->expects($this->never())->method('append');

		$r = $this->svc->ingest($this->input(['offline_resolved' => true]));
		self::assertTrue($r['replayed']);
		self::assertFalse($r['mismatch']);
	}

	public function testFlagNeverGradesValidationAway(): void
	{
		// A claimed offline resolution must not rescue an invalid event:
		// the same validation failure fires with or without the flag.
		$this->events->method('findByClientEventId')->willReturn(null);
		$this->expectException(ValidationException::class);
		$this->svc->ingest($this->input(['client_event_id' => 'bad id!', 'offline_resolved' => true]));
	}

	public function testClientTsWithFractionalSecondsAccepted(): void
	{
		// JS Date#toISOString() emits millis ('…T19:00:30.123Z') — a strict
		// ATOM-only parse rejected every real companion event. Regression:
		// live E2E showed queued events dropped as terminal rejects.
		$this->happyPath();
		$inserted = null;
		$this->events->expects($this->once())->method('insert')
			->willReturnCallback(static function (CheckEvent $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});

		$r = $this->svc->ingest($this->input(['client_ts' => '2026-10-20T11:00:00.123Z']));

		self::assertFalse($r['replayed']);
		self::assertSame('2026-10-20 11:00:00', $inserted->getClientTs()?->format('Y-m-d H:i:s'));
	}

	public function testClientTsStillRejectsGarbage(): void
	{
		$this->happyPath();
		$this->expectException(ValidationException::class);
		$this->svc->ingest($this->input(['client_ts' => 'yesterday-ish']));
	}
}
