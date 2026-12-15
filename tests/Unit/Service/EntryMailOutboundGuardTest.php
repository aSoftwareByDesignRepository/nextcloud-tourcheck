<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Db\Incident;
use OCA\TourCheck\Db\IncidentMapper;
use OCA\TourCheck\Db\Logbook;
use OCA\TourCheck\Db\LogbookMapper;
use OCA\TourCheck\Db\Site;
use OCA\TourCheck\Db\SiteMapper;
use OCA\TourCheck\Service\AccessControlService;
use OCA\TourCheck\Service\EntryMailService;
use OCA\TourCheck\Service\EventService;
use OCA\TourCheck\Service\OutboundMailRateLimitService;
use OCA\TourCheck\Service\PhotoService;
use OCA\TourCheck\Service\RateLimitService;
use OCP\IL10N;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Focused wiring proof for the durable outbound-mail boundary: reservation
 * precedes message construction, exact customer-visible content shapes the
 * dedupe edge, suppression is soft, and SMTP failure releases the reservation.
 */
final class EntryMailOutboundGuardTest extends TestCase
{
	public function testReserveNullSuppressesIncidentMailAndKeepsWorkflowSoft(): void
	{
		[$svc, $mailer, $budget, $events] = $this->entryMail();
		$budget->method('reserve')->willReturn(null);
		$mailer->expects($this->never())->method('createMessage');
		$mailer->expects($this->never())->method('send');
		$events->expects($this->once())->method('journalSignal')
			->with(1, 'entry_send_suppressed', $this->anything());

		$out = $svc->sendIncident(7, null);

		self::assertFalse($out['sent']);
		self::assertNull($out['sent_to']);
	}

	public function testReserveThrowableAlsoFailsClosedForMailOnly(): void
	{
		[$svc, $mailer, $budget] = $this->entryMail();
		$budget->method('reserve')->willThrowException(new \RuntimeException('db down'));
		$mailer->expects($this->never())->method('createMessage');

		$out = $svc->sendIncident(7, null);

		self::assertFalse($out['sent']);
		self::assertNull($out['sent_to']);
	}

	public function testSmtpFailureReleasesReservationAndJournalsFailure(): void
	{
		[$svc, $mailer, $budget, $events] = $this->entryMail();
		$budget->method('reserve')->willReturn('reservation-token');
		$budget->expects($this->once())->method('release')->with('reservation-token');
		$msg = $this->createMock(IMessage::class);
		$mailer->method('createMessage')->willReturn($msg);
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));
		$events->expects($this->once())->method('journalSignal')
			->with(1, 'entry_send_failed', $this->anything());

		$out = $svc->sendIncident(7, null);

		self::assertFalse($out['sent']);
		self::assertNull($out['sent_to']);
	}

	public function testIncidentReservationPrecedesMessageAndBindsActorRecipientEntityAndContent(): void
	{
		[$svc, $mailer, $budget, , $incident] = $this->entryMail();
		$seen = [];
		$reserved = false;
		$budget->method('reserve')->willReturnCallback(function (...$args) use (&$seen, &$reserved): string {
			$seen[] = $args;
			$reserved = true;
			return 'reservation-token';
		});
		$msg = $this->createMock(IMessage::class);
		$mailer->method('createMessage')->willReturnCallback(function () use ($msg, &$reserved): IMessage {
			self::assertTrue($reserved, 'createMessage must happen after the durable reservation');
			return $msg;
		});
		$budget->expects($this->never())->method('release');

		$out = $svc->sendIncident(7, null);
		self::assertTrue($out['sent']);
		self::assertCount(1, $seen);
		$first = $seen[0];
		self::assertSame('entry_incident', $first[0]);
		self::assertSame('super1', $first[1]);
		self::assertSame('email:kunde@example.com', $first[2]);
		self::assertStringStartsWith('incident|7|', $first[3]);
		self::assertSame('incident', $first[4]);
		self::assertSame(7, $first[5]);

		$incident->setNote('changed customer-visible note');
		$out = $svc->sendIncident(7, null);
		self::assertTrue($out['sent']);
		self::assertCount(2, $seen);
		self::assertNotSame($seen[0][3], $seen[1][3], 'changed customer-visible content must produce a fresh dedupe edge');
	}

	public function testLogbookReservationUsesLogbookKindAndEntity(): void
	{
		[$svc, $mailer, $budget] = $this->entryMail();
		$seen = null;
		$budget->method('reserve')->willReturnCallback(function (...$args) use (&$seen): string {
			$seen = $args;
			return 'reservation-token';
		});
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));

		$out = $svc->sendLogbook(11, null);

		self::assertTrue($out['sent']);
		self::assertNotNull($seen);
		self::assertSame('entry_logbook', $seen[0]);
		self::assertStringStartsWith('logbook|11|', $seen[3]);
		self::assertSame('logbook', $seen[4]);
		self::assertSame(11, $seen[5]);
	}

	/** @return array{0: EntryMailService, 1: IMailer&MockObject, 2: OutboundMailRateLimitService&MockObject, 3: EventService&MockObject, 4: Incident} */
	private function entryMail(): array
	{
		$site = new Site();
		$site->setId(1);
		$site->setName('Gate A');
		$site->setClientContact('kunde@example.com');

		$incident = new Incident();
		$incident->setId(7);
		$incident->setSiteId(1);
		$incident->setCategory('security');
		$incident->setSeverity('high');
		$incident->setTitle('Door open');
		$incident->setNote('initial note');
		$incident->setCreatedAt(new \DateTime('2026-11-12 05:00'));

		$logbook = new Logbook();
		$logbook->setId(11);
		$logbook->setSiteId(1);
		$logbook->setKind('note');
		$logbook->setAuthorUid('worker1');
		$logbook->setBody('logbook body');
		$logbook->setCreatedAt(new \DateTime('2026-11-12 06:00'));

		$incidents = $this->createMock(IncidentMapper::class);
		$incidents->method('find')->willReturn($incident);
		$logbookMapper = $this->createMock(LogbookMapper::class);
		$logbookMapper->method('find')->willReturn($logbook);
		$sites = $this->createMock(SiteMapper::class);
		$sites->method('find')->willReturn($site);
		$acl = $this->createMock(AccessControlService::class);
		$acl->method('assertCanSuperviseSite')->willReturn('super1');
		$events = $this->createMock(EventService::class);
		$budget = $this->createMock(OutboundMailRateLimitService::class);
		$mailer = $this->createMock(IMailer::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s, array $p = []) => vsprintf($s, $p));

		$svc = new EntryMailService(
			$incidents,
			$logbookMapper,
			$sites,
			$this->createMock(PhotoService::class),
			$acl,
			$events,
			$this->createMock(RateLimitService::class),
			$budget,
			$mailer,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
		return [$svc, $mailer, $budget, $events, $incident];
	}
}
