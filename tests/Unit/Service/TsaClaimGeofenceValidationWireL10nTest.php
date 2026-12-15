<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\GeofenceMapper;
use OCA\TourCheck\Db\GeofenceStateMapper;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\AlertService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\GeofenceService;
use OCA\TourCheck\Service\TsaClient;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class TsaClaimGeofenceWireHarness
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
 * TSA/claim-bundle/geofence failures are canonical msgids. The API boundary —
 * not the service constructor graph — translates them for the request locale.
 */
final class TsaClaimGeofenceValidationWireL10nTest extends TestCase
{
	/** @return array{0: array<string,mixed>, 1: string} */
	private function wireDataInGerman(\Throwable $e, string $english): array
	{
		self::assertSame($english, $e->getMessage());
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t($english);
		self::assertNotSame($english, $expected);

		$d = (new TsaClaimGeofenceWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame($expected, $d['message']);
		return [$d, $expected];
	}

	private function geofenceService(): GeofenceService
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanManageSite')->willReturn('planner1');
		return new GeofenceService(
			$this->createMock(GeofenceMapper::class),
			$this->createMock(GeofenceStateMapper::class),
			$acl,
			$this->createMock(AlertService::class),
			$this->createMock(EventService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
		);
	}

	private function tsaClient(): TsaClient
	{
		return new TsaClient(
			$this->createMock(IClientService::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private static function tlv(string $tag, string $value): string
	{
		$n = strlen($value);
		$len = $n < 0x80 ? chr($n) : ($n < 0x100 ? "\x81" . chr($n) : "\x82" . chr($n >> 8) . chr($n & 0xff));
		return $tag . $len . $value;
	}

	/** TimeStampResp ::= SEQ { PKIStatusInfo SEQ{ INT status }, token? } */
	private static function timestampResponse(string $tokenDer = '', int $status = 0): string
	{
		return self::tlv("\x30", self::tlv("\x30", self::tlv("\x02", chr($status))) . $tokenDer);
	}

	public function testGeofenceValidationIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->geofenceService()->create(7, 'perimeter', 'circle', null, null, null, null);
			self::fail('expected invalid geofence validation to fail');
		} catch (ValidationException $e) {
			[$d] = $this->wireDataInGerman($e, 'Invalid geofence.');
			self::assertSame(Constants::ERR_VALIDATION, $d['error']);
			self::assertSame('invalid', $d['fields']['center']);
			self::assertSame('invalid', $d['fields']['radiusM']);
		}
	}

	public function testTsaRejectedStatusIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->tsaClient()->validate(self::timestampResponse('', 2), str_repeat('a', 64));
			self::fail('expected rejected TSA status to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'TSA rejected the request.');
			self::assertSame('tsa_rejected', $d['error']);
		}
	}

	public function testTsaMalformedTokenStructureIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->tsaClient()->validate(self::timestampResponse("\x31\x00", 0), str_repeat('a', 64));
			self::fail('expected malformed TSA token structure to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'TSA token structure malformed.');
			self::assertSame('tsa_bad_response', $d['error']);
		}
	}

	public function testTsaTruncatedDerIsLocalizedAtWireBoundary(): void
	{
		try {
			$this->tsaClient()->validate('x', str_repeat('a', 64));
			self::fail('expected truncated TSA response to fail');
		} catch (DomainException $e) {
			[$d] = $this->wireDataInGerman($e, 'DER truncated.');
			self::assertSame('tsa_bad_response', $d['error']);
		}
	}

	public function testClaimBundleCanonicalDomainMessageIsLocalizedAtWireBoundary(): void
	{
		// The filesystem/zip failure itself is infrastructure-dependent; pin the
		// exact canonical service msgid at the same JSON boundary clients consume.
		$e = new DomainException('bundle_failed', 'Could not create bundle archive.', 500);
		[$d] = $this->wireDataInGerman($e, 'Could not create bundle archive.');
		self::assertSame('bundle_failed', $d['error']);
	}
}
