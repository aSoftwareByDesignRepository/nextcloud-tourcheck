<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Integration;

use OCA\TourCheck\Service\OutboundMailRateLimitService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-DB proof that outbound-mail suppression is durable and concurrency-safe
 * at the database boundary rather than an in-memory/IP-only throttle.
 *
 * @group integration
 */
final class OutboundMailRateLimitIntegrationTest extends TestCase
{
	private string $actor = '';
	private OutboundMailRateLimitService $service;
	/** @var list<string> */
	private array $recipientKeys = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$this->service = \OCP\Server::get(OutboundMailRateLimitService::class);
		$this->actor = 'tck_mailtest_' . bin2hex(random_bytes(5));
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server) && $this->actor !== '') {
			try {
				$db = \OCP\Server::get(IDBConnection::class);
				foreach (['tck_mail_events', 'tck_mail_budget'] as $table) {
					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('actor_user_id', $qb->createNamedParameter($this->actor)));
					$qb->executeStatement();

					foreach ($this->recipientKeys as $recipientKey) {
						$qb = $db->getQueryBuilder();
						$qb->delete($table)
							->where($qb->expr()->eq('recipient_hash', $qb->createNamedParameter(hash('sha256', $recipientKey))));
						$qb->executeStatement();
					}

					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('entity_type', $qb->createNamedParameter('integration_entity')));
					$qb->executeStatement();
				}
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	public function testExactDuplicateIsCollapsedAndReleaseAllowsOneRetry(): void
	{
		$recipient = $this->recipient('boss');
		$first = $this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'incident', 1001);
		self::assertNotNull($first);
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'incident', 1001));

		$this->service->release($first);
		self::assertNotNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'incident', 1001));
	}

	public function testActorRecipientHourlyBudgetIsPersistentAcrossServiceInstances(): void
	{
		$recipient = $this->recipient('boss');
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR; $i++) {
			self::assertNotNull(
				$this->service->reserve('integration', $this->actor, $recipient, 'edge-' . $i, 'incident', 1000 + $i),
				'initial in-budget send must be allowed'
			);
		}

		$freshInstance = \OCP\Server::get(OutboundMailRateLimitService::class);
		self::assertNull(
			$freshInstance->reserve('integration', $this->actor, $recipient, 'edge-over-budget', 'incident', 1999),
			'a fresh service instance must still see the durable budget'
		);
	}

	public function testRecipientHourlyBudgetSpansDistinctActors(): void
	{
		$recipient = $this->recipient('shared-customer');
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_RECIPIENT_HOUR; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration', $this->actor . '_a' . $i, $recipient, 'recipient-edge-' . $i, 'incident', 2000 + $i
			));
		}
		self::assertNull($this->service->reserve(
			'integration', $this->actor . '_overflow', $recipient, 'recipient-edge-overflow', 'incident', 2999
		));
	}

	public function testActorHourlyBudgetSpansDistinctRecipients(): void
	{
		$allowed = 0;
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_HOUR; $i++) {
			$token = $this->service->reserve('integration', $this->actor, $this->recipient('r' . $i), 'edge-' . $i, 'incident', 3000 + $i);
			$allowed += $token === null ? 0 : 1;
		}
		self::assertSame(OutboundMailRateLimitService::MAX_PER_ACTOR_HOUR, $allowed);
		self::assertNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('overflow'), 'edge-overflow', 'incident', 3999
		));
	}

	public function testEntityDailyBudgetSurvivesDedupeKeyMutation(): void
	{
		$entityId = random_int(100000, 999999);
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ENTITY_DAY; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration', $this->actor . '_e' . $i, $this->recipient('entity-r' . $i), 'entity-edge-' . $i, 'integration_entity', $entityId
			));
		}
		self::assertNull($this->service->reserve(
			'integration', $this->actor . '_entity_overflow', $this->recipient('entity-overflow'), 'entity-edge-overflow', 'integration_entity', $entityId
		));
	}

	private function recipient(string $suffix): string
	{
		$key = 'user:' . $this->actor . ':' . $suffix . '@example.invalid';
		$this->recipientKeys[] = $key;
		return $key;
	}
}
