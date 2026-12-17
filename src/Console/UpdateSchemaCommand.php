<?php

namespace ADT\BackgroundQueue\Console;

use ADT\BackgroundQueue\BackgroundQueue;
use Doctrine\DBAL\Schema\SchemaException;
use Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'background-queue:update-schema', description: 'Update table schema if needed.')]
class UpdateSchemaCommand extends Command
{
	public function __construct(private readonly BackgroundQueue $backgroundQueue)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('dump-sql', null, InputOption::VALUE_NONE, 'Print the SQL that would update the schema (one statement per line) without running it.');
	}

	/**
	 * @throws SchemaException
	 * @throws Exception
	 * @throws \Doctrine\DBAL\Exception
	 */
	protected function executeCommand(InputInterface $input, OutputInterface $output): int
	{
		if ($input->getOption('dump-sql')) {
			foreach ($this->backgroundQueue->getUpdateSchemaSql() as $sql) {
				$output->writeln($sql . ';', OutputInterface::OUTPUT_RAW);
			}

			return self::SUCCESS;
		}

		$this->backgroundQueue->updateSchema();

		return self::SUCCESS;
	}
}
