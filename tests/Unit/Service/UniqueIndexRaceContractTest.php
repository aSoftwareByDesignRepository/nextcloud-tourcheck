<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Db\Checkpoint;
use OCA\TourCheck\Db\CheckpointMapper;
use OCA\TourCheck\Db\CheckpointTokenMapper;
use OCA\TourCheck\Db\ClientGrant;
use OCA\TourCheck\Db\ClientGrantMapper;
use OCA\TourCheck\Db\JournalEntry;
use OCA\TourCheck\Db\LiveLink;
use OCA\TourCheck\Db\LiveLinkMapper;
use OCA\TourCheck\Db\ManDownState;
use OCA\TourCheck\Db\ManDownStateMapper;
use OCA\TourCheck\Db\NotifMapper;
use OCA\TourCheck\Db\PositionConsent;
use OCA\TourCheck\Db\PositionConsentMapper;
use OCA\TourCheck\Db\PositionEventMapper;
use OCA\TourCheck\Db\ReportDeliveryMapper;
use OCA\TourCheck\Db\Round;
use OCA\TourCheck\Db\Site;
use OCA\TourCheck\Db\SiteMapper;
use OCA\TourCheck\Db\SiteMember;
use OCA\TourCheck\Db\SiteMemberMapper;
use OCA\TourCheck\Db\SiteTemplate;
use OCA\TourCheck\Db\SiteTemplateMapper;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\CheckpointService;
use OCA\TourCheck\Service\ClientPortalService;
use OCA\TourCheck\Service\GeofenceService;
use OCA\TourCheck\Service\LivePageService;
use OCA\TourCheck\Service\ManDownService;
use OCA\TourCheck\Service\NotificationService;
use OCA\TourCheck\Service\PlanService;
use OCA\TourCheck\Service\PositionService;
use OCA\TourCheck\Service\RateLimitService;
use OCA\TourCheck\Service\ReportService;
use OCA\TourCheck\Service\RoundService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\SiteMemberService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\TemplateService;
use OCA\TourCheck\Service\TokenAnomalyService;
use OCA\TourCheck\Service\TokenService;
use OCA\TourCheck\Support\UniqueConflict;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbalException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Focused race contracts for unique-index writes. Each test drives the
 * losing side of a concurrent insert and requires the domain-specific
 * convergence: adopt/update the natural-key winner, dedupe, or mint a new
 * random secret. A raw DB unique violation must never become a 500.
 */
final class UniqueIndexRaceContractTest extends TestCase
{
	private function uniqueViolation(): DbalException
	{
		$e = $this->createMock(DbalException::class);
		$e->method('getReason')->willReturn(DbalException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		return $e;
	}

	private function time(): ITimeFactory&MockObject
	{
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T12:00:00Z'));
		$time->method('getTime')->willReturn((new \DateTime('2026-12-15T12:00:00Z'))->getTimestamp());
		return $time;
	}

	public function testUniqueConflictDetectorWalksPreviousChain(): void
	{
		$wrapped = new \RuntimeException('driver wrapper', 0, $this->uniqueViolation());
		self::assertTrue(UniqueConflict::isUniqueConstraintViolation($wrapped));
		self::assertFalse(UniqueConflict::isUniqueConstraintViolation(new \RuntimeException('deadlock')));
	}

	public function testClientGrantInsertCollisionAdoptsWinner(): void
	{
		$grants = $this->createMock(ClientGrantMapper::class);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturn(true);
		$winner = new ClientGrant();
		$winner->setClientUid('client1');
		$winner->setSiteId(3);
		$winner->setRevokedAt(new \DateTime('2026-12-01T00:00:00Z'));
		$grants->method('find')->willReturnOnConsecutiveCalls(null, $winner);
		$grants->method('insert')->willThrowException($this->uniqueViolation());
		$grants->expects($this->once())->method('update')
			->willReturnCallback(static fn (ClientGrant $g) => $g);

		$svc = new ClientPortalService(
			$grants,
			$this->createMock(SiteMapper::class),
			$this->createMock(IUserSession::class),
			$groups,
			$this->createMock(AccessControlService::class),
			$this->time(),
			$this->createMock(IDBConnection::class),
			$this->createMock(ReportDeliveryMapper::class),
			$this->createMock(ReportService::class),
		);
		$svc->grant('client1', 3, 'admin1');
		self::assertNull($winner->getRevokedAt());
	}

	public function testPositionConsentInsertCollisionRegrantsWinner(): void
	{
		$consents = $this->createMock(PositionConsentMapper::class);
		$winner = new PositionConsent();
		$winner->setUid('w1');
		$winner->setSiteId(7);
		$winner->setRevokedAt(new \DateTime('2026-12-01T00:00:00Z'));
		$consents->method('findFor')->willReturnOnConsecutiveCalls(null, $winner);
		$consents->method('insert')->willThrowException($this->uniqueViolation());
		$consents->expects($this->once())->method('update')
			->willReturnCallback(static fn (PositionConsent $c) => $c);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getPositionRetentionHours')->willReturn(24);
		$svc = new PositionService(
			$this->createMock(PositionEventMapper::class),
			$consents,
			$this->createMock(GeofenceService::class),
			$this->createMock(RoundService::class),
			$this->createMock(SiteService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(RateLimitService::class),
			$settings,
			$this->time(),
			$this->createMock(IDBConnection::class),
		);
		$svc->grantConsent('w1', 7);
		self::assertNull($winner->getRevokedAt());
	}

	public function testSiteMemberInsertCollisionUpdatesWinningRoleRow(): void
	{
		$members = $this->createMock(SiteMemberMapper::class);
		$winner = new SiteMember();
		$winner->setSiteId(4);
		$winner->setUid('w1');
		$winner->setRole(Constants::ROLE_PLANNER);
		$members->method('roleFor')->willReturn(null);
		$members->method('insert')->willThrowException($this->uniqueViolation());
		$members->method('findFor')->willReturn($winner);
		$members->expects($this->once())->method('update')
			->willReturnCallback(static fn (SiteMember $m) => $m);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('boss');
		$acl->method('hasAppAccess')->willReturn(true);
		$chain = $this->createMock(ChainService::class);
		$chain->method('append')->willReturn(new JournalEntry());
		$svc = new SiteMemberService($members, $acl, $this->createMock(SiteService::class), $chain, $this->time());
		$m = $svc->setRole(4, 'w1', Constants::ROLE_WORKER);
		self::assertSame(Constants::ROLE_WORKER, $m->getRole());
	}

	public function testTemplateSeedCollisionUpdatesWinnerAndContinues(): void
	{
		$templates = $this->createMock(SiteTemplateMapper::class);
		$firstKey = TemplateService::seedData()[0]['tkey'];
		$winner = new SiteTemplate();
		$winner->setTkey($firstKey);
		$firstLookupDone = false;
		$templates->method('findByKey')->willReturnCallback(static function (string $key) use ($firstKey, $winner, &$firstLookupDone) {
			if ($key !== $firstKey) {
				return null;
			}
			if (!$firstLookupDone) {
				$firstLookupDone = true;
				return null;
			}
			return $winner;
		});
		$insertCalls = 0;
		$templates->method('insert')->willReturnCallback(function (SiteTemplate $t) use (&$insertCalls, $firstKey) {
			$insertCalls++;
			if ($t->getTkey() === $firstKey) {
				throw $this->uniqueViolation();
			}
			return $t;
		});
		$templates->expects($this->once())->method('update')
			->willReturnCallback(static fn (SiteTemplate $t) => $t);
		$svc = new TemplateService(
			$templates,
			$this->createMock(CheckpointService::class),
			$this->createMock(PlanService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(SiteService::class),
			$this->createMock(IDBConnection::class),
		);
		self::assertSame(count(TemplateService::seedData()), $svc->seed());
		self::assertSame(5, $insertCalls); // colliding first insert plus four remaining seed rows
	}

	public function testNotificationDedupeCollisionIsFalseWithoutFanout(): void
	{
		$notifs = $this->createMock(NotifMapper::class);
		$notifs->method('insert')->willThrowException($this->uniqueViolation());
		$manager = $this->createMock(INotificationManager::class);
		$manager->expects($this->never())->method('notify');
		$svc = new NotificationService($notifs, $manager, $this->createMock(AccessControlService::class), $this->time(), $this->createMock(LoggerInterface::class));
		self::assertFalse($svc->notifySite(3, 'race-key', 'subject', 'message', new Site()));
	}

	public function testTokenMintCollisionRetriesWithFreshSecret(): void
	{
		$tokens = $this->createMock(CheckpointTokenMapper::class);
		$hashes = [];
		$calls = 0;
		$tokens->method('insert')->willReturnCallback(function ($token) use (&$hashes, &$calls) {
			$calls++;
			$hashes[] = $token->getTokenHash();
			if ($calls === 1) {
				throw $this->uniqueViolation();
			}
			return $token;
		});
		$svc = new TokenService(
			$tokens,
			$this->createMock(CheckpointMapper::class),
			$this->time(),
			$this->createMock(TokenAnomalyService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(IDBConnection::class),
		);
		$checkpoint = new Checkpoint();
		$checkpoint->setId(11);
		$raw = $svc->issue($checkpoint, 'qr');
		self::assertStringStartsWith('tck_', $raw);
		self::assertSame(2, $calls);
		self::assertNotSame($hashes[0], $hashes[1]);
	}

	public function testLiveLinkMintCollisionRetriesWithFreshSecret(): void
	{
		$links = $this->createMock(LiveLinkMapper::class);
		$hashes = [];
		$calls = 0;
		$links->method('insert')->willReturnCallback(function (LiveLink $link) use (&$hashes, &$calls) {
			$calls++;
			$hashes[] = $link->getTokenHash();
			if ($calls === 1) {
				throw $this->uniqueViolation();
			}
			return $link;
		});
		$svc = new LivePageService(
			$links,
			$this->createMock(RoundService::class),
			$this->createMock(SiteService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(\OCA\TourCheck\Db\IncidentMapper::class),
			$this->time(),
		);
		[$link, $raw] = $svc->create(3, 'lobby', null);
		self::assertNotSame('', $raw);
		self::assertSame(2, $calls);
		self::assertNotSame($hashes[0], $hashes[1]);
	}

	public function testManDownHeartbeatInsertCollisionConvergesToWinner(): void
	{
		$states = $this->createMock(ManDownStateMapper::class);
		$winner = new ManDownState();
		$winner->setPhase('watching');
		$states->method('findForWorker')->willReturnOnConsecutiveCalls(null, $winner);
		$states->method('insert')->willThrowException($this->uniqueViolation());
		$round = new Round();
		$round->setId(9);
		$round->setSiteId(3);
		$round->setStatus('active');
		$round->setStartedBy('w1');
		$rounds = $this->createMock(RoundService::class);
		$rounds->method('findById')->willReturn($round);
		$site = new Site();
		$site->setId(3);
		$site->setMandownMin(10);
		$site->setMandownPreS(60);
		$sites = $this->createMock(SiteService::class);
		$sites->method('findById')->willReturn($site);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('siteRole')->willReturn(Constants::ROLE_WORKER);
		$svc = new ManDownService(
			$states,
			$this->createMock(\OCA\TourCheck\Service\AlertService::class),
			$rounds,
			$sites,
			$acl,
			$this->time(),
			$this->createMock(IDBConnection::class),
		);
		$svc->heartbeat(9, 'w1');
		self::assertSame('watching', $winner->getPhase());
	}
}
