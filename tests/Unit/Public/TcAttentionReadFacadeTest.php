<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Public;

use OCA\TourCheck\Db\PushOutboxMapper;
use OCA\TourCheck\Public\TcAttentionReadFacade;
use OCA\TourCheck\Service\AccessControlService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TcAttentionReadFacadeTest extends TestCase
{
	private function facade(PushOutboxMapper $outbox, bool $isAdmin, ?IUser $user): TcAttentionReadFacade
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn($isAdmin);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		return new TcAttentionReadFacade($outbox, $access, $users, $this->createMock(LoggerInterface::class));
	}

	public function testUnknownUserGetsNothing(): void
	{
		$f = $this->facade($this->createMock(PushOutboxMapper::class), true, null);
		$this->assertSame([], $f->itemsForActor('ghost'));
	}

	public function testNonAdminGetsNothing(): void
	{
		$outbox = $this->createMock(PushOutboxMapper::class);
		$outbox->method('countByStatus')->willReturn(5);
		$f = $this->facade($outbox, false, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('driver'));
	}

	public function testAdminSeesPendingAndFailed(): void
	{
		$outbox = $this->createMock(PushOutboxMapper::class);
		$outbox->method('countByStatus')->willReturnCallback(static fn (string $s): int => $s === 'pending' ? 2 : 1);
		$f = $this->facade($outbox, true, $this->createMock(IUser::class));
		$items = $f->itemsForActor('boss');
		$this->assertCount(2, $items);
		$this->assertSame('push_pending', $items[0]['kind']);
		$this->assertSame('attention.push_pending', $items[0]['labelKey']);
		$this->assertSame('attention.push_failed', $items[1]['labelKey']);
		$this->assertSame('tourcheck.page.index', $items[0]['deepLink']);
		$this->assertSame(['kind', 'count', 'labelKey', 'severity', 'deepLink', 'viewCount'], array_keys($items[0]));
	}

	public function testZeroStateIsEmpty(): void
	{
		$outbox = $this->createMock(PushOutboxMapper::class);
		$outbox->method('countByStatus')->willReturn(0);
		$f = $this->facade($outbox, true, $this->createMock(IUser::class));
		$this->assertSame([], $f->itemsForActor('boss'));
	}
}
