<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Db\PushOutbox;
use OCA\TourCheck\Db\PushOutboxMapper;
use OCA\TourCheck\Service\PushOutboxService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-05 (TC F16 outbox): lost CAS claim skips, dedupe on done rows,
 * sibling-absent marks failed (evidence already committed), manual retry
 * is enqueue-only.
 */
final class PushOutboxServiceTest extends TestCase
{
	private function timeFactory(): ITimeFactory
	{
		$t = $this->createMock(ITimeFactory::class);
		$t->method('getTime')->willReturn(1760000000);
		return $t;
	}

	private function service(PushOutboxMapper $mapper, bool $azcEnabled): PushOutboxService
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn($azcEnabled);
		return new PushOutboxService($apps, $mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
	}

	private function row(string $status = PushOutbox::STATUS_PENDING, int $attempts = 0): PushOutbox
	{
		$row = new PushOutbox();
		$row->setId(3);
		$row->setSrcApp('tourcheck');
		$row->setSrcRef('evt:99');
		$row->setPayloadJson('{"actorUid":"worker","startTs":1760000000,"endTs":null,"sourceApp":"tourcheck","sourceRef":"evt:99"}');
		$row->setStatus($status);
		$row->setAttempts($attempts);
		return $row;
	}

	public function testLostClaimSkipsWithoutPushing(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->method('claimForDrain')->willReturn(false);
		$mapper->method('findBySrc')->willReturn($this->row(PushOutbox::STATUS_PROCESSING));
		$mapper->expects($this->never())->method('markDone');
		$mapper->expects($this->never())->method('markFailed');
		$this->assertSame('skipped', $this->service($mapper, true)->pushRow($this->row()));
	}

	public function testLostClaimButAlreadyDoneIsOk(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->method('claimForDrain')->willReturn(false);
		$mapper->method('findBySrc')->willReturn($this->row(PushOutbox::STATUS_DONE));
		$this->assertSame('ok', $this->service($mapper, true)->pushRow($this->row()));
	}

	public function testSiblingAbsentMarksFailed(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->method('claimForDrain')->willReturn(true);
		$mapper->expects($this->once())->method('markFailed')
			->with($this->anything(), 'sibling_unavailable', 1760000000, false);
		$this->assertSame('failed', $this->service($mapper, false)->pushRow($this->row()));
	}

	public function testStageAndPushDedupesDoneRow(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->method('insertPending')->willReturn($this->row(PushOutbox::STATUS_DONE));
		$mapper->expects($this->never())->method('claimForDrain');
		$payload = ['actorUid' => 'worker', 'startTs' => 1760000000, 'endTs' => null, 'sourceApp' => 'tourcheck', 'sourceRef' => 'evt:99'];
		$this->assertSame('ok', $this->service($mapper, true)->stageAndPush($payload));
	}

	public function testRetryFailedDelegatesEnqueueOnly(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->expects($this->once())->method('requeueFailed')
			->with('tourcheck', 'evt:99', 1760000000)->willReturn(true);
		$mapper->expects($this->never())->method('claimForDrain');
		$svc = $this->service($mapper, true);
		$this->assertTrue($svc->retryFailed('tourcheck', 'evt:99'));
		$this->assertFalse($svc->retryFailed('', 'evt:99'));
		$this->assertFalse($svc->retryFailed('tourcheck', ''));
	}

	public function testDrainMarksExhaustedRowTerminal(): void
	{
		$mapper = $this->createMock(PushOutboxMapper::class);
		$mapper->method('findRetryable')->willReturn([$this->row(PushOutbox::STATUS_PENDING, 20)]);
		$mapper->expects($this->once())->method('markFailed');
		$this->assertSame(0, $this->service($mapper, true)->drain());
	}
}
