<?php

namespace Tests\Support\Helper;

use ADT\BackgroundQueue\BackgroundQueue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;

/**
 * Tabulka jobů podle definice knihovny - v projektu ji zakládají migrace.
 */
class QueueTable
{
	public static function create(Connection $connection, BackgroundQueue $backgroundQueue): void
	{
		$schemaManager = $connection->createSchemaManager();
		if ($schemaManager->tablesExist([$backgroundQueue->getTableName()])) {
			return;
		}

		$schema = new Schema([], [], $schemaManager->createSchemaConfig());
		$backgroundQueue->addTableToSchema($schema);
		foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
			$connection->executeStatement($sql);
		}
	}
}
