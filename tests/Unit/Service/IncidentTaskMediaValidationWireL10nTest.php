<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Controller\ApiJsonTrait;
use OCA\TourCheck\Db\AlertDeliveryMapper;
use OCA\TourCheck\Db\AlertMapper;
use OCA\TourCheck\Db\CheckpointMapper;
use OCA\TourCheck\Db\CorrectiveMapper;
use OCA\TourCheck\Db\EscalationLegMapper;
use OCA\TourCheck\Db\Incident;
use OCA\TourCheck\Db\IncidentMapper;
use OCA\TourCheck\Db\RoundMapper;
use OCA\TourCheck\Db\Task;
use OCA\TourCheck\Db\TaskMapper;
use OCA\TourCheck\Exception\DomainException;
use OCA\TourCheck\Exception\ValidationException;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\AlertService;
use OCA\TourCheck\Service\ChainService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\IncidentService;
use OCA\TourCheck\Service\NotificationService;
use OCA\TourCheck\Service\PhotoService;
use OCA\TourCheck\Service\SiteService;
use OCA\TourCheck\Service\TaskService;
use OCA\TourCheck\Service\WebhookService;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/** Minimal trait harness: serialization through the API boundary is what this contract pins. */
final class IncidentTaskMediaWireHarness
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
 * Incident/task/media service failures are canonical msgids. The API boundary —
 * not the service constructor graph — translates them for the request locale.
 */
final class IncidentTaskMediaValidationWireL10nTest extends TestCase
{
	private function incidentService(IncidentMapper&MockObject $incidents, SiteService&MockObject $sites): IncidentService
	{
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanViewSite')->willReturn('supervisor1');
		$acl->method('assertCanSuperviseSite')->willReturn('supervisor1');
		return new IncidentService(
			$incidents,
			$this->createMock(CorrectiveMapper::class),
			$this->createMock(RoundMapper::class),
			$this->createMock(CheckpointMapper::class),
			$acl,
			$sites,
			$this->createMock(ChainService::class),
			$this->createMock(PhotoService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(NotificationService::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testIncidentIllegalTransitionDomainExceptionIsLocalizedAtWireBoundary(): void
	{
		$incident = new Incident();
		$incident->setId(11);
		$incident->setSiteId(7);
		$incident->setStatus('open');
		$incident->setRevision(1);
		$incidents = $this->createMock(IncidentMapper::class);
		$incidents->method('find')->willReturn($incident);
		$incidents->method('findForUpdate')->willReturn($incident);
		$sites = $this->createMock(SiteService::class);

		try {
			$this->incidentService($incidents, $sites)->update(11, ['status' => 'verify'], 1);
			self::fail('expected illegal incident transition to fail');
		} catch (DomainException $e) {
			self::assertSame('This incident status change is not allowed.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('This incident status change is not allowed.');
		self::assertNotSame('This incident status change is not allowed.', $expected);

		$r = (new IncidentTaskMediaWireHarness($l10n))->fromThrowable($e);
		$d = $r->getData();
		self::assertSame(409, $r->getStatus());
		self::assertSame('illegal_transition', $d['error']);
		self::assertSame($expected, $d['message']);
	}

	public function testTaskTerminalValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$task = new Task();
		$task->setId(21);
		$task->setSiteId(7);
		$task->setAssigneeUid('worker1');
		$task->setStatus('cancelled');
		$task->setRevision(1);
		$tasks = $this->createMock(TaskMapper::class);
		$tasks->method('findForUpdate')->willReturn($task);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanViewSite')->willReturn('worker1');
		$svc = new TaskService(
			$tasks,
			$acl,
			$this->createMock(EventService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
		);

		try {
			$svc->complete(21, 'worker1', null);
			self::fail('expected terminal-task validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('This task is already cancelled.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('This task is already cancelled.');
		self::assertNotSame('This task is already cancelled.', $expected);

		$d = (new IncidentTaskMediaWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertFalse($d['success']);
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('terminal', $d['fields']['status']);
	}

	public function testPhotoEmptyUploadValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$svc = new PhotoService(
			$this->createMock(IAppData::class),
			$this->createMock(LoggerInterface::class),
		);
		$missing = sys_get_temp_dir() . '/tourcheck-l10n-missing-upload-' . getmypid();
		self::assertFileDoesNotExist($missing);

		try {
			$svc->store(7, $missing);
			self::fail('expected empty-upload validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Empty upload.', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Empty upload.');
		self::assertNotSame('Empty upload.', $expected);

		$d = (new IncidentTaskMediaWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('empty', $d['fields']['photo']);
	}

	public function testAlertResolutionValidationExceptionIsLocalizedAtWireBoundary(): void
	{
		$svc = new AlertService(
			$this->createMock(AlertMapper::class),
			$this->createMock(AlertDeliveryMapper::class),
			$this->createMock(EscalationLegMapper::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(NotificationService::class),
			$this->createMock(SiteService::class),
			$this->createMock(EventService::class),
			$this->createMock(WebhookService::class),
			$this->createMock(IMailer::class),
			$this->createMock(IUserManager::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
		);

		try {
			$svc->resolve(31, 'supervisor1', 'short');
			self::fail('expected resolution-note validation to fail');
		} catch (ValidationException $e) {
			self::assertSame('Resolution note required (min. 10 characters).', $e->getMessage());
		}

		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Resolution note required (min. 10 characters).');
		self::assertNotSame('Resolution note required (min. 10 characters).', $expected);

		$d = (new IncidentTaskMediaWireHarness($l10n))->fromThrowable($e)->getData();
		self::assertSame(Constants::ERR_VALIDATION, $d['error']);
		self::assertSame($expected, $d['message']);
		self::assertSame('required', $d['fields']['resolution_note']);
	}
}
