<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\CheckEventMapper;
use OCA\TourCheck\Db\Checkpoint;
use OCA\TourCheck\Db\CheckpointToken;
use OCA\TourCheck\Db\PositionConsentMapper;
use OCA\TourCheck\Db\PositionEventMapper;
use OCA\TourCheck\Db\Round;
use OCA\TourCheck\Db\RoundCheckpointMapper;
use OCA\TourCheck\Db\RoundMapper;
use OCA\TourCheck\Db\Site;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\CheckpointService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\GeofenceService;
use OCA\TourCheck\Service\PositionService;
use OCA\TourCheck\Service\RateLimitService;
use OCA\TourCheck\Service\RoundService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\TokenService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class RoundCaptureWireHarness
{
	use ApiJsonTrait {
		fromThrowable as public;
	}

	private ?IL10N $l10n;

	public function __construct(?IL10N $l10n)
	{
		$this->l10n = $l10n;
	}

	protected function apiL10n(): ?IL10N
	{
		return $this->l10n;
	}
}

/**
 * Round/capture service failures are canonical msgids. The API boundary —
 * not the service constructor graph — translates them for the request locale.
 */
final class RoundCaptureValidationWireL10nTest extends TestCase
{
	private function eventService(CheckEventMapper&MockObject $events, TokenService&MockObject $tokens): EventService
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getLateSyncDays')->willReturn(7);
		return new EventService(
			$events,
			$tokens,
			$this->createMock(RoundService::class),
			$this->createMock(ChainService::class),
			$settings,
			$this->createMock(AccessControlService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testEventServiceValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$events = $this->createMock(CheckEventMapper::class);
		$tokens = $this->createMock(TokenService::class);
		$events->method('findByClientEventId')->willReturn(null);
		$cp = new Checkpoint();
		$cp->setId(55);
		$cp->setSiteId(7);
		$token = new CheckpointToken();
		$token->setKind('qr');
		$tokens->method('resolve')->willReturn([$cp, $token]);

		try {
			$this->eventService($events, $tokens)->ingest([
				'token' => 'tok_qr',
				'client_event_id' => 'ce_l10n_method',
				'method' => 'carrier_pigeon',
			]);
			self::fail('expected capture-method validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Unknown capture method.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Unknown capture method.');
		self::assertNotSame('Unknown capture method.', $expected);

		$d = (new RoundCaptureWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('invalid', $d['fields']['method']);
	}

	public function testRoundServiceDomainExceptionIsLocalizedAtWireBoundary(): void
	{
		$rounds = $this->createMock(RoundMapper::class);
		$roundCps = $this->createMock(RoundCheckpointMapper::class);
		$round = new Round();
		$round->setId(3);
		$round->setSiteId(7);
		$round->setStatus(Constants::ROUND_ACTIVE);
		$rounds->method('find')->willReturn($round);
		$roundCps->method('findForRoundAndCheckpoint')->willReturn(null);
		$svc = new RoundService(
			$rounds,
			$roundCps,
			$this->createMock(CheckEventMapper::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(ChainService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(CheckpointService::class),
		);

		try {
			$svc->attach(7, 55, new \DateTimeImmutable('2026-12-15T00:00:00Z'), 3);
			self::fail('expected missing round-checkpoint domain failure');
		} catch (DomainException $e) {
			self::assertSame('This checkpoint is not part of the round.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('This checkpoint is not part of the round.');
		self::assertNotSame('This checkpoint is not part of the round.', $expected);

		$r = (new RoundCaptureWireHarness($l10n))->fromThrowable($e);
		$d = $r->getData();
		self::assertSame(422, $r->getStatus());
		self::assertSame('no_checkpoint', $d['error']);
		self::assertSame($expected, $d['message']);
	}

	public function testPositionServiceValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$rounds = $this->createMock(RoundService::class);
		$sites = $this->createMock(SiteService::class);
		$round = new Round();
		$round->setId(42);
		$round->setSiteId(7);
		$round->setStatus(Constants::ROUND_SCHEDULED);
		$rounds->method('findById')->willReturn($round);
		$site = new Site();
		$site->setId(7);
		$site->setLivePosition(1);
		$sites->method('findById')->willReturn($site);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanViewSite')->willReturn('worker1');
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getPositionRetentionHours')->willReturn(24);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T00:00:00Z'));
		$time->method('getTime')->willReturn((new \DateTime('2026-12-15T00:00:00Z'))->getTimestamp());
		$svc = new PositionService(
			$this->createMock(PositionEventMapper::class),
			$this->createMock(PositionConsentMapper::class),
			$this->createMock(GeofenceService::class),
			$rounds,
			$sites,
			$acl,
			$this->createMock(RateLimitService::class),
			$settings,
			$time,
			$this->createMock(IDBConnection::class),
		);

		try {
			$svc->ingest(42, 'worker1', 52.5, 13.4, null, null);
			self::fail('expected inactive-round position validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Positions only during an active round.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Positions only during an active round.');
		self::assertNotSame('Positions only during an active round.', $expected);

		$d = (new RoundCaptureWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('not_active', $d['fields']['round']);
	}
}
