<?php

/**
 * Fixtura pro ConsumerControlQueueTest.
 *
 * Spustí reálného PhpAmqpLib konzumera proti RabbitMQ. Jakmile ze své řídicí fronty dostane SHUTDOWN
 * zprávu, ukončí se kódem Producer::NICE_SHUTDOWN_EXIT_CODE; na DIE se ukončí kódem 0. Skript běží
 * jako samostatný proces právě proto, že exit() v konzumeru by jinak ukončil i celý test runner -
 * jedině subprocess umožní exit kód odchytit a ověřit.
 *
 * Argumenty:
 *   $argv[1] = název základní fronty (musí sedět s frontou, do které test pošle řídicí zprávu)
 *   $argv[2] = label konzumera (volitelný; s ním konzumer čte vlastní řídicí frontu "<queue>_0_<label>";
 *              prázdný řetězec = bez labelu)
 *   $argv[3] = leaderFile (volitelný; s ním konzumer bere joby jen když soubor obsahuje `1`, viz Leader;
 *              leaderStartDelay = 0, aby test nečekal)
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Broker\PhpAmqpLib\Consumer;
use ADT\BackgroundQueue\Broker\PhpAmqpLib\Manager;
use Doctrine\DBAL\DriverManager;
use Tests\Support\Helper\DbalRecorder;

$queue = $argv[1];
$label = ($argv[2] ?? '') !== '' ? $argv[2] : null;
$leaderFile = $argv[3] ?? null;

$manager = new Manager(
	[
		'host' => $_ENV['PROJECT_RABBITMQ_HOST'],
		'port' => $_ENV['PROJECT_RABBITMQ_PORT'],
		'user' => $_ENV['PROJECT_RABBITMQ_USER'],
		'password' => $_ENV['PROJECT_RABBITMQ_PASSWORD'],
	],
	['arguments' => []]
);

$dsn = 'mysql://' . $_ENV['PROJECT_DB_USER'] . ':' . $_ENV['PROJECT_DB_PASSWORD'] . '@' . $_ENV['PROJECT_DB_HOST'] . ':' . $_ENV['PROJECT_DB_PORT'] . '/' . $_ENV['PROJECT_DB_DBNAME'];

DbalRecorder::$file = $_ENV['PROJECT_TMP_FOLDER'] . '/amqp-worker-processed';

$backgroundQueue = new BackgroundQueue([
	'callbacks' => [
		'recordSlowly' => [new DbalRecorder(), 'recordSlowly'],
	],
	'tableName' => 'consumer_worker_test',
	'queue' => $queue,
	'priorities' => [10],
	'connection' => DriverManager::getConnection(BackgroundQueue::parseDsn($dsn)),
	'logger' => null,
	'producer' => null,
	'leaderFile' => $leaderFile,
	'leaderStartDelay' => 0,
]);

$consumer = new Consumer($manager, $backgroundQueue);

// Nekonečná consume smyčka; řídicí zpráva ji ukončí přes die() / exit(NICE_SHUTDOWN_EXIT_CODE).
$consumer->consume($queue, [10], $label);
$backgroundQueue->getStopSignal()->exitIfRequested();
