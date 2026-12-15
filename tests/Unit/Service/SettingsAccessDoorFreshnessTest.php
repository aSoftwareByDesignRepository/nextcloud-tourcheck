<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Service;

use OCA\TourCheck\Constants;
use OCA\TourCheck\Service\SettingsService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class SettingsAccessDoorFreshnessTest extends TestCase
{
	private function serviceForRows(array $rows, IConfig $config): SettingsService
	{
		$db = $this->createMock(IDBConnection::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb->method('expr')->willReturn($expr);
		foreach (['select', 'from', 'where', 'andWhere'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnOnConsecutiveCalls(...array_merge($rows, [false]));
		$qb->method('executeQuery')->willReturn($result);
		$db->method('getQueryBuilder')->willReturn($qb);
		return new SettingsService($config, $db);
	}

	public function testDatabaseDoorWinsOverStaleConfigCache(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('open');
		$svc = $this->serviceForRows([
			['configkey' => Constants::CONFIG_ACCESS_MODE, 'configvalue' => 'restricted'],
			['configkey' => Constants::CONFIG_ALLOWED_USERS, 'configvalue' => '["worker1"]'],
			['configkey' => Constants::CONFIG_ALLOWED_GROUPS, 'configvalue' => '["crew"]'],
			['configkey' => Constants::CONFIG_APP_ADMINS, 'configvalue' => '["admin1"]'],
		], $config);

		self::assertSame('restricted', $svc->getAccessMode());
		self::assertSame(['worker1'], $svc->getAllowedUsers());
		self::assertSame(['crew'], $svc->getAllowedGroups());
		self::assertSame(['admin1'], $svc->getAppAdmins());
	}

	public function testUnknownStoredModeFailsClosed(): void
	{
		$config = $this->createMock(IConfig::class);
		$svc = $this->serviceForRows([
			['configkey' => Constants::CONFIG_ACCESS_MODE, 'configvalue' => 'corrupt'],
		], $config);
		self::assertSame('restricted', $svc->getAccessMode());
	}

	public function testAbsentRowsDefaultToOpenDoorWithEmptyLists(): void
	{
		$config = $this->createMock(IConfig::class);
		$svc = $this->serviceForRows([], $config);
		self::assertSame('open', $svc->getAccessMode());
		self::assertSame([], $svc->getAllowedUsers());
		self::assertSame([], $svc->getAllowedGroups());
		self::assertSame([], $svc->getAppAdmins());
	}
}
