<?php

declare(strict_types=1);

namespace OCA\TourCheck\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Persistent outbound-mail abuse boundary.
 *
 * Supervisor-triggered entry mail is post-commit workflow, but it must not be
 * convertible into unbounded SMTP fanout. Reservations are durable database
 * state: one exact customer-visible edge is written before dispatch, while
 * actor/recipient/entity counters are incremented atomically. Guard failure
 * suppresses only the email leg; it never fails the underlying entry.
 */
class OutboundMailRateLimitService
{
	public const MAX_PER_ACTOR_RECIPIENT_HOUR = 3;
	public const MAX_PER_RECIPIENT_HOUR = 10;
	public const MAX_PER_ACTOR_HOUR = 20;
	public const MAX_PER_ACTOR_DAY = 50;
	public const MAX_PER_ENTITY_DAY = 20;

	private const EVENT_RETENTION_SECONDS = 7 * 24 * 3600;
	private const BUDGET_RETENTION_SECONDS = 3 * 24 * 3600;
	private const AGGREGATE_ACTOR = '-';
	private const AGGREGATE_RECIPIENT = '-';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly ITimeFactory $timeFactory,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * Reserve permission to send one email. Returns the release token, or null
	 * when the edge is a duplicate, over budget, or the durable guard is
	 * unavailable. The caller must invoke release() when SMTP send fails.
	 */
	public function reserve(
		string $kind,
		string $actorUserId,
		string $recipientKey,
		string $dedupeKey,
		string $entityType = '',
		?int $entityId = null,
	): ?string {
		$kind = trim($kind);
		$actorUserId = trim($actorUserId);
		$recipientKey = strtolower(trim($recipientKey));
		$dedupeKey = trim($dedupeKey);
		if ($kind === '' || $actorUserId === '' || $recipientKey === '' || $dedupeKey === '') {
			return null;
		}

		$recipientHash = hash('sha256', $recipientKey);
		$eventHash = hash('sha256', implode("\x1f", [$kind, $actorUserId, $recipientHash, $dedupeKey]));
		if (!$this->insertEvent($eventHash, $kind, $actorUserId, $recipientHash, $entityType, $entityId)) {
			return null;
		}

		$now = $this->timeFactory->getTime();
		$hourKey = gmdate('YmdH', $now);
		$dayKey = gmdate('Ymd', $now);
		$entityType = trim($entityType);
		try {
			if ($entityType !== '' && $entityId !== null) {
				$entityDay = $this->incrementCounter('entity_day', $dayKey, self::AGGREGATE_ACTOR, self::AGGREGATE_RECIPIENT, $entityType, $entityId);
				if ($entityDay > self::MAX_PER_ENTITY_DAY) {
					$this->release($eventHash);
					$this->logger?->warning('tourcheck: outbound mail entity budget exceeded; suppressing mail', [
						'app' => 'tourcheck',
						'kind' => $kind,
						'entityType' => $entityType,
						'entityId' => $entityId,
						'entityDay' => $entityDay,
					]);
					return null;
				}
			}

			$pairHour = $this->incrementCounter('pair_hour', $hourKey, $actorUserId, $recipientHash);
			$recipientHour = $this->incrementCounter('recipient_hour', $hourKey, self::AGGREGATE_ACTOR, $recipientHash);
			$actorHour = $this->incrementCounter('actor_hour', $hourKey, $actorUserId, self::AGGREGATE_RECIPIENT);
			$actorDay = $this->incrementCounter('actor_day', $dayKey, $actorUserId, self::AGGREGATE_RECIPIENT);
		} catch (\Throwable $e) {
			$this->release($eventHash);
			$this->logger?->warning('tourcheck: outbound mail budget unavailable; suppressing mail', [
				'app' => 'tourcheck',
				'exception' => $e,
			]);
			return null;
		}

		if ($pairHour > self::MAX_PER_ACTOR_RECIPIENT_HOUR
			|| $recipientHour > self::MAX_PER_RECIPIENT_HOUR
			|| $actorHour > self::MAX_PER_ACTOR_HOUR
			|| $actorDay > self::MAX_PER_ACTOR_DAY) {
			$this->release($eventHash);
			$this->logger?->warning('tourcheck: outbound mail budget exceeded; suppressing mail', [
				'app' => 'tourcheck',
				'kind' => $kind,
				'actor' => $actorUserId,
				'pairHour' => $pairHour,
				'recipientHour' => $recipientHour,
				'actorHour' => $actorHour,
				'actorDay' => $actorDay,
			]);
			return null;
		}

		return $eventHash;
	}

	/** Release a reservation after a definite SMTP failure so a later retry can send. */
	public function release(string $eventHash): void
	{
		// best-effort: secondary release failure must not corrupt the caller op.
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('tck_mail_events')
				->where($qb->expr()->eq('event_hash', $qb->createNamedParameter($eventHash)));
			$qb->executeStatement();
		} catch (\Throwable $e) {
			$this->logger?->warning('tourcheck: outbound mail reservation release failed', [
				'app' => 'tourcheck',
				'exception' => $e,
			]);
		}
	}

	/** Reap old idempotency/counter rows. Retention exceeds every budget window. */
	public function purgeExpiredRows(): int
	{
		$now = $this->timeFactory->getTime();
		$eventCutoff = gmdate('Y-m-d H:i:s', $now - self::EVENT_RETENTION_SECONDS);
		$budgetCutoff = gmdate('Y-m-d H:i:s', $now - self::BUDGET_RETENTION_SECONDS);
		$deleted = 0;
		// best-effort: janitorial sweep, next retention run retries.
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('tck_mail_events')
				->where($qb->expr()->lt('created_at', $qb->createNamedParameter($eventCutoff)));
			$deleted += $qb->executeStatement();

			$qb = $this->db->getQueryBuilder();
			$qb->delete('tck_mail_budget')
				->where($qb->expr()->lt('updated_at', $qb->createNamedParameter($budgetCutoff)));
			$deleted += $qb->executeStatement();
		} catch (\Throwable $e) {
			$this->logger?->warning('tourcheck: outbound mail guard cleanup failed', [
				'app' => 'tourcheck',
				'exception' => $e,
			]);
		}
		return $deleted;
	}

	private function insertEvent(
		string $eventHash,
		string $kind,
		string $actorUserId,
		string $recipientHash,
		string $entityType,
		?int $entityId,
	): bool {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('tck_mail_events')
				->values([
					'event_hash' => $qb->createNamedParameter($eventHash),
					'kind' => $qb->createNamedParameter(mb_substr($kind, 0, 64)),
					'actor_user_id' => $qb->createNamedParameter(mb_substr($actorUserId, 0, 64)),
					'recipient_hash' => $qb->createNamedParameter($recipientHash),
					'entity_type' => $qb->createNamedParameter(mb_substr($entityType !== '' ? $entityType : '-', 0, 32)),
					'entity_id' => $qb->createNamedParameter($entityId, $entityId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
					'created_at' => $qb->createNamedParameter(gmdate('Y-m-d H:i:s', $this->timeFactory->getTime())),
				]);
			$qb->executeStatement();
			return true;
		} catch (DBException $e) {
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			$this->logger?->warning('tourcheck: outbound mail event reservation failed', [
				'app' => 'tourcheck',
				'exception' => $e,
			]);
			return false;
		} catch (\Throwable $e) {
			$this->logger?->warning('tourcheck: outbound mail event reservation failed', [
				'app' => 'tourcheck',
				'exception' => $e,
			]);
			return false;
		}
	}

	private function incrementCounter(
		string $windowKind,
		string $windowKey,
		string $actorUserId,
		string $recipientHash,
		string $counterEntityType = '-',
		?int $counterEntityId = null,
	): int {
		$scopeHash = hash('sha256', implode("\x1f", [$windowKind, $windowKey, $actorUserId, $recipientHash, $counterEntityType, (string)($counterEntityId ?? 0)]));
		$now = gmdate('Y-m-d H:i:s', $this->timeFactory->getTime());

		for ($attempt = 0; $attempt < 2; $attempt++) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('tck_mail_budget')
				->set('send_count', $qb->createFunction('send_count + 1'))
				->set('updated_at', $qb->createNamedParameter($now))
				->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
			$updated = $qb->executeStatement();
			if ($updated > 0) {
				return $this->readCounter($scopeHash);
			}

			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('tck_mail_budget')
					->values([
						'scope_hash' => $qb->createNamedParameter($scopeHash),
						'actor_user_id' => $qb->createNamedParameter(mb_substr($actorUserId, 0, 64)),
						'recipient_hash' => $qb->createNamedParameter($recipientHash),
						'window_kind' => $qb->createNamedParameter($windowKind),
						'window_key' => $qb->createNamedParameter($windowKey),
						'send_count' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
						'entity_type' => $qb->createNamedParameter(mb_substr($counterEntityType !== '' ? $counterEntityType : '-', 0, 32)),
						'entity_id' => $qb->createNamedParameter($counterEntityId, $counterEntityId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
						'updated_at' => $qb->createNamedParameter($now),
					]);
				$qb->executeStatement();
				return 1;
			} catch (DBException $e) {
				if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				// Concurrent creator won; retry the atomic increment.
			}
		}

		throw new \RuntimeException('mail budget counter could not be incremented');
	}

	private function readCounter(string $scopeHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('send_count')
			->from('tck_mail_budget')
			->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : 0;
	}
}
