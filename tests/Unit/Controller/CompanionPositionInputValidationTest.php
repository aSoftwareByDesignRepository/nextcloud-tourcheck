<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Controller;

use OCA\TourCheck\Controller\CompanionController;
use OCA\TourCheck\Db\TourPlanMapper;
use OCA\TourCheck\Integration\PoolVehicleService;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\AlertService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\CheckpointService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\IncidentService;
use OCA\TourCheck\Service\KeyService;
use OCA\TourCheck\Service\LicenseService;
use OCA\TourCheck\Service\LogbookService;
use OCA\TourCheck\Service\ManDownService;
use OCA\TourCheck\Service\PhotoService;
use OCA\TourCheck\Service\PositionService;
use OCA\TourCheck\Service\RateLimitService;
use OCA\TourCheck\Service\RoundService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\StationService;
use OCA\TourCheck\Service\TaskService;
use OCA\TourCheck\Service\TokenService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Regression: malformed JSON types are validation input, never silent revokes/500s. */
final class CompanionPositionInputValidationTest extends TestCase
{
	private IRequest&MockObject $request;
	private PositionService&MockObject $positions;
	private AlertService&MockObject $alerts;
	private ManDownService&MockObject $manDown;
	private CompanionController $controller;

	protected function setUp(): void
	{
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->positions = $this->createMock(PositionService::class);
		$this->alerts = $this->createMock(AlertService::class);
		$this->manDown = $this->createMock(ManDownService::class);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('requireUid')->willReturn('worker1');
		$appManager = $this->createMock(\OCP\App\IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);
		$this->controller = new CompanionController(
			'tourcheck',
			$this->request,
			$acl,
			$this->createMock(EventService::class),
			$this->createMock(RoundService::class),
			$this->createMock(IncidentService::class),
			$this->positions,
			$this->createMock(PhotoService::class),
			$this->createMock(SiteService::class),
			$this->createMock(StationService::class),
			$this->createMock(TokenService::class),
			$this->createMock(LicenseService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(TourPlanMapper::class),
			new PoolVehicleService($appManager, $this->createMock(LoggerInterface::class)),
			$this->createMock(ChainService::class),
			$this->createMock(KeyService::class),
			$this->manDown,
			$this->alerts,
			$this->createMock(TaskService::class),
			$this->createMock(LogbookService::class),
			$this->createMock(CheckpointService::class),
			$this->createMock(IL10N::class),
		);
	}

	private function params(array $params): void
	{
		$this->request->method('getParams')->willReturn($params);
	}

	public function testConsentRejectsArrayInsteadOfSilentRevoke(): void
	{
		$this->params(['site_id' => 7, 'granted' => ['true']]);
		$this->positions->expects($this->never())->method('grantConsent');
		$this->positions->expects($this->never())->method('revokeConsent');
		$res = $this->controller->positionConsent();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertFalse($data['success']);
		self::assertSame('invalid', $data['fields']['granted'] ?? null);
	}

	public function testConsentRejectsMissingFlag(): void
	{
		$this->params(['site_id' => 7]);
		$this->positions->expects($this->never())->method('revokeConsent');
		$res = $this->controller->positionConsent();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertSame('invalid', $res->getData()['fields']['granted'] ?? null);
	}

	public function testConsentKeepsFormEncodedFalseCompatibility(): void
	{
		$this->params(['site_id' => 7, 'granted' => 'false']);
		$this->positions->expects($this->once())->method('revokeConsent')->with('worker1', 7);
		$this->positions->method('hasConsent')->willReturn(false);
		$res = $this->controller->positionConsent();
		self::assertSame(Http::STATUS_OK, $res->getStatus());
		self::assertFalse($res->getData()['data']['consent'] ?? true);
	}

	public function testPositionRejectsArrayClientTimestamp(): void
	{
		$this->params([
			'round_id' => 9,
			'lat' => 52.1,
			'lon' => 13.1,
			'accuracy_m' => 20,
			'client_ts' => ['2026-12-15T15:00:00Z'],
		]);
		$this->positions->expects($this->never())->method('ingest');
		$res = $this->controller->position();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertSame('invalid', $data['fields']['client_ts'] ?? null);
	}

	public function testPositionRejectsArrayAccuracy(): void
	{
		$this->params([
			'round_id' => 9,
			'lat' => 52.1,
			'lon' => 13.1,
			'accuracy_m' => [20],
			'client_ts' => '2026-12-15T15:00:00Z',
		]);
		$this->positions->expects($this->never())->method('ingest');
		$res = $this->controller->position();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertSame('invalid', $data['fields']['accuracy_m'] ?? null);
	}

	public function testPositionRejectsArrayCoordinateBeforeFilterCoercion(): void
	{
		$this->params([
			'round_id' => 9,
			'lat' => [52.1],
			'lon' => 13.1,
		]);
		$this->positions->expects($this->never())->method('ingest');
		$res = $this->controller->position();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertSame('invalid', $data['fields']['lat'] ?? null);
	}

	public function testAlarmRejectsArrayClientEventIdBeforeFiring(): void
	{
		$this->params(['kind' => 'sos', 'round_id' => 9, 'client_event_id' => ['not-a-string']]);
		$this->alerts->expects($this->never())->method('fire');
		$this->manDown->expects($this->never())->method('triggerAlarm');
		$res = $this->controller->alarm();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertFalse($data['success']);
		self::assertSame('invalid', $data['fields']['client_event_id'] ?? null);
	}

	public function testAlarmRejectsArrayKindBeforeFiring(): void
	{
		$this->params(['kind' => ['sos'], 'round_id' => 9, 'client_event_id' => 'ce-1']);
		$this->alerts->expects($this->never())->method('fire');
		$this->manDown->expects($this->never())->method('triggerAlarm');
		$res = $this->controller->alarm();
		$data = $res->getData();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertFalse($data['success']);
		self::assertSame('invalid', $data['fields']['kind'] ?? null);
	}

	public function testAlarmRejectsOverlongClientEventIdBeforeFiring(): void
	{
		$this->params(['kind' => 'sos', 'round_id' => 9, 'client_event_id' => str_repeat('x', 65)]);
		$this->alerts->expects($this->never())->method('fire');
		$this->manDown->expects($this->never())->method('triggerAlarm');
		$res = $this->controller->alarm();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $res->getStatus());
		self::assertSame('invalid', $res->getData()['fields']['client_event_id'] ?? null);
	}

}
