<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\CheckpointMapper;
use OCA\TourCheck\Db\KeyLogMapper;
use OCA\TourCheck\Db\StationMapper;
use OCA\TourCheck\Db\StationMemberMapper;
use OCA\TourCheck\Db\TckKeyMapper;
use OCA\TourCheck\Db\TourPlanMapper;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\CheckpointService;
use OCA\TourCheck\Service\KeyService;
use OCA\TourCheck\Service\PlanService;
use OCA\TourCheck\Service\SchedulingService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\TokenService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use Test\TestCase;

/** Minimal trait harness: serialization is what this contract pins. */
final class SetupWireHarness
{
	use ApiJsonTrait {
		fromThrowable as public;
	}

	public ?IRequest $request = null;
	private ?IL10N $l10n = null;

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
 * Service-layer validation messages are canonical msgids. The API boundary —
 * not the service constructor graph — translates them for the request locale.
 */
final class SetupValidationWireL10nTest extends TestCase
{
	private function planService(): PlanService
	{
		return new PlanService(
			$this->createMock(TourPlanMapper::class),
			$this->createMock(CheckpointService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(SiteService::class),
			$this->createMock(ChainService::class),
			$this->createMock(SchedulingService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
		);
	}

	private function checkpointService(): CheckpointService
	{
		return new CheckpointService(
			$this->createMock(CheckpointMapper::class),
			$this->createMock(TokenService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(SiteService::class),
			$this->createMock(ChainService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
		);
	}

	private function keyService(AccessControlService $acl): KeyService
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T00:00:00Z'));
		return new KeyService(
			$this->createMock(TckKeyMapper::class),
			$this->createMock(KeyLogMapper::class),
			$this->createMock(StationMemberMapper::class),
			$this->createMock(StationMapper::class),
			$this->createMock(SiteService::class),
			$acl,
			$this->createMock(ChainService::class),
			$this->createMock(IUserManager::class),
			$time,
			$this->createMock(IDBConnection::class),
		);
	}

	public function testPlanServiceValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->planService()->validateRecurrence(['type' => 'daily', 'time' => '25:00', 'duration_min' => 60]);
			self::fail('expected recurrence validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Time must be HH:MM.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Time must be HH:MM.');
		self::assertNotSame('Time must be HH:MM.', $expected);

		$d = (new SetupWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('invalid', $d['fields']['time']);
	}

	public function testCheckpointServiceValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->checkpointService()->validateProfile(['items' => [['key' => 'bad key', 'label' => 'Reading']]]);
			self::fail('expected profile validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Invalid item key.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Invalid item key.');
		self::assertNotSame('Invalid item key.', $expected);

		$d = (new SetupWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertSame($expected, $d['message']);
		self::assertSame('invalid', $d['fields']['profile']);
	}

	public function testKeyServiceValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('anna');
		try {
			$this->keyService($acl)->create(7, '   ');
			self::fail('expected key-label validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Key label is required.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Key label is required.');
		self::assertNotSame('Key label is required.', $expected);

		$d = (new SetupWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertSame($expected, $d['message']);
		self::assertSame('required', $d['fields']['label']);
	}

	public function testDomainExceptionWireBranchAlsoTranslatesSliceMsgid(): void
	{
		/* The three setup services themselves use ValidationException for these
		   user-correctable failures; no DomainException throw exists in their code.
		   Pin the neighboring domain-error serialization branch with the same
		   canonical catalog msgid so both failure envelopes stay covered. */
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('This key is already taken.');
		self::assertNotSame('This key is already taken.', $expected);

		$e = new DomainException('key_busy', 'This key is already taken.', 409);
		$r = (new SetupWireHarness($l10n))->fromThrowable($e);
		$d = $r->getData();
		self::assertSame(409, $r->getStatus());
		self::assertSame('key_busy', $d['error']);
		self::assertSame($expected, $d['message']);
	}
}
