<?php

declare(strict_types=1);

namespace OCA\TourCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1011Date20261208000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Offline-checklist provenance (mobile spec offline-checklist-capture):
		// the client marks events whose Capture form was populated from the
		// on-device resolve cache rather than a live server response. Advisory
		// metadata only — stored verbatim, never consulted by grading paths.
		if ($schema->hasTable('tck_event')) {
			$table = $schema->getTable('tck_event');
			if (!$table->hasColumn('offline_resolved')) {
				$table->addColumn('offline_resolved', Types::SMALLINT, ['notnull' => false, 'default' => 0]);
			}
		}

		return $schema;
	}
}
