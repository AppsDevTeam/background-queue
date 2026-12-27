<?php

namespace ADT\BackgroundQueue\Console;

use ADT\BackgroundQueue\BackgroundQueue;
use Doctrine\DBAL\Schema\SchemaException;
use Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'background-queue:update-schema', description: 'Update table schema if needed.')]
class UpdateSchemaCommand extends Command
{
	public function __construct(private readonly BackgroundQueue $backgroundQueue)
	{
		parent::__construct();
	}

	/**
	 * Zámek zvlášť pro každou databázi: příkaz s obsazeným zámkem končí úspěchem bez práce, takže při souběžné
	 * přípravě více databází (části testů) by druhá zůstala bez tabulky.
	 *
	 * @throws Exception
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$config = $this->backgroundQueue->getConfig();
		$this->setIdentifier($this->getName() . '-' . $config['connection']->getDatabase() . '-' . $config['tableName']);

		return parent::execute($input, $output);
	}

	/**
	 * @throws SchemaException
	 * @throws Exception
	 * @throws \Doctrine\DBAL\Exception
	 */
	protected function executeCommand(InputInterface $input, OutputInterface $output): int
	{
		$this->backgroundQueue->updateSchema();

		return self::SUCCESS;
	}
}
