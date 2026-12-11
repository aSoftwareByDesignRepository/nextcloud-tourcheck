<?php

declare(strict_types=1);

namespace OCA\TourCheck\Public;

use OCA\TourCheck\Db\PushOutboxMapper;
use OCA\TourCheck\Service\AccessControlService;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** FM-01 attention facade for TourCheck (F16 outbox failures/pending). */
class TcAttentionReadFacade
{
	public const FACADE_VERSION = 1;
	public const APP_ID = 'tourcheck';

	public function __construct(
		private readonly PushOutboxMapper $outbox,
		private readonly AccessControlService $access,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}> */
	public function itemsForActor(string $actorUid): array
	{
		if ($actorUid === '' || $this->userManager->get($actorUid) === null) {
			return [];
		}
		try {
			if (!$this->access->isAppAdmin($actorUid)) {
				return [];
			}
		} catch (\Throwable $e) {
			$this->logger->debug('check.attention: TC access check failed', ['error' => $e->getMessage()]);
			return [];
		}
		$items = [];
		$pending = $this->countSafely('outbox-pending', fn (): int => $this->outbox->countByStatus('pending'));
		if ($pending > 0) {
			$items[] = $this->item('push_pending', $pending, 'attention.push_pending', 'tourcheck.page.index');
		}
		$failed = $this->countSafely('outbox-failed', fn (): int => $this->outbox->countByStatus('failed'));
		if ($failed > 0) {
			$items[] = $this->item('push_failed', $failed, 'attention.push_failed', 'tourcheck.page.index');
		}
		return $items;
	}

	/** @return array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int} */
	private function item(string $kind, int $count, string $labelKey, string $deepLink): array
	{
		return [
			'kind' => $kind,
			'count' => $count,
			'labelKey' => $labelKey,
			'severity' => 'warn',
			'deepLink' => $deepLink,
			'viewCount' => 0,
		];
	}

	private function countSafely(string $queue, callable $fn): int
	{
		try {
			return max(0, (int)$fn());
		} catch (\Throwable $e) {
			$this->logger->warning('check.attention: TC counter failed', ['queue' => $queue, 'error' => $e->getMessage()]);
			return 0;
		}
	}
}
