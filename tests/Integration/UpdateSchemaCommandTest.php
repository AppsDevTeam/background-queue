<?php

namespace Tests\Integration;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Console\UpdateSchemaCommand;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\IntegrationTester;

class UpdateSchemaCommandTest extends Unit
{
	private const OTHER_DATABASE = 'background-queue-other';

	protected IntegrationTester $tester;

	/**
	 * Příkaz nad druhou databází běží uvnitř příkazu nad první. Se společným zámkem by vnořený příkaz tiše skončil
	 * (exit 0) a tabulku nezaložil.
	 */
	public function testConcurrentUpdateOfOtherDatabase()
	{
		$connection = self::connection($_ENV['PROJECT_DB_DBNAME']);
		$connection->executeStatement('DROP DATABASE IF EXISTS `' . self::OTHER_DATABASE . '`');
		$connection->executeStatement('CREATE DATABASE `' . self::OTHER_DATABASE . '`');
		$otherConnection = self::connection(self::OTHER_DATABASE);

		$otherCommand = self::command(new BackgroundQueue(self::config($otherConnection)));
		$command = self::command(new class (self::config($connection), $otherCommand) extends BackgroundQueue {
			public function __construct(array $config, private readonly UpdateSchemaCommand $otherCommand)
			{
				parent::__construct($config);
			}

			public function updateSchema(): void
			{
				(new CommandTester($this->otherCommand))->execute([]);
				parent::updateSchema();
			}
		});

		try {
			$this->tester->assertSame(0, (new CommandTester($command))->execute([]));
			$this->tester->assertTrue($connection->createSchemaManager()->tablesExist([$_ENV['PROJECT_DB_TABLENAME']]));
			$this->tester->assertTrue($otherConnection->createSchemaManager()->tablesExist([$_ENV['PROJECT_DB_TABLENAME']]));
		} finally {
			$connection->executeStatement('DROP DATABASE `' . self::OTHER_DATABASE . '`');
		}
	}

	private static function command(BackgroundQueue $backgroundQueue): UpdateSchemaCommand
	{
		$command = new UpdateSchemaCommand($backgroundQueue);
		$command->setLocksDir($_ENV['PROJECT_TMP_FOLDER'] . '/locks');

		return $command;
	}

	private static function connection(string $database): Connection
	{
		return DriverManager::getConnection(BackgroundQueue::parseDsn(
			'mysql://' . $_ENV['PROJECT_DB_USER'] . ':' . $_ENV['PROJECT_DB_PASSWORD'] . '@' . $_ENV['PROJECT_DB_HOST'] . ':' . $_ENV['PROJECT_DB_PORT'] . '/' . $database
		));
	}

	private static function config(Connection $connection): array
	{
		return [
			'callbacks' => [],
			'notifyOnNumberOfAttempts' => 5,
			'tempDir' => $_ENV['PROJECT_TMP_FOLDER'],
			'connection' => $connection,
			'queue' => 'general',
			'tableName' => $_ENV['PROJECT_DB_TABLENAME'],
			'producer' => null,
			'logger' => null,
		];
	}
}
