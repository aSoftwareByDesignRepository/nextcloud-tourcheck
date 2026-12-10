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

	/** @return list<PushOutbox> */
	public function findRetryable(int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING)))
			->orderBy('updated_at', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Claim a pending row for a drain attempt (CAS). Returns false if lost race.
	 */
	public function claimForDrain(PushOutbox $row, int $now): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(PushOutbox::STATUS_PENDING)));
		return $qb->executeStatement() > 0;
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
