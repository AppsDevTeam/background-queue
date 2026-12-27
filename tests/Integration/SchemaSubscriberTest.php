<?php

namespace Tests\Integration;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Broker\Dbal\Manager;
use ADT\BackgroundQueue\Doctrine\SchemaSubscriber;
use Codeception\AssertThrows;
use Codeception\Test\Unit;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use Tests\Support\Helper\QueueTable;
use Tests\Support\IntegrationTester;

class SchemaSubscriberTest extends Unit
{
	use AssertThrows;

	protected IntegrationTester $tester;

	public function testAddsQueueTablesToOrmSchema()
	{
		$connection = self::connection();
		$table = $_ENV['PROJECT_DB_TABLENAME'];

		$schema = self::ormSchema($connection, new SchemaSubscriber(self::backgroundQueue($connection)));
		$this->tester->assertTrue($schema->hasTable($table));
		$this->tester->assertFalse($schema->hasTable(Manager::getControlTableName($table)));

		$schema = self::ormSchema($connection, new SchemaSubscriber(self::backgroundQueue($connection), withControlTable: true));
		$this->tester->assertTrue($schema->hasTable($table));
		$this->tester->assertTrue($schema->hasTable(Manager::getControlTableName($table)));
	}

	/**
	 * Tabulka z migrace se musí po načtení z databáze shodovat s definicí, jinak by ji každý další
	 * migrations:diff měnil znovu.
	 */
	public function testOrmSchemaMatchesCreatedTable()
	{
		$connection = self::connection();
		$connection->executeStatement('DROP TABLE IF EXISTS ' . $_ENV['PROJECT_DB_TABLENAME']);
		$backgroundQueue = self::backgroundQueue($connection);
		QueueTable::create($connection, $backgroundQueue);

		$schemaManager = $connection->createSchemaManager();
		$diff = $schemaManager->createComparator()->compareTables(
			$schemaManager->introspectTable($_ENV['PROJECT_DB_TABLENAME']),
			self::ormSchema($connection, new SchemaSubscriber($backgroundQueue))->getTable($_ENV['PROJECT_DB_TABLENAME'])
		);
		$this->tester->assertSame([], $connection->getDatabasePlatform()->getAlterTableSQL($diff));
	}

	public function testEntityMappedToQueueTableFails()
	{
		$connection = self::connection();
		$schema = new Schema();
		$schema->createTable($_ENV['PROJECT_DB_TABLENAME'])->addColumn('id', 'integer');

		$this->assertThrows(LogicException::class, function () use ($connection, $schema) {
			(new SchemaSubscriber(self::backgroundQueue($connection)))
				->postGenerateSchema(new GenerateSchemaEventArgs(self::entityManager($connection, new EventManager()), $schema));
		});
	}

	public function testQueueInOtherDatabaseIsSkipped()
	{
		$otherDatabase = DriverManager::getConnection(['dbname' => 'other'] + BackgroundQueue::parseDsn(self::getDsn()));

		$schema = new Schema();
		(new SchemaSubscriber(self::backgroundQueue(self::connection())))
			->postGenerateSchema(new GenerateSchemaEventArgs(self::entityManager($otherDatabase, new EventManager()), $schema));
		$this->tester->assertFalse($schema->hasTable($_ENV['PROJECT_DB_TABLENAME']));
	}

	private static function ormSchema(Connection $connection, SchemaSubscriber $subscriber): Schema
	{
		$eventManager = new EventManager();
		$eventManager->addEventSubscriber($subscriber);

		return (new SchemaTool(self::entityManager($connection, $eventManager)))->getSchemaFromMetadata([]);
	}

	private static function entityManager(Connection $connection, EventManager $eventManager): EntityManager
	{
		$config = new Configuration();
		$config->setMetadataDriverImpl(new AttributeDriver([]));
		$config->setProxyDir($_ENV['PROJECT_TMP_FOLDER']);
		$config->setProxyNamespace('Proxies');

		return new EntityManager($connection, $config, $eventManager);
	}

	private static function backgroundQueue(Connection $connection): BackgroundQueue
	{
		return new BackgroundQueue([
			'callbacks' => [],
			'notifyOnNumberOfAttempts' => 5,
			'tempDir' => $_ENV['PROJECT_TMP_FOLDER'],
			'connection' => $connection,
			'queue' => 'general',
			'tableName' => $_ENV['PROJECT_DB_TABLENAME'],
			'producer' => null,
			'logger' => null,
		]);
	}

	private static function connection(): Connection
	{
		return DriverManager::getConnection(BackgroundQueue::parseDsn(self::getDsn()));
	}

	private static function getDsn(): string
	{
		return 'mysql://' . $_ENV['PROJECT_DB_USER'] . ':' . $_ENV['PROJECT_DB_PASSWORD'] . '@' . $_ENV['PROJECT_DB_HOST'] . ':' . $_ENV['PROJECT_DB_PORT'] . '/' . $_ENV['PROJECT_DB_DBNAME'];
	}
}
