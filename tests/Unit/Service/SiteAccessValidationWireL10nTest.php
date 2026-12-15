<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\CheckpointMapper;
use OCA\TourCheck\Db\ClientGrantMapper;
use OCA\TourCheck\Db\ReportDeliveryMapper;
use OCA\TourCheck\Db\Site;
use OCA\TourCheck\Db\SiteMapper;
use OCA\TourCheck\Db\SiteMemberMapper;
use OCA\TourCheck\Db\Station;
use OCA\TourCheck\Db\StationMapper;
use OCA\TourCheck\Db\StationMemberMapper;
use OCA\TourCheck\Exception\ConflictException;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\ClientPortalService;
use OCA\TourCheck\Service\LicenseService;
use OCA\TourCheck\Service\ReportService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\SiteMemberService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\StationService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Token\IProvider;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class SiteAccessWireHarness
{
	use ApiJsonTrait {
		fromThrowable as public;
	}

	public function __construct(private readonly ?IL10N $l10n)
	{
	}

	protected function apiL10n(): ?IL10N
	{
		return $this->l10n;
	}
}

/**
 * Site/access service failures are canonical msgids. The API boundary — not
 * the service constructor graph — translates them for the request locale.
 */
final class SiteAccessValidationWireL10nTest extends TestCase
{
	/** @return array{0: array<string,mixed>, 1: string} */
	private function wireDataInGerman(\Throwable $e, string $english): array
	{
		self::assertSame($english, $e->getMessage());
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t($english);
		self::assertNotSame($english, $expected);

		$d = (new SiteAccessWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame($expected, $d['message']);
		return [$d, $expected];
	}

	private function siteService(AccessControlService $acl): SiteService
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T00:00:00Z'));
		return new SiteService(
			$this->createMock(SiteMapper::class),
			$this->createMock(SiteMemberMapper::class),
			$this->createMock(StationMapper::class),
			$acl,
			$this->createMock(ChainService::class),
			$time,
			$this->createMock(IDBConnection::class),
			$this->createMock(ILockingProvider::class),
		);
	}

	private function stationService(StationMapper $stations, StationMemberMapper $members, ?\DateTimeInterface $now = null): StationService
	{
		$now ??= new \DateTime('2026-12-15T00:00:00Z');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn () => clone $now);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getPinLength')->willReturn(6);
		$settings->method('getPinLockoutAttempts')->willReturn(5);
		$settings->method('getPinLockoutMinutes')->willReturn(15);
		$settings->method('getChainSecret')->willReturn('pepper');
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('manager1');
		return new StationService(
			$stations,
			$members,
			$this->createMock(CheckpointMapper::class),
			$acl,
			$this->createMock(SiteService::class),
			$this->createMock(ChainService::class),
			$settings,
			$time,
			$this->createMock(IDBConnection::class),
			$this->createMock(LicenseService::class),
			$this->createMock(ILockingProvider::class),
		);
	}

	public function testClientPortalNonClientValidationIsLocalizedAtWireBoundary(): void
	{
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->with('staff1', Constants::GROUP_CLIENT)->willReturn(false);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('planner1');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T00:00:00Z'));
		$svc = new ClientPortalService(
			$this->createMock(ClientGrantMapper::class),
			$this->createMock(SiteMapper::class),
			$this->createMock(IUserSession::class),
			$groups,
			$acl,
			$time,
			$this->createMock(IDBConnection::class),
			$this->createMock(ReportDeliveryMapper::class),
			$this->createMock(ReportService::class),
		);

		try {
			$svc->grant('staff1', 7, 'planner1');
			self::fail('expected non-client grant validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'User is not in the client group.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['client_uid']);
		}
	}

	public function testSiteNameValidationIsLocalizedAtWireBoundary(): void
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertAppAccess')->willReturn('planner1');
		$acl->method('canPlan')->with('planner1')->willReturn(true);

		try {
			$this->siteService($acl)->create('   ', null, null);
			self::fail('expected blank site-name validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Site name is required.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('required', $d['fields']['name']);
		}
	}

	public function testSiteRevisionConflictIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->siteService($this->createMock(AccessControlService::class))->assertRevision(2, 1);
			self::fail('expected stale revision conflict to fail');
		} catch (ConflictException $e) {
			[$d] = $this->wireDataInGerman($e, 'The record changed. Reload and retry.');
			self::assertSame(Constants::ERR_CONFLICT_STALE, $d['error']);
		}
	}

	public function testSiteMemberUnknownRoleValidationIsLocalizedAtWireBoundary(): void
	{
		$site = new Site();
		$site->setId(7);
		$site->setActive(1);
		$sites = $this->createMock(SiteService::class);
		$sites->method('getVisible')->with(7)->willReturn($site);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('planner1');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T00:00:00Z'));
		$svc = new SiteMemberService(
			$this->createMock(SiteMemberMapper::class),
			$acl,
			$sites,
			$this->createMock(ChainService::class),
			$time,
		);

		try {
			$svc->setRole(7, 'worker1', 'owner');
			self::fail('expected unknown-role validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Unknown role.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['role']);
		}
	}

	public function testUnknownUserValidationIsLocalizedAtWireBoundary(): void
	{
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->with('ghost')->willReturn(false);
		$acl = new AccessControlService(
			$this->createMock(IUserSession::class),
			$users,
			$this->createMock(IGroupManager::class),
			$this->createMock(IRequest::class),
			$this->createMock(IProvider::class),
			$this->createMock(SiteMapper::class),
			$this->createMock(SiteMemberMapper::class),
			$this->createMock(SettingsService::class),
		);

		try {
			$acl->assertValidUid('ghost');
			self::fail('expected ghost-user validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Unknown user.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('unknown', $d['fields']['uid']);
		}
	}

	public function testStationPinValidationIsLocalizedAtWireBoundary(): void
	{
		$station = new Station();
		$station->setId(11);
		$station->setSiteId(7);
		$stations = $this->createMock(StationMapper::class);
		$stations->method('find')->with(11)->willReturn($station);
		$svc = $this->stationService($stations, $this->createMock(StationMemberMapper::class));

		try {
			$svc->upsertMember(11, null, 'Worker One', '123');
			self::fail('expected invalid-pin validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Enter a PIN with the required number of digits.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['pin']);
		}
	}

	public function testStationPinLockoutDomainErrorIsLocalizedAtWireBoundary(): void
	{
		$now = new \DateTime('2026-12-15T00:00:00Z');
		$station = new Station();
		$station->setId(11);
		$station->setSiteId(7);
		$station->setLockoutUntil((clone $now)->modify('+5 minutes'));
		$svc = $this->stationService(
			$this->createMock(StationMapper::class),
			$this->createMock(StationMemberMapper::class),
			$now,
		);

		try {
			$svc->verifyMemberPin($station, 5, '123456');
			self::fail('expected station PIN lockout to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'Locked. Try again later.');
			self::assertSame('pin_locked', $d['error']);
		}
	}
}
