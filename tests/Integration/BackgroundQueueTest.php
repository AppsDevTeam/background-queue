<?php

namespace Tests\Integration;

use Codeception\AssertThrows;
use Doctrine\DBAL\Schema\SchemaException;
use Tests\Support\Helper\OnErrorException;
use Tests\Support\Helper\Logger;
use Tests\Support\Helper\Mailer;
use Tests\Support\Helper\ParameterObject;
use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Entity\BackgroundJob;
use ADT\BackgroundQueue\Entity\Enums\ModeEnum;
use ADT\BackgroundQueue\Exception\JobNotFoundException;
use ADT\BackgroundQueue\Middleware\BackgroundQueueMiddleware;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Exception;
use Tests\Support\Helper\Producer;
use Tests\Support\IntegrationTester;
use ReflectionException;
use Throwable;

class BackgroundQueueTest extends Unit
{
	use AssertThrows;

	protected IntegrationTester $tester;

	private static ?Producer $producer = null;

	protected function _before()
	{
		parent::_before();
		Mailer::reset();
		self::clear();
	}

	protected function _after()
	{
		// Trigger z failWrites(). Mezi testy ho uklidí DROP TABLE v clear() (MySQL maže triggery
		// spolu s tabulkou), po posledním testu běhu by ale na testovací tabulce zůstal viset.
		self::rawConnection()->executeStatement('DROP TRIGGER IF EXISTS bq_test_deadlock');
		parent::_after();
	}

	public function publishProvider(): array
	{
		return [
			'no delay; no producer; no waiting queue' => [
				'availableAt' => false,
				'producer' => false,
				'waitingQueue' => false,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => null
			],
			'no delay; producer; no waiting queue' => [
				'availableAt' => false,
				'producer' => true,
				'waitingQueue' => false,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => 'general'
			],
			'no delay; producer; waiting queue' => [
				'availableAt' => false,
				'producer' => true,
				'waitingQueue' => true,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => 'general'
			],
			'delay; no producer; no waiting queue' => [
				'availableAt' => true,
				'producer' => false,
				'waitingQueue' => false,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => null
			],
			'delay; producer; no waiting queue' => [
				'availableAt' => true,
				'producer' => true,
				'waitingQueue' => false,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => 'general',
			],
			'delay; producer; waiting queue' => [
				'availableAt' => true,
				'producer' => true,
				'waitingQueue' => true,
				'expectedState' => BackgroundJob::STATE_READY,
				'expectedQueue' => 'general',
			],
		];
	}

	/**
	 * @dataProvider publishProvider
	 * @throws Exception
	 */
	public function testPublish(bool $availableAt, bool $producer, bool $waitingQueue, $expectedState, ?string $expectedQueue)
	{
		$backgroundQueue = self::getBackgroundQueue($producer, $waitingQueue);
		$backgroundQueue->publish('process', null, null, null, ModeEnum::NORMAL, $availableAt ? 3600000 : null);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertEquals($expectedState, $backgroundJobs[0]->getState(), 'state');
		if ($expectedQueue) {
			$this->tester->assertEquals(1, self::$producer->getMessageCount($expectedQueue), 'queue');
		}
	}

	public function getEntityProvider(): array
	{
		return [
			'no producer' => [
				'producer' => false,
				'waitingQueue' => false,
				'expectedException' => true,
				'expectedQueue' => null
			],
			'producer, no waiting queue' => [
				'producer' => true,
				'waitingQueue' => false,
				'expectedException' => true,
				'expectedQueue' => null
			],
			'producer, waiting queue' => [
				'producer' => true,
				'waitingQueue' => true,
				'expectedException' => true,
				'expectedQueue' => null
			]
		];
	}

	/**
	 * @dataProvider getEntityProvider
	 * @throws ReflectionException
	 * @throws SchemaException
	 * @throws \Doctrine\DBAL\Exception
	 */
	public function testGetEntity(bool $producer, bool $waitingQueue, bool $expectedException, ?string $expectedQueue)
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);
		$method = $reflectionClass->getMethod('getEntity');
		$method->setAccessible(true);

		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('process');

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);

		$backgroundQueue = self::getBackgroundQueue($producer, $waitingQueue, true);

		$this->tester->assertEquals($backgroundJobs[0], $method->invoke($backgroundQueue, $backgroundJobs[0]->getId()));

		$this->assertThrows(JobNotFoundException::class, function () use ($method, $backgroundQueue, $backgroundJobs) {
			$method->invoke($backgroundQueue, $backgroundJobs[0]->getId() - 1);
		});

		if ($expectedException) {
			$this->assertThrows(JobNotFoundException::class, function () use ($method, $backgroundQueue, $backgroundJobs) {
				$method->invoke($backgroundQueue, $backgroundJobs[0]->getId() + 1);
			});
		} else {
			$method->invoke($backgroundQueue, $backgroundJobs[0]->getId() + 1);
		}

		if ($expectedQueue) {
			$this->tester->assertEquals(1, self::$producer->getMessageCount($expectedQueue), 'queue');
		}
	}

	public function processProvider(): array
	{
		return [
			'process' => [
				'callback' => 'process',
				'expectedState' => BackgroundJob::STATE_FINISHED,
			],
			'process with temporary error' => [
				'callback' => 'processWithTemporaryError',
				'expectedState' => BackgroundJob::STATE_TEMPORARILY_FAILED,
			],
			'process with permanent error' => [
				'callback' => 'processWithPermanentError',
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
			],
			'process with waiting exception' => [
				'callback' => 'processWithWaitingException',
				'expectedState' => BackgroundJob::STATE_FINISHED,
			],
			'process with type error' => [
				'callback' => 'processWithTypeError',
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
			],
			// Nasledujici tri jsou Error, ale ne TypeError. Driv propadaly do vetve pro
			// opakovatelne chyby, takze se job s chybou v kodu zkousel donekonecna.
			'process with unknown named parameter' => [
				'callback' => 'processWithUnknownNamedParameter',
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
				// klic parametru se musi lisit od nazvu argumentu callbacku, jinak by to
				// projelo; prazdne parametry by daly ArgumentCountError, tedy TypeError
				'parameters' => ['neznamyParametr' => 1],
			],
			'process with method call on null' => [
				'callback' => 'processWithMethodCallOnNull',
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
			],
			'process with division by zero' => [
				'callback' => 'processWithDivisionByZero',
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
			],
			'process with on error exception' => [
				'callback' => 'processWithOnErrorException',
				'expectedState' => BackgroundJob::STATE_TEMPORARILY_FAILED,
			],
		];
	}

	/**
	 * @dataProvider processProvider
	 * @throws SchemaException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws Exception
	 */
	public function testProcess(string $callback, int $expectedState, ?array $parameters = null)
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish($callback, $parameters);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$backgroundQueue->processJob($backgroundJobs[0]->getId());
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertEquals($expectedState, $backgroundJobs[0]->getState());
	}

	public function serializedParametersProvider(): array
	{
		return [
			'allowed class' => [
				'allowedParameterClasses' => [ParameterObject::class],
				'expectedState' => BackgroundJob::STATE_FINISHED,
				'expectedWakeups' => 1,
			],
			'class not allowed' => [
				'allowedParameterClasses' => [],
				'expectedState' => BackgroundJob::STATE_PERMANENTLY_FAILED,
				'expectedWakeups' => 0,
			],
		];
	}

	/**
	 * @dataProvider serializedParametersProvider
	 * @throws Exception
	 */
	public function testSerializedParametersAllowedClasses(array $allowedParameterClasses, int $expectedState, int $expectedWakeups)
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['allowedParameterClasses' => $allowedParameterClasses]);
		$backgroundQueue->publish('process', [new ParameterObject('x')]);
		ParameterObject::$wakeups = 0;

		$backgroundQueue->processJob(self::fetchAllJobs($backgroundQueue)[0]->getId());

		$this->tester->assertEquals($expectedState, self::fetchAllJobs($backgroundQueue)[0]->getState());
		$this->tester->assertSame($expectedWakeups, ParameterObject::$wakeups);
	}

	public function waitingExceptionCloneProvider(): array
	{
		return [
			'without identifier' => [
				'identifier' => null,
			],
			// Klon se publikuje, když je job ještě PROCESSING - kontrola duplicity nesmí najít job samotný
			'with identifier' => [
				'identifier' => 'waiting-clone',
			],
		];
	}

	/**
	 * Job, který vyhodí WaitingException, se uzavře jako FINISHED a místo něj vznikne klon ve stavu READY.
	 *
	 * @dataProvider waitingExceptionCloneProvider
	 * @throws SchemaException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws Exception
	 */
	public function testWaitingExceptionPublishesClone(?string $identifier)
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processWithWaitingException', null, null, $identifier);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$backgroundQueue->processJob($backgroundJobs[0]->getId());
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);

		$this->tester->assertCount(2, $backgroundJobs, 'klon');
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, $backgroundJobs[0]->getState());
		$this->tester->assertEquals(BackgroundJob::STATE_READY, $backgroundJobs[1]->getState());
		$this->tester->assertEquals($identifier, $backgroundJobs[1]->getIdentifier());
		$this->tester->assertEquals(1000, $backgroundJobs[1]->getPostponedBy());
	}

	/**
	 * Jiný nedokončený job se stejným identifikátorem klon dál blokuje (klon by byl duplicita).
	 *
	 * @throws SchemaException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws Exception
	 */
	public function testWaitingExceptionCloneSkippedWhenOtherUnfinishedJobExists()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processWithWaitingException', null, null, 'waiting-clone');
		$backgroundQueue->publish('process', null, null, 'waiting-clone');

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$backgroundQueue->processJob($backgroundJobs[0]->getId());
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);

		$this->tester->assertCount(2, $backgroundJobs);
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, $backgroundJobs[0]->getState());
		$this->tester->assertEquals(BackgroundJob::STATE_READY, $backgroundJobs[1]->getState());
	}

	public function checkUnfinishedJobsProvider(): array
	{
		return [
			'no producer; no waiting queue' => [
				'producer' => false,
				'waitingQueue' => false,
			],
			'producer, no waiting queue' => [
				'producer' => true,
				'waitingQueue' => false,
			],
			'producer, waiting queue' => [
				'producer' => true,
				'waitingQueue' => true,
			],
		];
	}

	/**
	 * @dataProvider checkUnfinishedJobsProvider
	 * @throws SchemaException
	 * @throws ReflectionException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws Exception
	 */
	public function testCheckUnfinishedJobs(bool $producer, bool $waitingQueue)
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);
		$method = $reflectionClass->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$backgroundQueue = self::getBackgroundQueue($producer, $waitingQueue);
		$backgroundQueue->publish('process', null, 'checkUnfinishedJobs');
		$backgroundQueue->publish('process', null, 'checkUnfinishedJobs');

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertEquals(true, $method->invoke($backgroundQueue, $backgroundJobs[0]));
		$this->tester->assertEquals(false, $method->invoke($backgroundQueue, $backgroundJobs[1]));
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $backgroundJobs[1]->getId())->getState(), 'state');
		if ($producer) {
			self::getProducer()->consume();
			self::getProducer()->consume();
			$this->tester->assertEquals(0, self::$producer->getMessageCount('general'), 'general');
		}
	}

	/**
	 * Test 1 - joby bez serialGroup se opravou priority/PROCESSING/zámku vůbec nedotknou.
	 * Bez serialGroup je každý job okamžitě zpracovatelný a nikdy nejde do WAITING.
	 *
	 * @see docs/priority-serialgroup.md "Test 1 - joby bez serialGroup"
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testPriorityNoSerialGroup()
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);
		$method = $reflectionClass->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$backgroundQueue = self::getBackgroundQueue(priorities: [1, 2]);
		// proložené priority, žádná serialGroup
		$backgroundQueue->publish('processRecording', ['x'], null, null, ModeEnum::NORMAL, null, 2);
		$backgroundQueue->publish('processRecording', ['y'], null, null, ModeEnum::NORMAL, null, 1);
		$backgroundQueue->publish('processRecording', ['z'], null, null, ModeEnum::NORMAL, null, 2);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		foreach ($backgroundJobs as $job) {
			$this->tester->assertTrue($method->invoke($backgroundQueue, $job), 'job bez serialGroup je vždy zpracovatelný');
			$this->tester->assertNotEquals(BackgroundJob::STATE_WAITING, $job->getState(), 'nesmí jít do WAITING');
		}

		$backgroundQueue->process();

		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, $job->getState(), 'vše se zpracuje');
		}
	}

	/**
	 * Test 2a - výběr předchůdce uvnitř skupiny dle (priorita, ID), nikoli jen dle ID.
	 *
	 * @see docs/priority-serialgroup.md "Test 2 - řazení podle (priorita, ID) uvnitř skupiny (bod 1)", varianta 2a
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testGetPreviousUnfinishedJobIdByPriority()
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);
		$method = $reflectionClass->getMethod('getPreviousUnfinishedJobId');
		$method->setAccessible(true);

		$backgroundQueue = self::getBackgroundQueue(priorities: [1, 2]);
		// A: starší (nižší ID), horší priorita; B: novější (vyšší ID), lepší priorita
		$backgroundQueue->publish('processRecording', ['a'], 'group2a', null, ModeEnum::NORMAL, null, 2);
		$backgroundQueue->publish('processRecording', ['b'], 'group2a', null, ModeEnum::NORMAL, null, 1);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$a = $backgroundJobs[0];
		$b = $backgroundJobs[1];

		// B má lepší prioritu, nemá jít po nikom
		$this->tester->assertNull($method->invoke($backgroundQueue, $b), 'B nemá předchůdce');
		// A má jít až po B
		$this->tester->assertEquals($b->getId(), $method->invoke($backgroundQueue, $a), 'předchůdcem A je B');
	}

	/**
	 * Test 2b - end-to-end pořadí zpracování uvnitř skupiny v cron módu.
	 * Kanonický příklad a1 b1 c2 d1 e1 f2 g1 -> cílové pořadí a b d e g c f.
	 *
	 * @see docs/priority-serialgroup.md "Test 2 - řazení podle (priorita, ID) uvnitř skupiny (bod 1)", varianta 2b
	 *
	 * @throws Exception
	 */
	public function testProcessOrderByPriorityInCronMode()
	{
		$backgroundQueue = self::getBackgroundQueue(priorities: [1, 2]);

		Mailer::$connection = self::rawConnection();
		Mailer::$tableName = $_ENV['PROJECT_DB_TABLENAME'];

		$jobs = [['a', 1], ['b', 1], ['c', 2], ['d', 1], ['e', 1], ['f', 2], ['g', 1]];
		foreach ($jobs as [$mark, $priority]) {
			$backgroundQueue->publish('processRecording', [$mark], 'transcribe', null, ModeEnum::NORMAL, null, $priority);
		}

		// V cron módu se WAITING joby zpracují opakovaným voláním process().
		// WAITING job dostane postponedBy = waitingJobExpiration (1 s), takže ho cron odbaví až další běh
		// po uplynutí tohoto okna (availableFrom). Reálný cron běží jednou za minutu, takže okno dávno mine;
		// v testu ho mezi běhy překleneme sleepem.
		$maxIterations = 20;
		while ($maxIterations-- > 0 && self::finishedCount('transcribe') < count($jobs)) {
			$backgroundQueue->process();
			if (self::finishedCount('transcribe') < count($jobs)) {
				sleep(1);
			}
		}

		$this->tester->assertEquals(['a', 'b', 'd', 'e', 'g', 'c', 'f'], Mailer::$processOrder, 'pořadí dle (priorita, ID)');
		$this->tester->assertFalse(Mailer::$serialGroupViolation, 'sériovost nesmí být porušena');
	}

	/**
	 * Test 3 - klauzule na PROCESSING zajistí vzájemné vyloučení i proti lepší prioritě.
	 * Běžící (PROCESSING) job musí zablokovat novější job s vyšší prioritou, ačkoli není ordering-předchůdce.
	 *
	 * @see docs/priority-serialgroup.md "Test 3 - klauzule na PROCESSING = vzájemné vyloučení (bod 2)"
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testProcessingClauseBlocksHigherPriority()
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);
		$method = $reflectionClass->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$backgroundQueue = self::getBackgroundQueue(priorities: [1, 2]);
		// A: starší, horší priorita; B: novější, lepší priorita
		$backgroundQueue->publish('processRecording', ['a'], 'group3', null, ModeEnum::NORMAL, null, 2);
		$backgroundQueue->publish('processRecording', ['b'], 'group3', null, ModeEnum::NORMAL, null, 1);

		/** @var BackgroundJob[] $backgroundJobs */
		$backgroundJobs = self::fetchAllJobs($backgroundQueue);
		$a = $backgroundJobs[0];
		$b = $backgroundJobs[1];

		// A "běží" (PROCESSING) -> B musí počkat, přestože má lepší prioritu
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_PROCESSING], ['id' => $a->getId()]);
		$this->tester->assertFalse($method->invoke($backgroundQueue, $b), 'běžící A blokuje B');
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $b->getId())->getState(), 'B jde do WAITING');

		// A dokončeno -> už není překážka
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_FINISHED], ['id' => $a->getId()]);
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_READY], ['id' => $b->getId()]);
		$this->tester->assertTrue($method->invoke($backgroundQueue, self::fetchJob($backgroundQueue, $b->getId())), 'dokončený A není překážka');
	}

	/**
	 * Test 4 - zámek na skupinu (advisory lock). Plný race se single-process nedá reprodukovat,
	 * ověřujeme jen, že zámkové primitivum funguje a serializuje pouze v rámci jedné skupiny.
	 *
	 * @see docs/priority-serialgroup.md "Test 4 - zámek na skupinu (bod 3)"
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testGroupLockPrimitive()
	{
		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);

		// Před opravou (bod 3) metody ještě neexistují - test má spadnout na tomto assertu, ne na chybě reflexe.
		$this->tester->assertTrue($reflectionClass->hasMethod('acquireGroupLock'), 'acquireGroupLock zatím není implementováno');
		$this->tester->assertTrue($reflectionClass->hasMethod('releaseGroupLock'), 'releaseGroupLock zatím není implementováno');

		$acquire = $reflectionClass->getMethod('acquireGroupLock');
		$acquire->setAccessible(true);
		$release = $reflectionClass->getMethod('releaseGroupLock');
		$release->setAccessible(true);

		// Dvě samostatné connection (jako processJob přes createConnection)
		$bq1 = self::getBackgroundQueue();
		$bq2 = self::getBackgroundQueue();

		// Stejná skupina: druhý zámek se v limitu nezíská (vrátí false), dokud první nepustí
		$this->tester->assertTrue($acquire->invoke($bq1, 'skupina'), 'první zámek se získá');
		$this->tester->assertFalse($acquire->invoke($bq2, 'skupina'), 'druhý zámek na téže skupině se v limitu nezíská');
		$release->invoke($bq1, 'skupina');
		$this->tester->assertTrue($acquire->invoke($bq2, 'skupina'), 'po uvolnění už projde');
		$release->invoke($bq2, 'skupina');

		// Různé skupiny se navzájem neblokují
		$this->tester->assertTrue($acquire->invoke($bq1, 'skupinaA'), 'skupinaA se získá');
		$this->tester->assertTrue($acquire->invoke($bq2, 'skupinaB'), 'skupinaB se získá souběžně (jiná skupina neblokuje)');
		$release->invoke($bq1, 'skupinaA');
		$release->invoke($bq2, 'skupinaB');
	}

	/**
	 * Test 5 - podmíněný claim v save(): job, který mezitím změnil stav (RabbitMQ redelivery),
	 * se nesmí zpracovat podruhé.
	 *
	 * @see docs/priority-serialgroup.md "Test 5 - podmíněný claim v save() (bod 4)"
	 *
	 * @throws Exception
	 */
	public function testConditionalClaimInSave()
	{
		$backgroundQueue = self::getBackgroundQueue();

		// Část 1: job byl "sebrán jiným konzumentem" (v DB už není ready) -> nesmí se zpracovat
		$backgroundQueue->publish('processRecording', ['blocked']);
		$blockedId = self::fetchAllJobs($backgroundQueue)[0]->getId();
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_FINISHED], ['id' => $blockedId]);

		$backgroundQueue->processJob($blockedId);

		$this->tester->assertEquals([], Mailer::$processOrder, 'callback se nesmí spustit');
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $blockedId)->getState(), 'stav se nezměnil');

		// Část 2 (negativní kontrola): běžný READY job projde standardní cestou
		Mailer::$processOrder = [];
		$backgroundQueue->publish('processRecording', ['ok']);
		$okId = null;
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			if ($job->getState() === BackgroundJob::STATE_READY) {
				$okId = $job->getId();
			}
		}
		$backgroundQueue->processJob($okId);

		$this->tester->assertEquals(['ok'], Mailer::$processOrder, 'běžný job se zpracuje');
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $okId)->getState());
	}

	/**
	 * Test 6 - komplexní broker-mode end-to-end přes celou smyčku
	 * process() -> prioritní fronty -> consume -> checkUnfinishedJobs -> WAITING -> promoteWaitingSuccessor.
	 *
	 * @see docs/priority-serialgroup.md "Test 6 - komplexní broker-mode end-to-end (celá smyčka)"
	 *
	 * @throws Exception
	 */
	public function testBrokerModeEndToEnd()
	{
		$backgroundQueue = self::getBackgroundQueue(true, false, false, [1, 2]);

		Mailer::$connection = self::rawConnection();
		Mailer::$tableName = $_ENV['PROJECT_DB_TABLENAME'];

		$jobs = [['a', 1], ['b', 1], ['c', 2], ['d', 1], ['e', 1], ['f', 2], ['g', 1]];
		foreach ($jobs as [$mark, $priority]) {
			$backgroundQueue->publish('processRecording', [$mark], 'transcribe', null, ModeEnum::NORMAL, null, $priority);
		}

		$backgroundQueue->process();

		// Konzumace v pořadí priorit + zpracování každého ID, dokud nejsou všechny pracovní joby hotové.
		$maxSteps = 60;
		while ($maxSteps-- > 0) {
			$id = self::getProducer()->consume();
			if ($id === null) {
				break;
			}
			$backgroundQueue->processJob((int) $id);
			if (self::finishedCount('transcribe') === count($jobs)) {
				break;
			}
		}

		$this->tester->assertEquals(['a', 'b', 'd', 'e', 'g', 'c', 'f'], Mailer::$processOrder, 'pořadí dle priority přes broker cestu');
		$this->tester->assertFalse(Mailer::$serialGroupViolation, 'sériovost nesmí být porušena');
	}

	/**
	 * Test 7 - výběr hlavy skupiny dle (priorita, ID) v no-entity větvi: findOldestUnfinishedJobIdsByGroup()
	 * a navazující promoteWaitingJobs() (záchranná síť v process()). Happy-path Test 6 tuhle větev nepokryje
	 * (tam se do WAITING nic nedostane), proto ji testujeme cíleně, včetně skupiny s "dírou" v prioritách
	 * (žádný job na nejvyšší prioritě).
	 *
	 * @see docs/priority-serialgroup.md "Test 6", poznámka o sdílení findOldestUnfinishedJobIdsByGroup()
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testPromoteWaitingJobsPicksGroupHeadByPriority()
	{
		$backgroundQueue = self::getBackgroundQueue(priorities: [1, 2, 3]);

		// gA: hlava = nejmenší ID v nejvyšší přítomné prioritě (1) => a2 (a3 je taky prio 1, ale má vyšší ID).
		$backgroundQueue->publish('processRecording', ['a1'], 'gA', null, ModeEnum::NORMAL, null, 2);
		$backgroundQueue->publish('processRecording', ['a2'], 'gA', null, ModeEnum::NORMAL, null, 1);
		$backgroundQueue->publish('processRecording', ['a3'], 'gA', null, ModeEnum::NORMAL, null, 1);
		// gB: díra v prioritách - žádný job na prioritě 1; nejvyšší přítomná je 2 => hlava je b2, ne b1 (prio 3).
		$backgroundQueue->publish('processRecording', ['b1'], 'gB', null, ModeEnum::NORMAL, null, 3);
		$backgroundQueue->publish('processRecording', ['b2'], 'gB', null, ModeEnum::NORMAL, null, 2);

		// Namapujeme značku -> ID a všechny joby ručně přepneme na WAITING (stav, který tahle větev řeší).
		$ids = [];
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			$ids[$job->getParameters()[0]] = $job->getId();
		}
		self::rawConnection()->executeStatement(
			'UPDATE ' . $_ENV['PROJECT_DB_TABLENAME'] . ' SET state = ?',
			[BackgroundJob::STATE_WAITING]
		);

		$reflectionClass = new \ReflectionClass(BackgroundQueue::class);

		// 1) findOldestUnfinishedJobIdsByGroup vrátí hlavu každé skupiny: gA -> a2, gB -> b2.
		$find = $reflectionClass->getMethod('findOldestUnfinishedJobIdsByGroup');
		$find->setAccessible(true);
		$heads = array_map('intval', iterator_to_array($find->invoke($backgroundQueue, BackgroundJob::STATE_WAITING)));
		sort($heads);
		$this->tester->assertEquals([$ids['a2'], $ids['b2']], $heads, 'hlavy skupin dle (priorita, ID)');

		// 2) promoteWaitingJobs přepne právě tyto hlavy zpět na READY, zbytek zůstane WAITING.
		$process = $reflectionClass->getMethod('promoteWaitingJobs');
		$process->setAccessible(true);
		$process->invoke($backgroundQueue);

		$expectedReady = [$ids['a2'], $ids['b2']];
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			$expectedState = in_array($job->getId(), $expectedReady, true)
				? BackgroundJob::STATE_READY
				: BackgroundJob::STATE_WAITING;
			$this->tester->assertEquals($expectedState, $job->getState(), 'stav jobu ' . $job->getParameters()[0]);
		}
	}

	public function reapStalledJobsProvider(): array
	{
		return [
			'bez zápisu déle než timeout' => [
				'untouchedForSeconds' => 7200,
				'expectedState' => BackgroundJob::STATE_TEMPORARILY_FAILED,
			],
			'zápis v limitu' => [
				'untouchedForSeconds' => 60,
				'expectedState' => BackgroundJob::STATE_PROCESSING,
			],
		];
	}

	/**
	 * @dataProvider reapStalledJobsProvider
	 * @throws Exception
	 */
	public function testReapStalledJobs(int $untouchedForSeconds, int $expectedState)
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['stalledJobTimeout' => 3600]);
		$backgroundQueue->publish('processRecording', ['stalled']);
		$id = self::fetchAllJobs($backgroundQueue)[0]->getId();

		// Konzumer si job vzal a pak umřel bez zápisu výsledku (SIGKILL od OOM killeru, pád kontejneru).
		// V DB po něm zůstal řádek v PROCESSING, do kterého se od té doby nikdo nezapsal.
		self::rawConnection()->update(
			$_ENV['PROJECT_DB_TABLENAME'],
			[
				'state' => BackgroundJob::STATE_PROCESSING,
				'number_of_attempts' => 1,
				'pid' => 12345,
				'updated_at' => (new DateTimeImmutable())->modify('-' . $untouchedForSeconds . ' seconds')->format('Y-m-d H:i:s'),
			],
			['id' => $id]
		);

		$backgroundQueue->reapStalledJobs();

		$job = self::fetchJob($backgroundQueue, $id);
		$this->tester->assertEquals($expectedState, $job->getState(), 'stav');
		$this->tester->assertEquals([], Mailer::$processOrder, 'reaper callback nespouští');

		if ($expectedState === BackgroundJob::STATE_TEMPORARILY_FAILED) {
			$this->tester->assertStringContainsString('stalled', $job->getErrorMessage(), 'důvod v error_message');
			$this->tester->assertStringContainsString('12345', $job->getErrorMessage(), 'PID mrtvého konzumera v error_message');
			$this->tester->assertNotNull($job->getPostponedBy(), 'nastavený backoff');
			$this->tester->assertEquals(1, $job->getNumberOfAttempts(), 'reaper nepočítá vlastní pokus');
		} else {
			$this->tester->assertNull($job->getErrorMessage(), 'živý job zůstal nedotčený');
		}
	}

	/**
	 * Reaper vrací joby do TEMPORARILY_FAILED, ne do BACK_TO_BROKER. BACK_TO_BROKER vyhazuje process()
	 * v cron režimu ze zpracovatelných stavů (nemá kam publikovat), takže by tam reapnutý job uvízl
	 * natrvalo. TEMPORARILY_FAILED funguje v obou režimech.
	 *
	 * @throws Exception
	 */
	public function testReapedJobIsProcessableInCronMode()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['stalledJobTimeout' => 3600]);
		$backgroundQueue->publish('processRecording', ['reaped']);
		$id = self::fetchAllJobs($backgroundQueue)[0]->getId();

		// Uvízlý job po zabitém konzumerovi. Do minulosti dáváme všechny časy, ať se job po reapnutí
		// nezdrží na backoffu - process() respektuje availableFrom.
		$twoHoursAgo = (new DateTimeImmutable())->modify('-2 hours')->format('Y-m-d H:i:s');
		self::rawConnection()->update(
			$_ENV['PROJECT_DB_TABLENAME'],
			[
				'state' => BackgroundJob::STATE_PROCESSING,
				'number_of_attempts' => 1,
				'created_at' => $twoHoursAgo,
				'last_attempt_at' => $twoHoursAgo,
				'updated_at' => $twoHoursAgo,
			],
			['id' => $id]
		);

		// process() job reapne i zpracuje v jednom běhu.
		$backgroundQueue->process();

		$this->tester->assertEquals(['reaped'], Mailer::$processOrder, 'reapnutý job se v cron režimu zpracuje');
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $id)->getState(), 'a doběhne');
	}

	/**
	 * process() běží na každém hostu samostatně (CommandLock je jen souborový), takže se stejný řádek
	 * může sejít ve dvou reaperech naráz. UPDATE je proto podmíněný na to, že se řádek od SELECTu
	 * nezměnil - jinak by druhý běh přepsal stav, který mezitím zapsal někdo jiný.
	 *
	 * @throws Exception
	 */
	public function testReapStalledJobSkipsConcurrentlyUpdatedRow()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['stalledJobTimeout' => 3600]);
		$backgroundQueue->publish('processRecording', ['raced']);
		$id = self::fetchAllJobs($backgroundQueue)[0]->getId();

		self::rawConnection()->update(
			$_ENV['PROJECT_DB_TABLENAME'],
			[
				'state' => BackgroundJob::STATE_PROCESSING,
				'updated_at' => (new DateTimeImmutable())->modify('-2 hours')->format('Y-m-d H:i:s'),
			],
			['id' => $id]
		);

		// Entita tak, jak si ji reaper načetl...
		$entity = self::fetchJob($backgroundQueue, $id);

		// ...ale než se dostal k UPDATEu, řádek se změnil.
		self::rawConnection()->update(
			$_ENV['PROJECT_DB_TABLENAME'],
			['updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')],
			['id' => $id]
		);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('reapStalledJob');
		$method->setAccessible(true);

		$this->tester->assertFalse($method->invoke($backgroundQueue, $entity), 'UPDATE nesmí zabrat');
		$this->tester->assertEquals(BackgroundJob::STATE_PROCESSING, self::fetchJob($backgroundQueue, $id)->getState(), 'stav zůstal nedotčený');
	}

	public function heartbeatProvider(): array
	{
		return [
			'bez throttlingu se tep zapíše' => ['heartbeatInterval' => 0, 'expectedWrite' => true],
			'v throttlovacím okně se tep zahodí' => ['heartbeatInterval' => 3600, 'expectedWrite' => false],
		];
	}

	/**
	 * @dataProvider heartbeatProvider
	 * @throws Exception
	 */
	public function testHeartbeat(int $heartbeatInterval, bool $expectedWrite)
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['heartbeatInterval' => $heartbeatInterval]);
		Mailer::$backgroundQueue = $backgroundQueue;
		Mailer::$connection = self::rawConnection();
		Mailer::$tableName = $_ENV['PROJECT_DB_TABLENAME'];

		$backgroundQueue->publish('processWithHeartbeat');
		$id = self::fetchAllJobs($backgroundQueue)[0]->getId();
		$backgroundQueue->processJob($id);

		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $id)->getState(), 'job doběhl');

		// Callback si updated_at odsunul dvě hodiny do minulosti a pak zavolal heartbeat().
		$before = new DateTimeImmutable(Mailer::$updatedAtBeforeHeartbeat);
		$after = new DateTimeImmutable(Mailer::$updatedAtAfterHeartbeat);

		if ($expectedWrite) {
			$this->tester->assertGreaterThan($before->getTimestamp(), $after->getTimestamp(), 'tep posunul updated_at dopředu');
			$this->tester->assertLessThanOrEqual(60, time() - $after->getTimestamp(), 'tep zapsal aktuální čas');
		} else {
			$this->tester->assertEquals($before->getTimestamp(), $after->getTimestamp(), 'throttling tep zahodil');
		}
	}

	/**
	 * Hlavní pointa: callback nemusí o tepu vědět. Když si aplikace nainstaluje BackgroundQueueMiddleware
	 * na své DBAL spojení, posílá se tep sám z jeho databázové aktivity - automaticky pro všechny joby.
	 *
	 * @throws Exception
	 */
	public function testMiddlewareSendsHeartbeatAutomatically()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['heartbeatInterval' => 0]);

		// Spojení tak, jak ho má hostitelská aplikace. Fronta si uvnitř processJob() vytváří vlastní
		// spojení bez middlewaru, takže zápis tepu sám další tep nevyvolá.
		Mailer::$appConnection = DriverManager::getConnection(
			BackgroundQueue::parseDsn(self::getDsn()),
			(new Configuration())->setMiddlewares([new BackgroundQueueMiddleware($backgroundQueue)])
		);
		Mailer::$connection = self::rawConnection();
		Mailer::$tableName = $_ENV['PROJECT_DB_TABLENAME'];

		$backgroundQueue->publish('processWithAppQuery');
		$id = self::fetchAllJobs($backgroundQueue)[0]->getId();
		$backgroundQueue->processJob($id);

		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $id)->getState(), 'job doběhl');

		$before = new DateTimeImmutable(Mailer::$updatedAtBeforeHeartbeat);
		$after = new DateTimeImmutable(Mailer::$updatedAtAfterHeartbeat);

		$this->tester->assertGreaterThan($before->getTimestamp(), $after->getTimestamp(), 'dotaz callbacku poslal tep sám');
		$this->tester->assertLessThanOrEqual(60, time() - $after->getTimestamp(), 'tep zapsal aktuální čas');
	}

	/**
	 * Publikace uvnitř aplikační transakce mimo job (typicky webový request): zpráva počká v paměti
	 * a do brokeru ji pošle až middleware po commitu.
	 *
	 * @throws Exception
	 */
	public function testPublishInTransactionWaitsForCommit()
	{
		$backgroundQueue = self::getBackgroundQueue(producer: true, appConnection: true);
		$appConnection = $backgroundQueue->getConfig()['connection'];

		$appConnection->beginTransaction();
		$backgroundQueue->publish('process');
		$this->tester->assertEquals(0, self::getProducer()->getMessageCount('general'), 'před commitem nic v brokeru');

		$appConnection->commit();
		$this->tester->assertEquals(1, self::getProducer()->getMessageCount('general'), 'po commitu zpráva v brokeru');
	}

	/**
	 * Totéž, když job zakládá jiný job. Konzument si v processJob() vytvoří vlastní spojení fronty
	 * a na tom transakci aplikace nevidí - zpráva tak dřív odešla hned a další konzument si job
	 * vzal dřív, než byla data, která ho založila, commitnutá (v POSMS odeslání protokolu, který
	 * v DB ještě nebyl).
	 *
	 * @throws Exception
	 */
	public function testPublishInTransactionInsideJobWaitsForCommit()
	{
		$backgroundQueue = self::getBackgroundQueue(producer: true, appConnection: true);

		Mailer::$backgroundQueue = $backgroundQueue;
		Mailer::$appConnection = $backgroundQueue->getConfig()['connection'];
		Mailer::$producer = self::getProducer();

		$backgroundQueue->publish('processWithPublishInTransaction');
		$id = (int) self::getProducer()->consume();
		$backgroundQueue->processJob($id);

		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $id)->getState(), 'job doběhl');
		$this->tester->assertEquals(0, Mailer::$messagesBeforeCommit, 'před commitem nic v brokeru');
		$this->tester->assertEquals(1, Mailer::$messagesAfterCommit, 'po commitu zpráva v brokeru');
	}

	/**
	 * Mimo zpracování jobu nemá heartbeat() co potvrzovat, takže nesmí sáhnout na žádný řádek.
	 *
	 * @throws Exception
	 */
	public function testHeartbeatOutsideJobIsNoop()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['heartbeatInterval' => 0]);
		$backgroundQueue->publish('processRecording', ['untouched']);
		$job = self::fetchAllJobs($backgroundQueue)[0];

		$updatedAtBefore = $job->getUpdatedAt()->format('Y-m-d H:i:s');
		$backgroundQueue->heartbeat();

		$this->tester->assertEquals($updatedAtBefore, self::fetchJob($backgroundQueue, $job->getId())->getUpdatedAt()->format('Y-m-d H:i:s'), 'řádek se nezměnil');
	}

	/**
	 * Vlastní důvod, proč reaper existuje: uvízlý job v PROCESSING bere getPreviousUnfinishedJobId()
	 * jako překážku, takže s sebou drží celou svou serialGroup. Bez reaperu se skupina nerozjede nikdy.
	 *
	 * @throws Exception
	 */
	public function testReapingUnblocksSerialGroup()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['stalledJobTimeout' => 3600]);
		$backgroundQueue->publish('processRecording', ['dead'], 'group-reaper');
		$backgroundQueue->publish('processRecording', ['next'], 'group-reaper');
		[$dead, $next] = self::fetchAllJobs($backgroundQueue);

		self::rawConnection()->update(
			$_ENV['PROJECT_DB_TABLENAME'],
			[
				'state' => BackgroundJob::STATE_PROCESSING,
				'updated_at' => (new DateTimeImmutable())->modify('-2 hours')->format('Y-m-d H:i:s'),
			],
			['id' => $dead->getId()]
		);

		// Dokud tam uvízlý job je, další job skupiny se nemá šanci rozjet.
		$backgroundQueue->processJob($next->getId());
		$this->tester->assertEquals([], Mailer::$processOrder, 'uvízlý job blokuje skupinu');
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $next->getId())->getState(), 'následník jde do WAITING');

		// Reaper uvízlý job vrátí do hry...
		$backgroundQueue->reapStalledJobs();
		$this->tester->assertEquals(BackgroundJob::STATE_TEMPORARILY_FAILED, self::fetchJob($backgroundQueue, $dead->getId())->getState(), 'uvízlý job je zpět ke zpracování');

		// ...a skupina se rozjede v původním pořadí.
		$backgroundQueue->processJob($dead->getId());
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_READY], ['id' => $next->getId()]);
		$backgroundQueue->processJob($next->getId());

		$this->tester->assertEquals(['dead', 'next'], Mailer::$processOrder, 'skupina doběhla v pořadí');
	}

	/**
	 * Hlavní cesta ven z WAITING: jakmile předchůdce dojede, jeho konzument sám pustí do hry hlavu skupiny.
	 * Dřív tohle uměl jen periodický interní job _processWaitingJobs - a když ten z jakéhokoli důvodu
	 * přestal existovat, zůstala celá skupina viset ve WAITING navždy.
	 *
	 * @throws Exception
	 */
	public function testFinishedJobWakesUpWaitingSuccessor()
	{
		$backgroundQueue = self::getBackgroundQueue(true);
		$backgroundQueue->publish('processRecording', ['first'], 'group-wakeup');
		$backgroundQueue->publish('processRecording', ['second'], 'group-wakeup');
		[$first, $second] = self::fetchAllJobs($backgroundQueue);

		// Nástupce narazí na dosud nezpracovaného předchůdce a odloží se.
		$backgroundQueue->processJob($second->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $second->getId())->getState(), 'nástupce jde do WAITING');

		// Ať je jasné, že ID nástupce do fronty přibylo až teď a není to jeho původní zpráva z publish().
		self::getProducer()->purge('general_1');

		$backgroundQueue->processJob($first->getId());

		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $first->getId())->getState(), 'předchůdce dojel');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, self::fetchJob($backgroundQueue, $second->getId())->getState(), 'nástupce je probuzený');
		$this->tester->assertNull(self::fetchJob($backgroundQueue, $second->getId())->getPostponedBy(), 'probuzený job už nemá čekat');
		$this->tester->assertEquals((string) $second->getId(), self::getProducer()->consume(), 'nástupce je zpátky v brokeru');
	}

	/**
	 * Job, který skončil v TEMPORARILY_FAILED, je pro skupinu pořád překážkou (poběží znovu), takže za něj
	 * nástupce pustit nesmíme - jinak by se sériovost porušila právě při opakování.
	 *
	 * @throws Exception
	 */
	public function testTemporarilyFailedJobDoesNotWakeUpSuccessor()
	{
		$backgroundQueue = self::getBackgroundQueue(true);
		$backgroundQueue->publish('processWithTemporaryError', null, 'group-nowakeup');
		$backgroundQueue->publish('processRecording', ['second'], 'group-nowakeup');
		[$first, $second] = self::fetchAllJobs($backgroundQueue);

		$backgroundQueue->processJob($second->getId());
		$backgroundQueue->processJob($first->getId());

		$this->tester->assertEquals(BackgroundJob::STATE_TEMPORARILY_FAILED, self::fetchJob($backgroundQueue, $first->getId())->getState(), 'předchůdce poběží znovu');
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $second->getId())->getState(), 'nástupce dál čeká');
	}

	/**
	 * Probuzení je podmíněné na WAITING a sahá jen na sloupce, které mění. WAITING je totiž v
	 * READY_TO_PROCESS_STATES, takže si job může konzument claimnout i přímo z brokera; nepodmíněný zápis
	 * by běžícímu jobu přepsal PROCESSING zpátky na READY a jiný konzument by ho spustil podruhé.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testPromoteWaitingJobLeavesNonWaitingJobAlone()
	{
		$backgroundQueue = self::getBackgroundQueue(true);
		$backgroundQueue->publish('processRecording', ['running'], 'group-conditional');
		$job = self::fetchAllJobs($backgroundQueue)[0];

		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_PROCESSING], ['id' => $job->getId()]);
		self::getProducer()->purge('general_1');

		$promote = (new \ReflectionClass(BackgroundQueue::class))->getMethod('promoteWaitingJob');
		$promote->setAccessible(true);
		$promote->invoke($backgroundQueue, $job->getId());

		$this->tester->assertEquals(BackgroundJob::STATE_PROCESSING, self::fetchJob($backgroundQueue, $job->getId())->getState(), 'běžící job zůstal nedotčený');
		$this->tester->assertNull(self::getProducer()->consume(), 'do brokera se nic nepublikovalo');
	}

	/**
	 * Denní monitoring (background-queue:monitor): reportStuckJobs() spočítá joby ve stavech
	 * TEMPORARILY_FAILED a PERMANENTLY_FAILED, k tomu PROCESSING běžící déle než 24 h (zaseknutý
	 * callback, který si přes middleware tepe, takže na něj reaper nedosáhne), a je-li co hlásit,
	 * pošle report do loggeru (testovací Logger místo logování vyhazuje výjimku, čímž kryje logovací větev).
	 *
	 * @throws Exception
	 */
	public function testReportStuckJobs()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$withLogger = self::getBackgroundQueue(false, false, true);
		$table = $_ENV['PROJECT_DB_TABLENAME'];

		// Prázdná tabulka: nic k hlášení, do loggeru nesmí nic přijít (Logger by vyhodil výjimku).
		$report = $withLogger->reportStuckJobs();
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_TEMPORARILY_FAILED]['count']);
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_PERMANENTLY_FAILED]['count']);
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_PROCESSING]['count']);
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_READY]['count']);
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_WAITING]['count']);

		$backgroundQueue->publish('processRecording', ['a']);
		$backgroundQueue->publish('processRecording', ['b']);
		$backgroundQueue->publish('processRecording', ['c']);
		$backgroundQueue->publish('processRecording', ['d']); // zůstane READY - do reportu nepatří
		$backgroundQueue->publish('processRecording', ['e']);
		$backgroundQueue->publish('processRecording', ['f']);
		[$a, $b, $c, , $e, $f] = self::fetchAllJobs($backgroundQueue);

		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_TEMPORARILY_FAILED], ['id' => $a->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_TEMPORARILY_FAILED], ['id' => $b->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_PERMANENTLY_FAILED], ['id' => $c->getId()]);
		// PROCESSING běžící 2 dny s čerstvým updated_at = hung callback, který tepe; do reportu patří.
		self::rawConnection()->update($table, [
			'state' => BackgroundJob::STATE_PROCESSING,
			'last_attempt_at' => (new DateTimeImmutable())->modify('-2 days')->format('Y-m-d H:i:s'),
			'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
		], ['id' => $e->getId()]);
		// PROCESSING běžící krátce - do reportu nepatří.
		self::rawConnection()->update($table, [
			'state' => BackgroundJob::STATE_PROCESSING,
			'last_attempt_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
		], ['id' => $f->getId()]);

		$report = $backgroundQueue->reportStuckJobs();
		$this->tester->assertEquals(2, $report[BackgroundJob::STATE_TEMPORARILY_FAILED]['count']);
		$this->tester->assertEquals(1, $report[BackgroundJob::STATE_PERMANENTLY_FAILED]['count']);
		$this->tester->assertEquals(1, $report[BackgroundJob::STATE_PROCESSING]['count']);
		$this->tester->assertNotNull($report[BackgroundJob::STATE_TEMPORARILY_FAILED]['oldestSince']);
		$this->tester->assertNotNull($report[BackgroundJob::STATE_PROCESSING]['oldestSince']);
		$this->tester->assertEquals(0, $report[BackgroundJob::STATE_READY]['count'], 'čerstvý READY job do reportu nepatří');

		// Je-li co hlásit, jde report do loggeru stejným kanálem jako ostatní notifikace.
		$this->assertThrows(Exception::class, fn() => $withLogger->reportStuckJobs());

		// Zpráva nese název databáze - bez něj by dva jinak identické reporty z různých instancí
		// sdílejících jeden log adresář splynuly a odeslal by se mail jen z té první.
		try {
			$withLogger->reportStuckJobs();
			$this->tester->fail('report se nedostal do loggeru');
		} catch (Exception $e) {
			$this->tester->assertStringContainsString('BackgroundQueue[' . self::rawConnection()->getDatabase() . ']: Stuck jobs report:', $e->getMessage());
		}
	}

	/**
	 * reportStuckJobs() hlásí READY a WAITING joby, které by podle availableFrom měly běžet déle než 24 h,
	 * ale nespustily se - pojistky je jen vracejí do brokera, takže by se jinak točily bez povšimnutí.
	 * Měří se od availableFrom, ne od vzniku: starý job s dlouhým odkladem nebo čerstvým pokusem do reportu nepatří.
	 *
	 * @throws Exception
	 */
	public function testReportStuckJobsPending()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$withLogger = self::getBackgroundQueue(false, false, true);
		$table = $_ENV['PROJECT_DB_TABLENAME'];
		$daysAgo = fn(int $days) => (new DateTimeImmutable())->modify('-' . $days . ' days')->format('Y-m-d H:i:s');

		foreach (['ready-old', 'ready-older', 'ready-postponed', 'ready-retried', 'waiting-old', 'ready-fresh'] as $_parameter) {
			$backgroundQueue->publish('processRecording', [$_parameter]);
		}
		[$readyOld, $readyOlder, $readyPostponed, $readyRetried, $waitingOld] = self::fetchAllJobs($backgroundQueue);
		$threeDaysAgo = $daysAgo(3);

		self::rawConnection()->update($table, ['created_at' => $daysAgo(2)], ['id' => $readyOld->getId()]);
		self::rawConnection()->update($table, ['created_at' => $threeDaysAgo], ['id' => $readyOlder->getId()]);
		// Vznikl před 3 dny, ale s odkladem 2,5 dne - smí běžet teprve půl dne.
		self::rawConnection()->update($table, ['created_at' => $daysAgo(3), 'postponed_by' => 60 * 60 * 60 * 1000], ['id' => $readyPostponed->getId()]);
		// Vznikl před 3 dny, ale naposledy se zkoušel před chvílí.
		self::rawConnection()->update($table, ['created_at' => $daysAgo(3), 'last_attempt_at' => $daysAgo(0)], ['id' => $readyRetried->getId()]);
		self::rawConnection()->update($table, ['created_at' => $daysAgo(2), 'state' => BackgroundJob::STATE_WAITING], ['id' => $waitingOld->getId()]);

		$report = $backgroundQueue->reportStuckJobs();
		$this->tester->assertEquals(2, $report[BackgroundJob::STATE_READY]['count'], 'jen READY joby, které smí běžet déle než 24 h');
		$this->tester->assertEquals($threeDaysAgo, $report[BackgroundJob::STATE_READY]['oldestSince'], 'oldestSince je availableFrom nejstaršího jobu v lokální zóně');
		$this->tester->assertEquals(1, $report[BackgroundJob::STATE_WAITING]['count']);

		try {
			$withLogger->reportStuckJobs();
			$this->tester->fail('report se nedostal do loggeru');
		} catch (Exception $e) {
			$this->tester->assertStringContainsString('2x READY not started for more than 24 hours', $e->getMessage());
			$this->tester->assertStringContainsString('1x WAITING not started for more than 24 hours', $e->getMessage());
		}
	}

	/**
	 * Každá zpráva poslaná přes logException() nese název databáze - u projektu s mnoha databázemi
	 * jinak z chyby ("Number of attempts reached", "Permanent error occured", ...) nejde poznat,
	 * které instance se týká.
	 *
	 * @throws ReflectionException
	 */
	public function testLogExceptionIncludesDatabaseLabel()
	{
		$withLogger = self::getBackgroundQueue(false, false, true);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('logException');
		$method->setAccessible(true);

		try {
			$method->invoke($withLogger, 'Number of attempts reached "5".');
			$this->tester->fail('zpráva se nedostala do loggeru');
		} catch (Exception $e) {
			$this->tester->assertStringContainsString('BackgroundQueue[' . self::rawConnection()->getDatabase() . ']: Number of attempts reached "5".', $e->getMessage());
		}
	}

	/**
	 * Záchranná síť pro ztracené zprávy: job ve stavu READY/TEMPORARILY_FAILED, kterého se déle než
	 * lostMessageTimeout nikdo nedotkl a jehož odklad už uplynul, se znovu publikuje do brokera.
	 * Bez ní takový job (proces umřel mezi DB zápisem a publishem, purge fronty, ...) visí navždy.
	 *
	 * @throws Exception
	 */
	public function testProcessRepublishesLostMessages()
	{
		$backgroundQueue = self::getBackgroundQueue(true);
		$table = $_ENV['PROJECT_DB_TABLENAME'];

		$backgroundQueue->publish('processRecording', ['lost']);    // ztracená zpráva, po timeoutu -> republish
		$backgroundQueue->publish('processRecording', ['fresh']);   // ztracená zpráva, ale v limitu -> nechat být
		$backgroundQueue->publish('processRecording', ['backoff']); // po timeoutu, ale backoff neuplynul -> nechat být
		[$lost, $fresh, $backoff] = self::fetchAllJobs($backgroundQueue);

		// Simulace ztráty: všechny zprávy z publish() zahodíme.
		self::getProducer()->purge('general_1');

		$twoHoursAgo = (new DateTimeImmutable())->modify('-2 hours')->format('Y-m-d H:i:s');
		self::rawConnection()->update($table, ['updated_at' => $twoHoursAgo], ['id' => $lost->getId()]);
		self::rawConnection()->update($table, [
			'state' => BackgroundJob::STATE_TEMPORARILY_FAILED,
			'updated_at' => $twoHoursAgo,
			'last_attempt_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
			'postponed_by' => 600000,
		], ['id' => $backoff->getId()]);

		$backgroundQueue->process();

		$this->tester->assertEquals((string) $lost->getId(), self::getProducer()->consume(), 'ztracený job je zpět v brokeru');
		$this->tester->assertNull(self::getProducer()->consume(), 'nic dalšího se nerepublikovalo');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, self::fetchJob($backgroundQueue, $lost->getId())->getState(), 'stav se republishem nemění');
		$this->tester->assertNull(self::fetchJob($backgroundQueue, $lost->getId())->getPostponedBy(), 'odklad se vynuloval');
		$this->tester->assertEquals(BackgroundJob::STATE_TEMPORARILY_FAILED, self::fetchJob($backgroundQueue, $backoff->getId())->getState(), 'job v backoffu zůstal nedotčený');
	}

	/**
	 * Odklad do WAITING je podmíněný přechod: konzument se zastaralou entitou (RabbitMQ redelivery doručil
	 * totéž ID dvěma konzumentům) nesmí přepsat PROCESSING jobu, který si mezitím claimnul někdo jiný.
	 * Nepodmíněný zápis by běžící job poslal do WAITING, promotion by ho pustila znovu a běžel by dvakrát.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testWaitingWriteDoesNotClobberClaimedJob()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['blocker'], 'group-clobber');
		$backgroundQueue->publish('processRecording', ['x'], 'group-clobber');
		[$blocker, $x] = self::fetchAllJobs($backgroundQueue); // $x drží zastaralou kopii ve stavu READY

		// Mezitím si X claimnul jiný konzument.
		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_PROCESSING], ['id' => $x->getId()]);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$this->tester->assertFalse($method->invoke($backgroundQueue, $x), 'překážka ve skupině -> job se nezpracuje');
		$this->tester->assertEquals(BackgroundJob::STATE_PROCESSING, self::fetchJob($backgroundQueue, $x->getId())->getState(), 'běžící job zůstal nedotčený');
	}

	/**
	 * Odklad do WAITING může narazit na deadlock se souběžným zápisem, který nebere zámek skupiny (coalesce
	 * jiné skupiny, promotion z cronu, dokončení předchůdce) - viz docblock checkUnfinishedJobs().
	 * Deadlock je tranzientní - UPDATE se zopakuje a job normálně skončí ve WAITING.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testWaitingWriteRetriesDeadlock()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['blocker'], 'group-deadlock');
		$backgroundQueue->publish('processRecording', ['x'], 'group-deadlock');
		[, $x] = self::fetchAllJobs($backgroundQueue);

		self::failWrites($backgroundQueue, BackgroundJob::STATE_WAITING, 2);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$this->tester->assertFalse($method->invoke($backgroundQueue, $x), 'překážka ve skupině -> job se nezpracuje');
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $x->getId())->getState(), 'po opakování job čeká ve WAITING');
	}

	/**
	 * Uvnitř transakce se deadlock neopakuje: InnoDB při něm rollbackne celou transakci, takže zopakovaný
	 * UPDATE by běžel už mimo ni a předchozí zápisy by tiše zmizely. Deadlock propadne hned po prvním pokusu.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testDeadlockIsNotRetriedInsideTransaction()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['x']);
		[$x] = self::fetchAllJobs($backgroundQueue);

		self::failWrites($backgroundQueue, BackgroundJob::STATE_WAITING, 2);

		/** @var \Doctrine\DBAL\Connection $connection */
		$connection = (new \ReflectionProperty(BackgroundQueue::class, 'connection'))->getValue($backgroundQueue);
		$qb = $connection->createQueryBuilder()
			->update($_ENV['PROJECT_DB_TABLENAME'])
			->set('state', (string) BackgroundJob::STATE_WAITING)
			->where('id = :id')
			->setParameter('id', $x->getId());

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('executeWithDeadlockRetry');
		$method->setAccessible(true);

		$connection->beginTransaction();
		try {
			$this->assertThrows(DeadlockException::class, fn() => $method->invoke($backgroundQueue, $qb));
		} finally {
			$connection->rollBack();
		}
		$this->tester->assertEquals(1, (int) $connection->fetchOne('SELECT @bq_deadlocks'), 'proběhl jediný pokus');

		// Mimo transakci se tentýž UPDATE zopakuje a projde.
		$this->tester->assertEquals(1, $method->invoke($backgroundQueue, $qb));
		$this->tester->assertEquals(BackgroundJob::STATE_WAITING, self::fetchJob($backgroundQueue, $x->getId())->getState());
	}

	/**
	 * Když odklad do WAITING selže i po opakování, callback jobu se vůbec nespustil a řádek je v DB nedotčený.
	 * Job proto nesmí skončit v PERMANENTLY_FAILED (dřív ho tam poslal logException()), ale vrátí se do brokera.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testFailedWaitingWriteReturnsJobToBroker()
	{
		$backgroundQueue = self::getBackgroundQueue(true);
		$backgroundQueue->publish('processRecording', ['blocker'], 'group-deadlock');
		$backgroundQueue->publish('processRecording', ['x'], 'group-deadlock');
		[, $x] = self::fetchAllJobs($backgroundQueue);
		self::getProducer()->purge('general_1');

		self::failWrites($backgroundQueue, BackgroundJob::STATE_WAITING, 100);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('checkUnfinishedJobs');
		$method->setAccessible(true);

		$this->tester->assertFalse($method->invoke($backgroundQueue, $x), 'překážka ve skupině -> job se nezpracuje');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, self::fetchJob($backgroundQueue, $x->getId())->getState(), 'job zůstal zpracovatelný');
		$this->tester->assertEquals((string) $x->getId(), self::getProducer()->consume(), 'job je zpět v brokeru');
	}

	/**
	 * logException() přepíná na PERMANENTLY_FAILED jen job, který je READY i v DB. Entita v paměti může být
	 * zastaralá (řádek mezitím pohltil coalescing, claimnul jiný konzument, ...) a její stav se nesmí přepsat.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testLogExceptionDoesNotClobberChangedJob()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['ready']);
		$backgroundQueue->publish('processRecording', ['redundant']);
		[$ready, $redundant] = self::fetchAllJobs($backgroundQueue); // obě kopie drží stav READY

		self::rawConnection()->update($_ENV['PROJECT_DB_TABLENAME'], ['state' => BackgroundJob::STATE_REDUNDANT], ['id' => $redundant->getId()]);

		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('logException');
		$method->setAccessible(true);
		$method->invoke($backgroundQueue, BackgroundQueue::UNEXPECTED_ERROR_MESSAGE, $ready);
		$method->invoke($backgroundQueue, BackgroundQueue::UNEXPECTED_ERROR_MESSAGE, $redundant);

		$readyAfter = self::fetchJob($backgroundQueue, $ready->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_PERMANENTLY_FAILED, $readyAfter->getState(), 'READY job selhal');
		$this->tester->assertEquals(BackgroundQueue::UNEXPECTED_ERROR_MESSAGE, $readyAfter->getErrorMessage());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, self::fetchJob($backgroundQueue, $redundant->getId())->getState(), 'změněný řádek zůstal nedotčený');
	}

	/**
	 * Simuluje deadlock (1213) při zápisu daného stavu: trigger vyhodí chybu u prvních $count zápisů stavu $state
	 * ve spojení dané fronty. Počítadlo je session proměnná, takže se netýká ostatních spojení v testu.
	 */
	private static function failWrites(BackgroundQueue $backgroundQueue, int $state, int $count): void
	{
		/** @var \Doctrine\DBAL\Connection $connection */
		$connection = (new \ReflectionProperty(BackgroundQueue::class, 'connection'))->getValue($backgroundQueue);

		$connection->executeStatement('DROP TRIGGER IF EXISTS bq_test_deadlock');
		$connection->executeStatement('
			CREATE TRIGGER bq_test_deadlock BEFORE UPDATE ON ' . $_ENV['PROJECT_DB_TABLENAME'] . ' FOR EACH ROW
			BEGIN
				IF NEW.state = ' . $state . ' AND COALESCE(@bq_deadlocks, 0) > 0 THEN
					SET @bq_deadlocks = @bq_deadlocks - 1;
					SIGNAL SQLSTATE \'40001\' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = \'Deadlock found when trying to get lock\';
				END IF;
			END
		');
		$connection->executeStatement('SET @bq_deadlocks = ' . $count);
	}

	/**
	 * processJob() si pro zpracování otevírá vlastní spojení (createConnection()). Trigger z failWrites() počítá
	 * přes session proměnnou, proto se spojení musí vytvořit dřív, než se počítadlo nastaví.
	 *
	 * @throws ReflectionException
	 */
	private static function createProcessingConnection(BackgroundQueue $backgroundQueue): void
	{
		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('createConnection');
		$method->setAccessible(true);
		$method->invoke($backgroundQueue);
	}

	/**
	 * Claim (přechod do PROCESSING) může narazit na deadlock se souběžným jednořádkovým zápisem jiného
	 * konzumenta (coalesce, promotion, republish ztracené zprávy). Opakování je bezpečné - deadlocknutý UPDATE
	 * InnoDB rollbackne a podmínka na stav zaručí, že claim zabere nejvýš jednou. Job se normálně zpracuje.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testClaimRetriesDeadlock()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['x']);
		[$x] = self::fetchAllJobs($backgroundQueue);

		self::createProcessingConnection($backgroundQueue);
		self::failWrites($backgroundQueue, BackgroundJob::STATE_PROCESSING, 2);

		$backgroundQueue->processJob($x->getId());

		$this->tester->assertEquals(['x'], Mailer::$processOrder, 'callback po opakování claimu proběhl');
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, self::fetchJob($backgroundQueue, $x->getId())->getState());
	}

	/**
	 * Když claim selže i po všech opakováních, callback se nespustí a job nesmí uváznout: přepne se na
	 * TEMPORARILY_FAILED s odkladem, aby ho vzal příští běh.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testPersistentClaimDeadlockPostponesJob()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processRecording', ['x']);
		[$x] = self::fetchAllJobs($backgroundQueue);

		self::createProcessingConnection($backgroundQueue);
		self::failWrites($backgroundQueue, BackgroundJob::STATE_PROCESSING, 100);

		$backgroundQueue->processJob($x->getId());

		$xAfter = self::fetchJob($backgroundQueue, $x->getId());
		$this->tester->assertEquals([], Mailer::$processOrder, 'callback se nespustil');
		$this->tester->assertEquals(BackgroundJob::STATE_TEMPORARILY_FAILED, $xAfter->getState());
		$this->tester->assertStringContainsString('Deadlock', $xAfter->getErrorMessage());
		$this->tester->assertNotNull($xAfter->getPostponedBy(), 'job má odklad pro příští běh');
	}

	/**
	 * Dokončený RECURRING běh se po naklonování maže - historie nemá hodnotu a jen roste. Na identifikátor
	 * tak v tabulce zbývá vždy jen aktuální klon; selhané běhy se nemažou (nejsou FINISHED).
	 *
	 * @throws Exception
	 */
	public function testRecurringJobKeepsOnlyLatestRow()
	{
		$backgroundQueue = self::getBackgroundQueue();

		$backgroundQueue->publish('processRecording', ['r1'], null, 'recurring-cleanup', ModeEnum::RECURRING);
		$first = self::fetchAllJobs($backgroundQueue)[0];

		$backgroundQueue->processJob($first->getId());

		$jobs = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertCount(1, $jobs, 'zbývá jen jeden řádek');
		$this->tester->assertNotEquals($first->getId(), $jobs[0]->getId(), 'a je to nový klon, ne dokončený běh');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, $jobs[0]->getState());
		$this->tester->assertEquals('recurring-cleanup', $jobs[0]->getIdentifier());

		// Opožděný duplikát zprávy smazaného řádku (redelivery/republish) se tiše přeskočí,
		// nesmí shodit konzumenta výjimkou JobNotFoundException.
		$backgroundQueue->processJob($first->getId());
		$this->tester->assertCount(1, self::fetchAllJobs($backgroundQueue), 'duplikát nic nezměnil');
	}

	/**
	 * Trvale selhaný job se už nikdy nespustí, takže ho nesmíme počítat mezi nedokončené - jinak by
	 * RECURRING job po prvním trvalém selhání zmizel nadobro a UNIQUE identifier zůstal navěky zablokovaný.
	 *
	 * @throws Exception
	 */
	public function testPermanentlyFailedJobIsNotUnfinished()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$backgroundQueue->publish('processWithPermanentError', null, null, 'recurring-identifier', ModeEnum::RECURRING);
		$job = self::fetchAllJobs($backgroundQueue)[0];

		$backgroundQueue->processJob($job->getId());

		$this->tester->assertEquals(BackgroundJob::STATE_PERMANENTLY_FAILED, self::fetchJob($backgroundQueue, $job->getId())->getState());
		$this->tester->assertEquals([], $backgroundQueue->getUnfinishedJobIdentifiers(['recurring-identifier']), 'trvale selhaný job není nedokončený');
	}

	/**
	 * Úklid clear-finished maže všechny "vyřízeno v pořádku" stavy (FINISHED i REDUNDANT - ten se dřív
	 * neuklízel vůbec a hromadil se navěky) a stáří měří od vyřízení (finished_at), ne od vzniku jobu;
	 * u řádků bez finished_at (zapsaných před zavedením sloupce) se bere created_at.
	 *
	 * @throws Exception
	 */
	public function testClearFinishedJobs()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$table = $_ENV['PROJECT_DB_TABLENAME'];

		foreach (['finishedOld', 'finishedFresh', 'redundant', 'legacyNoFinishedAt', 'failed'] as $_mark) {
			$backgroundQueue->publish('processRecording', [$_mark]);
		}
		[$finishedOld, $finishedFresh, $redundant, $legacy, $failed] = self::fetchAllJobs($backgroundQueue);

		$monthAgo = (new DateTimeImmutable())->modify('-30 days')->format('Y-m-d H:i:s');
		$now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

		// Vyřízeno dávno -> při úklidu se smaže.
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => $monthAgo], ['id' => $finishedOld->getId()]);
		// Vznikl dávno, ale vyřízen právě teď -> podle finished_at zůstává (podle created_at by se chybně smazal).
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => $now, 'created_at' => $monthAgo], ['id' => $finishedFresh->getId()]);
		// REDUNDANT vyřízený dávno -> maže se stejně jako FINISHED.
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_REDUNDANT, 'finished_at' => $monthAgo], ['id' => $redundant->getId()]);
		// Starý řádek bez finished_at -> stáří se vezme z created_at.
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => null, 'created_at' => $monthAgo], ['id' => $legacy->getId()]);
		// Selhaný job není "vyřízeno v pořádku" -> úklid na něj nesmí sáhnout.
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_TEMPORARILY_FAILED, 'created_at' => $monthAgo], ['id' => $failed->getId()]);

		$backgroundQueue->clearFinishedJobs(14);

		$remainingIds = array_map(fn(BackgroundJob $job) => $job->getId(), self::fetchAllJobs($backgroundQueue));
		sort($remainingIds);
		$this->tester->assertEquals([$finishedFresh->getId(), $failed->getId()], $remainingIds, 'zůstal čerstvě vyřízený a selhaný job');

		// Bez udání dnů se maže vše vyřízené bez ohledu na stáří.
		$backgroundQueue->clearFinishedJobs();
		$remainingIds = array_map(fn(BackgroundJob $job) => $job->getId(), self::fetchAllJobs($backgroundQueue));
		$this->tester->assertEquals([$failed->getId()], $remainingIds, 'zůstal jen selhaný job');
	}

	/**
	 * Coalescing označuje joby za REDUNDANT přímým UPDATEm mimo entitu - musí přitom vyplnit i finished_at,
	 * jinak by clear-finished takovým řádkům měřil stáří jen náhradně přes created_at.
	 *
	 * @throws Exception
	 */
	public function testCoalescingSetsFinishedAt()
	{
		$backgroundQueue = self::getBackgroundQueue();

		$backgroundQueue->publish('processRecording', ['wide'], 'group-coalesce', null, ModeEnum::NORMAL, null, null, 100);
		$backgroundQueue->publish('processRecording', ['narrow'], 'group-coalesce', null, ModeEnum::NORMAL, null, null, 150);
		[$wide, $narrow] = self::fetchAllJobs($backgroundQueue);

		$backgroundQueue->processJob($wide->getId());

		$narrowAfter = self::fetchJob($backgroundQueue, $narrow->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, $narrowAfter->getState(), 'užší job pohlcen');
		$this->tester->assertNotNull($narrowAfter->getFinishedAt(), 'coalescing vyplnil finished_at');
	}

	/**
	 * Coalesce zapisuje podle primárního klíče a drží zámky jen na pohlcených řádcích. Dřív jeden UPDATE s celým
	 * WHERE zamykal i řádky cizích skupin (podle indexu, který si vybral optimalizátor - tady full scan, na produkci
	 * index na state) a claim takového jobu jiným konzumentem na něm deadlockoval. Zámky coalesce proto zkoušíme
	 * v otevřené transakci: claim jobu z jiné skupiny i jobu bez skupiny musí projít bez čekání.
	 *
	 * @throws ReflectionException
	 * @throws Exception
	 */
	public function testCoalescingDoesNotLockOtherGroups()
	{
		$backgroundQueue = self::getBackgroundQueue();

		$backgroundQueue->publish('processRecording', ['other-before'], 'group-other');
		$backgroundQueue->publish('processRecording', ['wide'], 'group-coalesce', null, ModeEnum::NORMAL, null, null, 100);
		$backgroundQueue->publish('processRecording', ['narrow'], 'group-coalesce', null, ModeEnum::NORMAL, null, null, 150);
		$backgroundQueue->publish('processRecording', ['other-after'], 'group-other');
		$backgroundQueue->publish('processRecording', ['nogroup']);
		[$otherBefore, $wide, $narrow, $otherAfter, $noGroup] = self::fetchAllJobs($backgroundQueue);

		/** @var \Doctrine\DBAL\Connection $connection */
		$connection = (new \ReflectionProperty(BackgroundQueue::class, 'connection'))->getValue($backgroundQueue);
		$method = (new \ReflectionClass(BackgroundQueue::class))->getMethod('markCoalescedJobsRedundant');
		$method->setAccessible(true);

		$otherConsumer = self::rawConnection();
		$otherConsumer->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
		$claim = fn(BackgroundJob $job) => $otherConsumer->executeStatement(
			'UPDATE ' . $_ENV['PROJECT_DB_TABLENAME'] . ' SET state = ? WHERE id = ? AND state IN (' . implode(', ', BackgroundJob::READY_TO_PROCESS_STATES) . ')',
			[BackgroundJob::STATE_PROCESSING, $job->getId()]
		);

		$connection->beginTransaction();
		try {
			$method->invoke($backgroundQueue, $wide);

			foreach ([$otherBefore, $otherAfter, $noGroup] as $job) {
				$this->tester->assertEquals(1, $claim($job), 'claim jobu mimo skupinu neblokuje: ' . $job->getParameters()[0]);
			}
		} finally {
			$connection->rollBack();
		}

		$backgroundQueue->processJob($wide->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, self::fetchJob($backgroundQueue, $narrow->getId())->getState(), 'užší job pohlcen');
	}

	public function clearParametersOnFinishProvider(): array
	{
		return [
			'default keeps parameters' => [
				'extraConfig' => [],
				'callbackConfig' => [],
				'expectParametersKept' => true,
			],
			'global option' => [
				'extraConfig' => ['clearParametersOnFinish' => true],
				'callbackConfig' => [],
				'expectParametersKept' => false,
			],
			'callback option' => [
				'extraConfig' => [],
				'callbackConfig' => ['clearParametersOnFinish' => true],
				'expectParametersKept' => false,
			],
			'callback overrides global' => [
				'extraConfig' => ['clearParametersOnFinish' => true],
				'callbackConfig' => ['clearParametersOnFinish' => false],
				'expectParametersKept' => true,
			],
		];
	}

	/**
	 * Po úspěšném dokončení se parametry (JSON i serializované) z řádku vymažou, je-li to zapnuté
	 * globálně nebo u callbacku; volba u callbacku má přednost.
	 *
	 * @dataProvider clearParametersOnFinishProvider
	 * @throws Exception
	 */
	public function testClearParametersOnFinish(array $extraConfig, array $callbackConfig, bool $expectParametersKept)
	{
		$backgroundQueue = self::getBackgroundQueue(
			extraConfig: $extraConfig + ['allowedParameterClasses' => [ParameterObject::class]],
			extraCallbacks: [
				'processRecording' => ['callback' => [new Mailer(), 'processRecording']] + $callbackConfig,
				'process' => ['callback' => [new Mailer(), 'process']] + $callbackConfig,
			]
		);

		$backgroundQueue->publish('processRecording', ['json-secret']);
		$backgroundQueue->publish('process', [new ParameterObject('serialized-secret')]);
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			$backgroundQueue->processJob($job->getId());
		}

		$rows = self::fetchRawJobRows();
		$this->tester->assertCount(2, $rows);
		foreach ($rows as $row) {
			$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, $row['state']);
			if ($expectParametersKept) {
				$this->tester->assertTrue($row['parameters'] !== null || $row['parameters_json'] !== null, 'parametry zůstaly');
			} else {
				$this->tester->assertNull($row['parameters'], 'serializované parametry vymazány');
				$this->tester->assertNull($row['parameters_json'], 'JSON parametry vymazány');
			}
		}
	}

	/**
	 * Selhaným jobům parametry zůstávají - bez nich by nešlo dohledat, s čím callback selhal, a opakovaný
	 * pokus by běžel naprázdno.
	 *
	 * @throws Exception
	 */
	public function testClearParametersOnFinishKeepsFailedJobs()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['clearParametersOnFinish' => true]);

		$backgroundQueue->publish('processWithTemporaryError', ['secret']);
		$backgroundQueue->publish('processWithPermanentError', ['secret']);
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			$backgroundQueue->processJob($job->getId());
		}

		[$temporary, $permanent] = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertEquals(BackgroundJob::STATE_TEMPORARILY_FAILED, $temporary->getState());
		$this->tester->assertEquals(['secret'], $temporary->getParameters());
		$this->tester->assertEquals(BackgroundJob::STATE_PERMANENTLY_FAILED, $permanent->getState());
		$this->tester->assertEquals(['secret'], $permanent->getParameters());
	}

	/**
	 * Joby, které po sobě nechávají pokračovatele (RECURRING, WaitingException), mu parametry předají -
	 * vymazat se smí až z uzavřeného původního řádku.
	 *
	 * @throws Exception
	 */
	public function testClearParametersOnFinishKeepsParametersOfClone()
	{
		$backgroundQueue = self::getBackgroundQueue(extraConfig: ['clearParametersOnFinish' => true]);

		$backgroundQueue->publish('processRecording', ['recurring'], null, 'recurring-clear', ModeEnum::RECURRING);
		$backgroundQueue->processJob(self::fetchAllJobs($backgroundQueue)[0]->getId());

		$jobs = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertCount(1, $jobs, 'dokončený RECURRING běh se smazal');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, $jobs[0]->getState());
		$this->tester->assertEquals(['recurring'], $jobs[0]->getParameters(), 'klon má parametry');

		$backgroundQueue->publish('processWithWaitingException', ['waiting']);
		$waiting = self::fetchAllJobs($backgroundQueue)[1];
		$backgroundQueue->processJob($waiting->getId());

		[, $original, $clone] = self::fetchAllJobs($backgroundQueue);
		$this->tester->assertEquals(BackgroundJob::STATE_FINISHED, $original->getState());
		$this->tester->assertEquals([], $original->getParameters(), 'uzavřený původní job parametry nemá');
		$this->tester->assertEquals(BackgroundJob::STATE_READY, $clone->getState());
		$this->tester->assertEquals(['waiting'], $clone->getParameters(), 'klon je má');
	}

	/**
	 * REDUNDANT je také "vyřízeno v pořádku" - parametry se mažou duplicitě UNIQUE jobu i jobům pohlceným
	 * coalescingem, ale jen u callbacků, které to mají zapnuté.
	 *
	 * @throws Exception
	 */
	public function testClearParametersOnFinishForRedundantJobs()
	{
		$backgroundQueue = self::getBackgroundQueue(extraCallbacks: [
			'processRecording' => ['callback' => [new Mailer(), 'processRecording'], 'clearParametersOnFinish' => true],
		]);

		$backgroundQueue->publish('processRecording', ['first'], null, 'unique-clear', ModeEnum::UNIQUE);
		$backgroundQueue->publish('processRecording', ['duplicate'], null, 'unique-clear', ModeEnum::UNIQUE);
		$backgroundQueue->publish('processRecording', ['wide'], 'group-clear', null, ModeEnum::NORMAL, null, null, 100);
		$backgroundQueue->publish('processRecording', ['narrow'], 'group-clear', null, ModeEnum::NORMAL, null, null, 150);
		$backgroundQueue->publish('process', ['other-callback'], 'group-clear', null, ModeEnum::NORMAL, null, null, 200);
		[$first, $duplicate, $wide, $narrow, $otherCallback] = self::fetchAllJobs($backgroundQueue);

		$backgroundQueue->processJob($duplicate->getId());
		$backgroundQueue->processJob($wide->getId());

		$duplicate = self::fetchJob($backgroundQueue, $duplicate->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, $duplicate->getState());
		$this->tester->assertEquals([], $duplicate->getParameters(), 'duplicita UNIQUE jobu');

		$narrow = self::fetchJob($backgroundQueue, $narrow->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, $narrow->getState());
		$this->tester->assertEquals([], $narrow->getParameters(), 'pohlcený job');

		$otherCallback = self::fetchJob($backgroundQueue, $otherCallback->getId());
		$this->tester->assertEquals(BackgroundJob::STATE_REDUNDANT, $otherCallback->getState());
		$this->tester->assertEquals(['other-callback'], $otherCallback->getParameters(), 'callback bez volby si parametry nechává');

		$this->tester->assertEquals(['first'], self::fetchJob($backgroundQueue, $first->getId())->getParameters(), 'nezpracovaný job netknutý');
	}

	/**
	 * Retence: process() maže FINISHED a REDUNDANT joby vyřízené před více než finishedJobRetention
	 * sekundami (stáří od finished_at, u starých řádků bez něj od created_at). Selhané a čekající joby
	 * nechává být. Bez nastavené retence (default) nemaže nic.
	 *
	 * @throws Exception
	 */
	public function testProcessPurgesFinishedJobsAfterRetention()
	{
		$table = $_ENV['PROJECT_DB_TABLENAME'];
		$withoutRetention = self::getBackgroundQueue(true);

		foreach (['finishedOld', 'finishedFresh', 'redundantOld', 'legacyNoFinishedAt', 'permanentlyFailedOld', 'temporarilyFailedOld'] as $_mark) {
			$withoutRetention->publish('processRecording', [$_mark]);
		}
		[$finishedOld, $finishedFresh, $redundantOld, $legacy, $permanentlyFailed, $temporarilyFailed] = self::fetchAllJobs($withoutRetention);

		$twoHoursAgo = (new DateTimeImmutable())->modify('-2 hours')->format('Y-m-d H:i:s');
		$now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => $twoHoursAgo], ['id' => $finishedOld->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => $now, 'created_at' => $twoHoursAgo], ['id' => $finishedFresh->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_REDUNDANT, 'finished_at' => $twoHoursAgo], ['id' => $redundantOld->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_FINISHED, 'finished_at' => null, 'created_at' => $twoHoursAgo], ['id' => $legacy->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_PERMANENTLY_FAILED, 'created_at' => $twoHoursAgo], ['id' => $permanentlyFailed->getId()]);
		self::rawConnection()->update($table, ['state' => BackgroundJob::STATE_TEMPORARILY_FAILED, 'created_at' => $twoHoursAgo], ['id' => $temporarilyFailed->getId()]);

		$withoutRetention->process();
		$this->tester->assertCount(6, self::fetchAllJobs($withoutRetention), 'bez retence se nic nemaže');

		$withRetention = self::getBackgroundQueue(true, extraConfig: ['finishedJobRetention' => 3600]);
		$withRetention->process();

		$remainingIds = array_map(fn(BackgroundJob $job) => $job->getId(), self::fetchAllJobs($withRetention));
		sort($remainingIds);
		$this->tester->assertEquals(
			[$finishedFresh->getId(), $permanentlyFailed->getId(), $temporarilyFailed->getId()],
			$remainingIds,
			'zůstal čerstvě vyřízený a selhané joby'
		);
	}

	/**
	 * Jeden běh process() smaže nejvýš PURGE_MAX_BATCHES_PER_RUN dávek, zbytek doberou další běhy;
	 * clear-finished maže po dávkách, dokud nějaké zbývají.
	 *
	 * @throws Exception
	 */
	public function testFinishedJobsArePurgedInBatches()
	{
		$backgroundQueue = self::getBackgroundQueue(true, extraConfig: ['finishedJobRetention' => 3600]);
		$perRun = (new \ReflectionClassConstant(BackgroundQueue::class, 'PURGE_BATCH_SIZE'))->getValue()
			* (new \ReflectionClassConstant(BackgroundQueue::class, 'PURGE_MAX_BATCHES_PER_RUN'))->getValue();

		self::insertFinishedJobs($perRun + 500, (new DateTimeImmutable())->modify('-2 hours'));

		$backgroundQueue->process();
		$this->tester->assertEquals(500, self::countJobs(), 'první běh smazal jen svůj limit');

		$backgroundQueue->process();
		$this->tester->assertEquals(0, self::countJobs(), 'zbytek smazal další běh');

		self::insertFinishedJobs(2500, new DateTimeImmutable());
		$backgroundQueue->clearFinishedJobs();
		$this->tester->assertEquals(0, self::countJobs(), 'clear-finished smaže všechny dávky');
	}

	/**
	 * Index na state se nahradil složeným (state, finished_at); update-schema existující tabulku převede.
	 *
	 * @throws Exception
	 */
	public function testUpdateSchemaReplacesStateIndex()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$table = $_ENV['PROJECT_DB_TABLENAME'];
		$connection = self::rawConnection();

		foreach ($connection->createSchemaManager()->listTableIndexes($table) as $index) {
			if ($index->getColumns() === ['state', 'finished_at']) {
				$connection->executeStatement('DROP INDEX ' . $index->getName() . ' ON ' . $table);
			}
		}
		$connection->executeStatement('CREATE INDEX IDX_legacy_state ON ' . $table . ' (state)');

		$backgroundQueue->updateSchema();

		$indexColumns = array_map(fn($index) => $index->getColumns(), array_values($connection->createSchemaManager()->listTableIndexes($table)));
		$this->tester->assertContains(['state', 'finished_at'], $indexColumns);
		$this->tester->assertNotContains(['state'], $indexColumns);
	}

	/**
	 * @throws Exception
	 */
	public function testGetUpdateSchemaSqlDoesNotChangeSchema()
	{
		$backgroundQueue = self::getBackgroundQueue();
		$table = $_ENV['PROJECT_DB_TABLENAME'];
		$connection = self::rawConnection();

		$backgroundQueue->updateSchema();
		$this->tester->assertSame([], $backgroundQueue->getUpdateSchemaSql());

		$connection->executeStatement('ALTER TABLE ' . $table . ' DROP COLUMN memory');
		$sqls = $backgroundQueue->getUpdateSchemaSql();
		$this->tester->assertCount(1, $sqls);
		$this->tester->assertStringContainsString('memory', $sqls[0]);
		$this->tester->assertArrayNotHasKey('memory', $connection->createSchemaManager()->listTableColumns($table));

		$backgroundQueue->updateSchema();
		$this->tester->assertSame([], $backgroundQueue->getUpdateSchemaSql());
	}

	private static function insertFinishedJobs(int $count, DateTimeImmutable $finishedAt): void
	{
		$connection = self::rawConnection();
		$connection->executeStatement('SET SESSION cte_max_recursion_depth = ' . ($count + 1));
		$connection->executeStatement(
			'INSERT INTO ' . $_ENV['PROJECT_DB_TABLENAME'] . ' (queue, callback_name, state, created_at, finished_at, updated_at)
			WITH RECURSIVE seq (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < ?)
			SELECT ?, ?, ?, ?, ?, ? FROM seq',
			[$count, 'general', 'process', BackgroundJob::STATE_FINISHED, $finishedAt->format('Y-m-d H:i:s'), $finishedAt->format('Y-m-d H:i:s'), $finishedAt->format('Y-m-d H:i:s')]
		);
	}

	private static function countJobs(): int
	{
		return (int) self::rawConnection()->fetchOne('SELECT COUNT(*) FROM ' . $_ENV['PROJECT_DB_TABLENAME']);
	}

	private static function fetchRawJobRows(): array
	{
		return self::rawConnection()->fetchAllAssociative(
			'SELECT id, state, parameters, parameters_json FROM ' . $_ENV['PROJECT_DB_TABLENAME'] . ' ORDER BY id'
		);
	}

	private static function finishedCount(string $serialGroup): int
	{
		return (int) self::rawConnection()->fetchOne(
			'SELECT COUNT(*) FROM ' . $_ENV['PROJECT_DB_TABLENAME'] . ' WHERE serial_group = ? AND state = ?',
			[$serialGroup, BackgroundJob::STATE_FINISHED]
		);
	}

	private static function fetchJob(BackgroundQueue $backgroundQueue, int $id): BackgroundJob
	{
		foreach (self::fetchAllJobs($backgroundQueue) as $job) {
			if ($job->getId() === $id) {
				return $job;
			}
		}
		throw new Exception('Job ' . $id . ' not found.');
	}

	private static function getProducer(): Producer
	{
		if (!self::$producer) {
			self::$producer = new Producer();
		}
		
		return self::$producer;
	}

	private static function fetchAllJobs(BackgroundQueue $backgroundQueue): array
	{
		$rc = new \ReflectionClass(BackgroundQueue::class);
		$qb = $rc->getMethod('createQueryBuilder')->invoke($backgroundQueue);
		return $rc->getMethod('fetchAll')->invoke($backgroundQueue, $qb);
	}

	/**
	 * @throws \Doctrine\DBAL\Exception
	 */
	private static function getBackgroundQueue(bool $producer = false, bool $waitingQueue = false, bool $logger = false, array $priorities = [1], array $extraConfig = [], bool $appConnection = false, array $extraCallbacks = []): BackgroundQueue
	{
		// Jako v hostitelské aplikaci: fronta dostane aplikační spojení a na tom je nainstalovaný
		// middleware, který zase potřebuje frontu. Kvůli tomu kruhu se konstruktor volá až dodatečně.
		$bq = (new \ReflectionClass(BackgroundQueue::class))->newInstanceWithoutConstructor();
		$connection = $appConnection
			? DriverManager::getConnection(
				BackgroundQueue::parseDsn(self::getDsn()),
				(new Configuration())->setMiddlewares([new BackgroundQueueMiddleware($bq)])
			)
			: DriverManager::getConnection(BackgroundQueue::parseDsn(self::getDsn()));

		$bq->__construct($extraConfig + [
			'callbacks' => $extraCallbacks + [
				'process' => [new Mailer(), 'process'],
				'processWithTemporaryError' => [new Mailer(), 'processWithTemporaryError'],
				'processWithPermanentError' => [new Mailer(), 'processWithPermanentError'],
				'processWithWaitingException' => [new Mailer(), 'processWithWaitingException'],
				'processWithTypeError' => [new Mailer(), 'processWithTypeError'],
				'processWithUnknownNamedParameter' => [new Mailer(), 'processWithUnknownNamedParameter'],
				'processWithMethodCallOnNull' => [new Mailer(), 'processWithMethodCallOnNull'],
				'processWithDivisionByZero' => [new Mailer(), 'processWithDivisionByZero'],
				'processWithOnErrorException' => [new Mailer(), 'processWithOnErrorException'],
				'processRecording' => [new Mailer(), 'processRecording'],
				'processWithHeartbeat' => [new Mailer(), 'processWithHeartbeat'],
				'processWithAppQuery' => [new Mailer(), 'processWithAppQuery'],
				'processWithPublishInTransaction' => [new Mailer(), 'processWithPublishInTransaction'],
			],
			'notifyOnNumberOfAttempts' => 5,
			'tempDir' => $_ENV['PROJECT_TMP_FOLDER'],
			'connection' => $connection,
			'queue' => 'general',
			'tableName' => $_ENV['PROJECT_DB_TABLENAME'],
			'priorities' => $priorities,
			'producer' => $producer ? self::getProducer() : null,
			'waitingQueue' => $waitingQueue ? 'waiting' : null,
			'waitingJobExpiration' => 1000,
			'logger' => $logger ? new Logger() : null,
			'onError' => function(Throwable $e) {
				if ($e instanceof OnErrorException) {
					throw new Exception();
				}
			}
		]);
		$bq->updateSchema();
		return $bq;
	}

	private static function rawConnection(): \Doctrine\DBAL\Connection
	{
		return DriverManager::getConnection(BackgroundQueue::parseDsn(self::getDsn()));
	}

	private static function getDsn()
	{
		return 'mysql://' . $_ENV['PROJECT_DB_USER'] . ':' . $_ENV['PROJECT_DB_PASSWORD'] . '@' . $_ENV['PROJECT_DB_HOST'] . ':' . $_ENV['PROJECT_DB_PORT'] . '/' . $_ENV['PROJECT_DB_DBNAME'];
	}

	private static function clear()
	{
		// putting things back to their original state

		$connection = DriverManager::getConnection(BackgroundQueue::parseDsn(self::getDsn()));
		$connection->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
		$connection->executeStatement('DROP TABLE IF EXISTS ' . $_ENV['PROJECT_DB_TABLENAME']);
		$connection->executeStatement('SET FOREIGN_KEY_CHECKS=1;');

		// Mažeme i prioritní podfronty, protože zprávy teď chodí do "general_<priority>".
		self::getProducer()->purge('general');
		self::getProducer()->purge('general_0');
		self::getProducer()->purge('general_1');
		self::getProducer()->purge('general_2');
		self::getProducer()->purge('waiting');

		@rmdir($_ENV['PROJECT_TMP_FOLDER'] . '/background_queue_schema_generated');

		self::$producer = null;
		gc_collect_cycles();
	}
}