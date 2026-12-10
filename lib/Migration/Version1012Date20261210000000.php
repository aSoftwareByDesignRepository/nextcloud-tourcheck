<?php

declare(strict_types=1);

namespace OCA\TourCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FM-05 (conveyor S1/S3): durable outbox for cross-app writes.
 * Stores pending/failed push attempts so a sibling outage never loses a write.
 */
class Version1012Date20261210000000 extends SimpleMigrationStep
{
	public const TABLE = 'tck_push_outbox';

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return null;
		}

		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('src_app', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('src_ref', Types::STRING, ['notnull' => true, 'length' => 190]);
		$table->addColumn('payload_json', Types::TEXT, ['notnull' => true]);
		$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'pending']);
		$table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		$table->addColumn('last_error', Types::STRING, ['notnull' => false, 'length' => 190]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['src_app', 'src_ref'], 'tck_pob_src_uq');
		$table->addIndex(['status', 'updated_at'], 'tck_pob_status_idx');

		return $schema;
	}
}
