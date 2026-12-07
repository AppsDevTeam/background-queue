<?php

namespace Tests\Integration;

use ADT\BackgroundQueue\Entity\BackgroundJob;
use ADT\BackgroundQueue\Exception\PermanentErrorException;
use Codeception\AssertThrows;
use Codeception\Test\Unit;
use DateTime;
use DateTimeImmutable;
use ReflectionProperty;
use stdClass;
use Tests\Support\Helper\ParameterObject;
use Tests\Support\IntegrationTester;

/**
 * Serializované parametry jobu (SEC-020): unserialize smí vytvořit jen povolené třídy.
 * Čistá logika entity - nepotřebuje DB ani RabbitMQ.
 */
class BackgroundJobParametersTest extends Unit
{
	use AssertThrows;

	protected IntegrationTester $tester;

	protected function _before()
	{
		parent::_before();
		ParameterObject::$wakeups = 0;
	}

	public function testAllowedClassesRoundTrip()
	{
		$parameters = [
			'object' => new ParameterObject(['nested' => new ParameterObject('x')]),
			'dateTime' => new DateTime('2026-01-02 03:04:05'),
			'dateTimeImmutable' => new DateTimeImmutable('2026-01-02 03:04:05'),
			'scalar' => 1,
		];

		$job = (new BackgroundJob())->setParameters($parameters);

		$this->tester->assertEquals($parameters, $job->getParameters([ParameterObject::class]));
	}

	public function testJsonParametersRoundTrip()
	{
		$job = (new BackgroundJob())->setParameters(['id' => 1, 'at' => new DateTimeImmutable('2026-01-02 03:04:05')]);

		$this->tester->assertEquals(['id' => 1, 'at' => new DateTimeImmutable('2026-01-02 03:04:05')], $job->getParameters());
	}

	public function testDisallowedClassIsNotInstantiated()
	{
		$job = self::jobWithSerializedParameters(serialize(['object' => new ParameterObject('x')]));

		$this->assertThrowsWithMessage(
			PermanentErrorException::class,
			'Parameters of job 1 contain class "' . ParameterObject::class . '", which is not in allowedParameterClasses.',
			fn() => $job->getParameters()
		);
		$this->tester->assertSame(0, ParameterObject::$wakeups);
	}

	public function testDisallowedClassNestedInAllowedObjectIsRejected()
	{
		$container = new stdClass();
		$container->items = [new ParameterObject()];
		$job = self::jobWithSerializedParameters(serialize([new DateTimeImmutable(), $container]));

		$this->assertThrows(PermanentErrorException::class, fn() => $job->getParameters([stdClass::class]));
		$this->tester->assertSame(0, ParameterObject::$wakeups);
	}

	public function testMalformedPayloadIsRejected()
	{
		$job = self::jobWithSerializedParameters('O:8:"stdClass":1:{');

		$this->assertThrowsWithMessage(PermanentErrorException::class, 'Parameters of job 1 cannot be unserialized.', fn() => $job->getParameters());
	}

	private static function jobWithSerializedParameters(string $payload): BackgroundJob
	{
		$job = (new BackgroundJob())->setId(1);
		(new ReflectionProperty(BackgroundJob::class, 'parameters'))->setValue($job, $payload);
		return $job;
	}
}
