<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\CheckEventMapper;
use OCA\TourCheck\Db\Checkpoint;
use OCA\TourCheck\Db\CheckpointMapper;
use OCA\TourCheck\Db\CheckpointToken;
use OCA\TourCheck\Db\CheckpointTokenMapper;
use OCA\TourCheck\Db\IncidentMapper;
use OCA\TourCheck\Db\JournalEntryMapper;
use OCA\TourCheck\Db\LiveLinkMapper;
use OCA\TourCheck\Db\Logbook;
use OCA\TourCheck\Db\LogbookMapper;
use OCA\TourCheck\Db\WebhookDeliveryMapper;
use OCA\TourCheck\Db\WebhookMapper;
use OCA\TourCheck\Exception\ConflictException;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\AttestationService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\CheckpointService;
use OCA\TourCheck\Service\DriveSegmentService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\LivePageService;
use OCA\TourCheck\Service\LogbookService;
use OCA\TourCheck\Service\RoundService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\TokenAnomalyService;
use OCA\TourCheck\Service\TokenService;
use OCA\TourCheck\Service\WebhookService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class FinalResidualServicesWireHarness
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
 * The final service-validation slice: canonical msgids stay stable inside
 * the domain services and are translated exactly once at the API boundary.
 * The duplicate chain-busy and validation-failed occurrences intentionally
 * share one catalog msgid each.
 */
final class FinalResidualServicesWireL10nTest extends TestCase
{
	/** @return array{0: array<string,mixed>, 1: string} */
	private function wireDataInGerman(\Throwable $e, string $english): array
	{
		self::assertSame($english, $e->getMessage());
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t($english);
		self::assertNotSame($english, $expected);

		$d = (new FinalResidualServicesWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame($expected, $d['message']);
		return [$d, $expected];
	}

	private function accessControl(string $uid = 'supervisor1'): AccessControlService&MockObject
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn($uid);
		$acl->method('assertCanSuperviseSite')->willReturn($uid);
		$acl->method('assertCanViewSite')->willReturn($uid);
		$acl->method('assertAppAdmin')->willReturn($uid);
		return $acl;
	}

	private function tokenService(): TokenService
	{
		return new TokenService(
			$this->createMock(CheckpointTokenMapper::class),
			$this->createMock(CheckpointMapper::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(TokenAnomalyService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(IDBConnection::class),
		);
	}

	private function chainService(?JournalEntryMapper $journal = null, ?ILockingProvider $locking = null): ChainService
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('siteChainSeed')->willReturn(str_repeat('aa', 32));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-15T10:30:00Z'));
		return new ChainService(
			$journal ?? $this->createMock(JournalEntryMapper::class),
			$this->createMock(CheckEventMapper::class),
			$settings,
			$locking ?? $this->createMock(ILockingProvider::class),
			$this->createMock(IDBConnection::class),
			$time,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function logbookService(?LogbookMapper $logbook = null): LogbookService
	{
		return new LogbookService(
			$logbook ?? $this->createMock(LogbookMapper::class),
			$this->accessControl('worker1'),
			$this->createMock(EventService::class),
			$this->createMock(ITimeFactory::class),
		);
	}

	public function testAttestationReasonValidationIsLocalizedAtWireBoundary(): void
	{
		$svc = new AttestationService(
			$this->createMock(EventService::class),
			$this->createMock(TokenService::class),
			$this->accessControl(),
			$this->createMock(CheckpointService::class),
			$this->createMock(ChainService::class),
			$this->createMock(ITimeFactory::class),
		);

		try {
			$svc->attest(7, 11, 'short', null, null, null);
			self::fail('expected short attestation reason to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'A reason (10–1000 chars) is required for attestation.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('required', $d['fields']['reason']);
		}
	}

	public function testSignedNfcTagUidValidationIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->tokenService()->issueSigned(new Checkpoint(), 'ab');
			self::fail('expected short tag UID to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'Tag UID must be 4–40 hex chars.');
			self::assertSame('validation', $d['error']);
		}
	}

	public function testTokenCaptureMethodMismatchIsLocalizedAtWireBoundary(): void
	{
		$token = new CheckpointToken();
		$token->setKind('qr');

		try {
			$this->tokenService()->assertKind($token, 'nfc');
			self::fail('expected QR token to be rejected for NFC capture');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'Token type does not match this capture method.');
			self::assertSame('method_mismatch', $d['error']);
		}
	}

	public function testLivePageExpiryValidationIsLocalizedAtWireBoundary(): void
	{
		$svc = new LivePageService(
			$this->createMock(LiveLinkMapper::class),
			$this->createMock(RoundService::class),
			$this->createMock(SiteService::class),
			$this->accessControl('planner1'),
			$this->createMock(IncidentMapper::class),
			$this->createMock(ITimeFactory::class),
		);

		try {
			$svc->create(7, 'Owner page', '15.12.2026');
			self::fail('expected non-ISO live-page expiry to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Expiry must be YYYY-MM-DD.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['expires_at']);
		}
	}

	public function testChainLockBusyIsLocalizedAtWireBoundary(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new LockedException('tourcheck/chain/7'));

		try {
			$this->chainService(null, $locking)->append(7, ['kind' => 'atlas_probe', 'payloadFields' => []]);
			self::fail('expected contended journal lock to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'Journal is busy. Retry.');
			self::assertSame('chain_busy', $d['error']);
		}
	}

	public function testChainInsertCollisionSharesTheSameBusyMsgidAtWireBoundary(): void
	{
		$dbError = $this->createMock(\OCP\DB\Exception::class);
		$journal = $this->createMock(JournalEntryMapper::class);
		$journal->method('findHead')->willReturn(null);
		$journal->method('insert')->willThrowException($dbError);

		try {
			$this->chainService($journal)->append(7, ['kind' => 'atlas_probe', 'payloadFields' => []]);
			self::fail('expected journal sequence collision to fail');
		} catch (DomainException $e) {
			[$d, $expected] = $this->wireDataInGerman($e, 'Journal is busy. Retry.');
			self::assertSame('chain_busy', $d['error']);
			self::assertSame($expected, CatalogL10n::forApp('de')->t('Journal is busy. Retry.'));
		}
	}

	public function testDriveSegmentDateValidationOccurrencesShareOneLocalizedMsgid(): void
	{
		$svc = new DriveSegmentService($this->createMock(IDBConnection::class));
		$seen = [];

		foreach ([['not-a-date', '2026-12-15', 'from'], ['2026-12-15', '2026-12-01', 'to']] as [$from, $to, $field]) {
			try {
				$svc->segments($from, $to);
				self::fail('expected invalid drive-segment range to fail');
			} catch (ValidationException $e) {
				[$d, $expected] = $this->wireDataInGerman($e, 'Validation failed.');
				self::assertSame(Constants::ERR_VALIDATION, $d['error']);
				self::assertSame('invalid', $d['fields'][$field]);
				$seen[] = $expected;
			}
		}
		self::assertSame($seen[0], $seen[1]);
	}

	public function testInvalidWebhookValidationIsLocalizedAtWireBoundary(): void
	{
		$svc = new WebhookService(
			$this->createMock(WebhookMapper::class),
			$this->createMock(WebhookDeliveryMapper::class),
			$this->accessControl('admin1'),
			$this->createMock(IClientService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
		);

		try {
			$svc->createEndpoint('http://ops.example.test/hook', ['alert_fired']);
			self::fail('expected insecure webhook endpoint to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Invalid webhook.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['url']);
		}
	}

	public function testInvalidLogbookEntryValidationIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->logbookService()->create(7, 'worker1', 'nonsense', '', false);
			self::fail('expected invalid logbook entry to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Invalid logbook entry.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['kind']);
			self::assertSame('required', $d['fields']['body']);
		}
	}

	private function logbookRow(): Logbook
	{
		$row = new Logbook();
		$row->setId(21);
		$row->setSiteId(7);
		$row->setAuthorUid('worker1');
		$row->setKind('note');
		$row->setPinned(0);
		$row->setImportant(0);
		$row->setBody('prior handover');
		$row->setRevision(3);
		return $row;
	}

	private function logbookServiceReturningRow(): LogbookService
	{
		$mapper = $this->createMock(LogbookMapper::class);
		$mapper->method('find')->with(21)->willReturn($this->logbookRow());
		return $this->logbookService($mapper);
	}

	public function testLogbookStaleRevisionConflictIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->logbookServiceReturningRow()->update(21, 'worker1', 2, 'replacement', null);
			self::fail('expected stale logbook revision to fail');
		} catch (ConflictException $e) {
			[$d] = $this->wireDataInGerman($e, 'Entry changed — reload.');
			self::assertSame(Constants::ERR_CONFLICT_STALE, $d['error']);
		}
	}

	public function testLogbookBodyValidationIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->logbookServiceReturningRow()->update(21, 'worker1', 3, '   ', null);
			self::fail('expected empty logbook body to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Body required.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('required', $d['fields']['body']);
		}
	}
}
