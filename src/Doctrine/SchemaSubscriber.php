<?php

namespace ADT\BackgroundQueue\Doctrine;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Broker\Dbal\Manager;
use Doctrine\Common\EventSubscriber;
use Doctrine\DBAL\Schema\SchemaException;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;
use LogicException;

/**
 * Tabulky fronty ve schématu Doctrine ORM: migrations:diff projektu vygeneruje jejich změnu po aktualizaci knihovny jako
 * běžnou migraci (deploy ji ukáže v plánu a pustí v maintenance okně) a orm:validate-schema pozná, že migrace chybí.
 * Definici drží jen knihovna - entita namapovaná na tabulku fronty schéma shodí. Bez doctrine/orm se nepoužije.
 */
final class SchemaSubscriber implements EventSubscriber
{
	public function __construct(
		private readonly BackgroundQueue $backgroundQueue,
		private readonly bool $withControlTable = false,
	) {
	}

	public function getSubscribedEvents(): array
	{
		return [ToolEvents::postGenerateSchema];
	}

	/**
	 * @throws SchemaException
	 */
	public function postGenerateSchema(GenerateSchemaEventArgs $args): void
	{
		// Fronta s vlastní databází do migrací spojení entit nepatří
		if (!$this->backgroundQueue->usesConnection($args->getEntityManager()->getConnection())) {
			return;
		}

		$schema = $args->getSchema();
		$jobTable = $this->backgroundQueue->getTableName();
		$tables = $this->withControlTable ? [$jobTable, Manager::getControlTableName($jobTable)] : [$jobTable];
		foreach ($tables as $table) {
			if ($schema->hasTable($table)) {
				throw new LogicException("Table '$table' belongs to adt/background-queue (its schema comes from the library), it must not be mapped by an entity.");
			}
		}

		$this->backgroundQueue->addTableToSchema($schema);
		if ($this->withControlTable) {
			Manager::addControlTableToSchema($schema, $jobTable);
		}
	}
}
