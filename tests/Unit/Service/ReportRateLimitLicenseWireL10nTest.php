<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\AnchorMapper;
use OCA\TourCheck\Db\CheckEventMapper;
use OCA\TourCheck\Db\IncidentMapper;
use OCA\TourCheck\Db\JournalEntryMapper;
use OCA\TourCheck\Db\LicenseState;
use OCA\TourCheck\Db\LicenseStateMapper;
use OCA\TourCheck\Db\ReportDelivery;
use OCA\TourCheck\Db\ReportDeliveryMapper;
use OCA\TourCheck\Db\ReportSchedMapper;
use OCA\TourCheck\Db\RoundCheckpointMapper;
use OCA\TourCheck\Db\RoundMapper;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\License\LicenseFingerprint;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\LicenseService;
use OCA\TourCheck\Service\RateLimitService;
use OCA\TourCheck\Service\ReportService;
use OCA\TourCheck\Service\SettingsService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCA\TourCheck\Config\InstanceId;
use OCA\TourCheck\Config\VendorPublicKey;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IMemcache;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class ReportRateLimitLicenseWireHarness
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
 * Report, rate-limit, and license failures are canonical msgids. The API
 * boundary — not the service constructor graph — translates them for the
 * request locale.
 */
final class ReportRateLimitLicenseWireL10nTest extends TestCase
{
	/** @var array<string,mixed> */
	private array $rateStore = [];
	private int $rateNow = 1_760_000_000;

	/** @return array{0: array<string,mixed>, 1: string} */
	private function wireDataInGerman(\Throwable $e, string $english): array
	{
		self::assertSame($english, $e->getMessage());
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t($english);
		self::assertNotSame($english, $expected);

		$d = (new ReportRateLimitLicenseWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame($expected, $d['message']);
		return [$d, $expected];
	}

	private function reportService(?ReportDeliveryMapper $deliveries = null): ReportService
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('planner1');
		return new ReportService(
			$this->createMock(RoundMapper::class),
			$this->createMock(CheckEventMapper::class),
			$this->createMock(RoundCheckpointMapper::class),
			$this->createMock(ReportSchedMapper::class),
			$deliveries ?? $this->createMock(ReportDeliveryMapper::class),
			$this->createMock(JournalEntryMapper::class),
			$this->createMock(AnchorMapper::class),
			$this->createMock(IncidentMapper::class),
			$acl,
			$this->createMock(SiteService::class),
			$this->createMock(SettingsService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IRootFolder::class),
			$this->createMock(IAppData::class),
			$this->createMock(IMailer::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(ChainService::class),
		);
	}

	private function assertScheduleValidationLocalized(string $cadence, string $recipient, string $audience, string $english, string $field): void
	{
		try {
			$this->reportService()->upsertSchedule(7, $cadence, $recipient, true, $audience);
			self::fail('expected report-schedule validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, $english);
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields'][$field]);
		}
	}

	public function testReportPeriodValidationIsLocalizedAtWireBoundary(): void
	{
		try {
			ReportService::periodBounds('not-a-period');
			self::fail('expected invalid report period to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Period must be YYYY-MM or YYYY-Www.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['period']);
		}
	}

	public function testReportScheduleCadenceValidationIsLocalizedAtWireBoundary(): void
	{
		$this->assertScheduleValidationLocalized('daily', 'reports@example.com', 'internal', 'Cadence must be weekly or monthly.', 'cadence');
	}

	public function testReportScheduleRecipientValidationIsLocalizedAtWireBoundary(): void
	{
		$this->assertScheduleValidationLocalized('weekly', 'not-an-email', 'internal', 'Recipient must be an email address.', 'recipient');
	}

	public function testReportScheduleAudienceValidationIsLocalizedAtWireBoundary(): void
	{
		$this->assertScheduleValidationLocalized('weekly', 'reports@example.com', 'public', 'Audience must be internal or client.', 'audience');
	}

	public function testInternalReportCannotBeSharedToClientPortalAndIsLocalized(): void
	{
		$delivery = new ReportDelivery();
		$delivery->setId(41);
		$delivery->setSiteId(7);
		$delivery->setAudience('internal');
		$deliveries = $this->createMock(ReportDeliveryMapper::class);
		$deliveries->method('find')->with(41)->willReturn($delivery);

		try {
			$this->reportService($deliveries)->setClientVisible(41, true);
			self::fail('expected internal-audience portal publish validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Only customer-audience reports can be shared to the client portal.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('internal_audience', $d['fields']['client_visible']);
		}
	}

	private function rateLimitService(): RateLimitService
	{
		$this->rateStore = [];
		$cache = $this->createMock(IMemcache::class);
		$cache->method('get')->willReturnCallback(fn ($k) => $this->rateStore[$k] ?? null);
		$cache->method('set')->willReturnCallback(function ($k, $v) {
			$this->rateStore[$k] = $v;
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->rateNow);
		return new RateLimitService($factory, $time, $this->createMock(ILockingProvider::class));
	}

	public function testRateLimitDomainErrorIsLocalizedAtWireBoundary(): void
	{
		$svc = $this->rateLimitService();
		for ($i = 0; $i < 5; $i++) {
			$svc->hitVerifyChain(7, 'supervisor1');
		}

		try {
			$svc->hitVerifyChain(7, 'supervisor1');
			self::fail('expected sixth verify-chain request to be rate limited');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'Too many requests. Try again later.');
			self::assertSame(Constants::ERR_RATE_LIMITED, $d['error']);
		}
	}

	private function licenseService(?LicenseState $state, ?ILockingProvider $locking = null): LicenseService
	{
		$mapper = $this->createMock(LicenseStateMapper::class);
		$mapper->method('findCurrent')->willReturn($state);
		$instance = $this->createMock(InstanceId::class);
		$instance->method('get')->willReturn('atlas-test-instance');
		return new LicenseService(
			$mapper,
			$this->createMock(ITimeFactory::class),
			$this->createMock(LoggerInterface::class),
			$instance,
			$locking ?? $this->createMock(ILockingProvider::class),
		);
	}

	public function testLicenseBusyDomainErrorIsLocalizedAtWireBoundary(): void
	{
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new LockedException('license-apply'));

		try {
			$this->licenseService(null, $locking)->clearLicense();
			self::fail('expected contended license clear to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'License update in progress.');
			self::assertSame('license_busy', $d['error']);
		}
	}

	public function testMobileSeatLicenseErrorIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->licenseService(null)->requireMobileLicense();
			self::fail('expected missing mobile license to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'A mobile seat is required for the companion app.');
			self::assertSame('no_seat', $d['error']);
		}
	}

	public function testStationLicenseErrorIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->licenseService(null)->requireStationPlan();
			self::fail('expected missing station license to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'A station license is required.');
			self::assertSame('license_required', $d['error']);
		}
	}

	private function goldenLicenseState(): LicenseState
	{
		$fixture = json_decode(
			(string)file_get_contents(__DIR__ . '/../../fixtures/license_tck2_golden.json'),
			true,
			512,
			JSON_THROW_ON_ERROR,
		);
		[, $payloadB64, $sigB64] = explode('.', (string)$fixture['wireKey']);
		$state = new LicenseState();
		$state->setCustomerId('test');
		$state->setValidUntil(new \DateTime('2027-12-31'));
		$state->setMobileSeats(5);
		$state->setStations(2);
		$state->setBundle(1);
		$state->setPayloadB64($payloadB64);
		$state->setSignatureB64($sigB64);
		$state->setLicenseFingerprint(LicenseFingerprint::fromWireParts($payloadB64, $sigB64));
		$state->setBoundInstanceId('atlas-test-instance');
		return $state;
	}

	public function testStationDeviceLimitErrorIsLocalizedAtWireBoundary(): void
	{
		$previousVendorKey = getenv('TCK_VENDOR_PUBLIC_KEY_B64');
		putenv('TCK_VENDOR_PUBLIC_KEY_B64=' . VendorPublicKey::TEST_PUBLIC_KEY_B64);
		try {
			try {
				$this->licenseService($this->goldenLicenseState())->requireStationLicense(3);
				self::fail('expected over-limit station enrollment to fail');
			} catch (DomainException $e) {
				[$d] = $this->wireDataInGerman($e, 'Station device limit reached.');
				self::assertSame('no_device', $d['error']);
			}
		} finally {
			if ($previousVendorKey === false) {
				putenv('TCK_VENDOR_PUBLIC_KEY_B64');
			} else {
				putenv('TCK_VENDOR_PUBLIC_KEY_B64=' . $previousVendorKey);
			}
		}
	}
}
