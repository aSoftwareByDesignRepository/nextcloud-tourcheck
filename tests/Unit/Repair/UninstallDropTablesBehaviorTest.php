<?php

declare(strict_types=1);

namespace OCA\TourCheck\Tests\Unit\Repair;

use OCA\TourCheck\Repair\SchemaTableCatalog;
use OCA\TourCheck\Repair\UninstallDropTables;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class UninstallDropTablesBehaviorTest extends TestCase
{
	private IDBConnection&MockObject $connection;
	private IConfig&MockObject $config;
	private IRootFolder&MockObject $rootFolder;
	private IOutput&MockObject $output;

	protected function setUp(): void
	{
		parent::setUp();
		$this->connection = $this->createMock(IDBConnection::class);
		$this->config = $this->createMock(IConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->output = $this->createMock(IOutput::class);
	}

	public function testDisablePathPreservesDataAndClearsLegacyPassKey(): void
	{
		$this->config->expects(self::once())
			->method('deleteAppValue')
			->with(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);
		$this->connection->expects(self::never())->method('executeStatement');
		$this->config->expects(self::never())->method('deleteAppValues');

		$step = new UninstallDropTables($this->connection, $this->config, $this->rootFolder);
		$step->run($this->output);
	}

	public function testDoubleDisableIsIdempotent(): void
	{
		$this->config->expects(self::exactly(2))
			->method('deleteAppValue')
			->with(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);
		$this->connection->expects(self::never())->method('executeStatement');
		$this->config->expects(self::never())->method('deleteAppValues');

		$step = new UninstallDropTables($this->connection, $this->config, $this->rootFolder);
		$step->run($this->output);
		$step->run($this->output);
	}

	public function testDisableClearsStaleLegacyPassCounterWithoutDropping(): void
	{
		// Upgrades from the old two-pass implementation may leave uninstall_repair_pass = 1.
		$this->config->method('getAppValue')->willReturn('1');
		$this->config->expects(self::once())
			->method('deleteAppValue')
			->with(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);
		$this->connection->expects(self::never())->method('executeStatement');
		$this->config->expects(self::never())->method('deleteAppValues');

		$step = new UninstallDropTables($this->connection, $this->config, $this->rootFolder);
		$step->run($this->output);
	}

	public function testDropAllTablesAndClearsMetadata(): void
	{
		$this->config->expects(self::never())->method('deleteAppValue');

		$this->connection->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_SQLITE);
		$this->connection->method('tableExists')->willReturn(false);

		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$qb->method('delete')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$expr->method('eq')->willReturn('app = :app');
		$qb->method('createNamedParameter')->willReturn(UninstallDropTables::APP_ID);
		$qb->expects(self::once())->method('executeStatement')->willReturn(1);
		$this->connection->method('getQueryBuilder')->willReturn($qb);

		$this->config->expects(self::once())
			->method('deleteAppValues')
			->with(UninstallDropTables::APP_ID);

		$this->config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = ''): mixed => $key === 'instanceid' ? '' : $default,
		);
		$this->rootFolder->expects(self::never())->method('get');

		$step = new UninstallDropTables($this->connection, $this->config, $this->rootFolder);
		// Access the private test-only path without ReflectionMethod::setAccessible()
		// (PHP 8.5 deprecates setAccessible()).
		\Closure::bind(
			function (IOutput $output): void {
				$this->dropAllTablesAndMetadata($output);
			},
			$step,
			UninstallDropTables::class,
		)($this->output);
	}

	/**
	 * FM-05-F16-AC7 (conveyor): the removal path really drops
	 * `tck_push_outbox` — proven against a real throwaway SQLite schema
	 * via Doctrine DBAL, never against the shared dev instance. The
	 * IDBConnection mock delegates tableExists/executeStatement to the
	 * DBAL connection; only the migrations-delete query builder and
	 * config/root-folder stay mocked (as in the test above).
	 */
	public function testSqliteThrowawaySchemaDropsPushOutboxTable(): void
	{
		if (!class_exists(\Doctrine\DBAL\DriverManager::class) || !extension_loaded('pdo_sqlite')) {
			$this->markTestSkipped('Real Doctrine DBAL + pdo_sqlite required (in-container run)');
		}
		$this->assertContains('tck_push_outbox', UninstallDropTables::TABLES);
		$this->assertContains('tck_push_outbox', SchemaTableCatalog::EXPECTED_TABLES);

		$dbal = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
		try {
			$dbal->executeStatement('CREATE TABLE oc_tck_push_outbox (id INTEGER PRIMARY KEY, src_ref VARCHAR(190))');
			$dbal->executeStatement("INSERT INTO oc_tck_push_outbox (id, src_ref) VALUES (1, 'cnvb3-uninstall-probe')");
			$dbal->executeStatement('CREATE TABLE oc_cnvb3_keep (id INTEGER PRIMARY KEY)');
			$tableCount = static fn (string $name): int => (int)$dbal->executeQuery(
				"SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
				[$name],
			)->fetchOne();
			$this->assertSame(1, $tableCount('oc_tck_push_outbox'), 'precondition: throwaway outbox exists');

			$this->connection->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_SQLITE);
			$this->connection->method('tableExists')->willReturnCallback(
				static fn (string $table): bool => (int)$dbal->executeQuery(
					"SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
					['oc_' . $table],
				)->fetchOne() > 0,
			);
			$this->connection->method('executeStatement')->willReturnCallback(
				static fn (string $sql, ...$rest): int => $dbal->executeStatement($sql),
			);

			$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
			$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
			$qb->method('delete')->willReturnSelf();
			$qb->method('where')->willReturnSelf();
			$qb->method('expr')->willReturn($expr);
			$expr->method('eq')->willReturn('app = :app');
			$qb->method('createNamedParameter')->willReturn(UninstallDropTables::APP_ID);
			$qb->expects(self::once())->method('executeStatement')->willReturn(1);
			$this->connection->method('getQueryBuilder')->willReturn($qb);

			$this->config->expects(self::once())->method('deleteAppValues')
				->with(UninstallDropTables::APP_ID);
			$this->config->method('getSystemValue')->willReturnCallback(
				static fn (string $key, mixed $default = ''): mixed => match ($key) {
					'dbtableprefix' => 'oc_',
					'instanceid' => '',
					default => $default,
				},
			);
			$this->rootFolder->expects(self::never())->method('get');

			$step = new UninstallDropTables($this->connection, $this->config, $this->rootFolder);
			\Closure::bind(
				function (IOutput $output): void {
					$this->dropAllTablesAndMetadata($output);
				},
				$step,
				UninstallDropTables::class,
			)($this->output);

			$this->assertSame(0, $tableCount('oc_tck_push_outbox'), 'AC7: oc_tck_push_outbox dropped by removal path');
			$this->assertSame(1, $tableCount('oc_cnvb3_keep'), 'control table outside the drop list survives');
		} finally {
			$dbal->close();
		}
	}
}
