<?php

declare(strict_types=1);

namespace OCA\TourCheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<PushOutbox> */
class PushOutboxMapper extends QBMapper
{
	public const TABLE = 'tck_push_outbox';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, PushOutbox::class);
	}

	public function findBySrc(string $srcApp, string $srcRef): ?PushOutbox
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('src_app', $qb->createNamedParameter($srcApp)))
			->andWhere($qb->expr()->eq('src_ref', $qb->createNamedParameter($srcRef)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Insert-or-return-existing by (src_app,src_ref). Idempotent.
	 */
	public function insertPending(string $srcApp, string $srcRef, string $payloadJson, int $now): PushOutbox
	{
		$existing = $this->findBySrc($srcApp, $srcRef);
		if ($existing !== null) {
			return $existing;
		}
		$row = new PushOutbox();
		$row->setSrcApp($srcApp);
		$row->setSrcRef($srcRef);
		$row->setPayloadJson($payloadJson);
		$row->setStatus(PushOutbox::STATUS_PENDING);
		$row->setAttempts(0);
		$row->setLastError(null);
		$row->setCreatedAt($now);
		$row->setUpdatedAt($now);
		try {
			return $this->insert($row);
		} catch (\Throwable $e) {
			$again = $this->findBySrc($srcApp, $srcRef);
			if ($again !== null) {
				return $again;
			}
			throw $e;
		}
	}

	/** Seconds after which a claimed ('processing') row may be reclaimed. */
	public const CLAIM_STALE_SECONDS = 900;

	/** @return list<PushOutbox> */
	public function findRetryable(int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->orX(
				$qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING)),
				$qb->expr()->andX(
					$qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PROCESSING)),
					$qb->expr()->lt('updated_at', $qb->createNamedParameter(time() - self::CLAIM_STALE_SECONDS, IQueryBuilder::PARAM_INT)),
				),
			))
			->orderBy('updated_at', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * CAS-claim a row for one drain attempt: pending → processing (or reclaim
	 * a stale processing row). Returns false on a lost race so the caller
	 * skips instead of double-pushing (FM-05 AC-2).
	 */
	public function claimForDrain(PushOutbox $row, int $now): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('status', $qb->createNamedParameter(PushOutbox::STATUS_PROCESSING))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING)),
				$qb->expr()->andX(
					$qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PROCESSING)),
					$qb->expr()->lt('updated_at', $qb->createNamedParameter($now - self::CLAIM_STALE_SECONDS, IQueryBuilder::PARAM_INT)),
				),
			));
		return $qb->executeStatement() > 0;
	}

	/**
	 * Manual retry (FM-02): flip a terminally failed row back to pending so
	 * the next drain attempts it again. Enqueue-only — never pushes inline.
	 * CAS on status='failed' keeps concurrent retries idempotent.
	 */
	public function requeueFailed(string $srcApp, string $srcRef, int $now): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING))
			->set('attempts', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('last_error', $qb->createNamedParameter(null))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('src_app', $qb->createNamedParameter($srcApp)))
			->andWhere($qb->expr()->eq('src_ref', $qb->createNamedParameter($srcRef)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_FAILED)));
		return $qb->executeStatement() > 0;
	}

	/** Requeue every failed row of one producer app. Returns rows flipped. */
	public function requeueAllFailed(string $srcApp, int $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING))
			->set('attempts', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('last_error', $qb->createNamedParameter(null))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('src_app', $qb->createNamedParameter($srcApp)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_FAILED)));
		return $qb->executeStatement();
	}

	public function markDone(PushOutbox $row, int $now): void
	{
		$row->setStatus(PushOutbox::STATUS_DONE);
		$row->setLastError(null);
		$row->setUpdatedAt($now);
		$this->update($row);
	}

	public function markFailed(PushOutbox $row, string $code, int $now, bool $terminal): void
	{
		$row->setStatus($terminal ? PushOutbox::STATUS_FAILED : PushOutbox::STATUS_PENDING);
		$row->setAttempts($row->getAttempts() + 1);
		$row->setLastError(mb_substr($code, 0, 190));
		$row->setUpdatedAt($now);
		$this->update($row);
	}

	public function countRetryable(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from(self::TABLE)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING)));
		$res = $qb->executeQuery();
		$cnt = (int)($res->fetchOne() ?? 0);
		$res->closeCursor();
		return $cnt;
	}

	public function countByStatus(string $status): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))->from(self::TABLE)
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$res = $qb->executeQuery();
		$cnt = (int)($res->fetchOne() ?? 0);
		$res->closeCursor();
		return $cnt;
	}
}
