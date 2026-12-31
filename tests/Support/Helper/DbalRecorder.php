<?php

namespace Tests\Support\Helper;

use ADT\BackgroundQueue\Exception\TemporaryErrorException;

/**
 * Callbacky pro DbalBrokerTest a fixturu dbalConsumerWorker.php (callback fronty musí být
 * callable v poli, closure knihovna nebere).
 */
class DbalRecorder
{
	/** @var string[] pořadí značek zpracovaných v tomto procesu */
	public static array $processOrder = [];

	/** Je-li nastaveno, značka se navíc připíše do souboru (konzumer v samostatném procesu) */
	public static ?string $file = null;

	public function record(string $mark): void
	{
		self::$processOrder[] = $mark;
		if (self::$file) {
			file_put_contents(self::$file, $mark . "\n", FILE_APPEND);
		}
	}

	/**
	 * Job rozdělaný tak dlouho, aby ho test stihl zastihnout signálem.
	 */
	public function recordSlowly(string $mark): void
	{
		$this->record("$mark start");
		$end = microtime(true) + 2;
		while (microtime(true) < $end) {
			usleep(50000);
		}
		$this->record("$mark end");
	}

	public function fail(): void
	{
		throw new TemporaryErrorException('try again');
	}

	/** @var array<string, int> kolikrát už failOnce() pro danou značku běžel */
	public static array $failOnceAttempts = [];

	/**
	 * První běh selže dočasně, druhý projde (a zapíše značku) - blokuje serialGroup jen na jeden pokus.
	 */
	public function failOnce(string $mark): void
	{
		self::$failOnceAttempts[$mark] = (self::$failOnceAttempts[$mark] ?? 0) + 1;
		if (self::$failOnceAttempts[$mark] === 1) {
			throw new TemporaryErrorException('first attempt fails');
		}
		$this->record($mark);
	}

	/** @var ParameterObject[] objekty, které dostal recordObjectFailOnce(), po bězích */
	public static array $objects = [];

	/**
	 * Jako failOnce(), jen s objektem v parametrech (ty se ukládají přes serialize()).
	 */
	public function recordObjectFailOnce(ParameterObject $object): void
	{
		self::$objects[] = $object;
		if (count(self::$objects) === 1) {
			throw new TemporaryErrorException('first attempt fails');
		}
	}
}
