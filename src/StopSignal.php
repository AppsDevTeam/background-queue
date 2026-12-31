<?php

namespace ADT\BackgroundQueue;

use ADT\BackgroundQueue\Broker\PhpAmqpLib\Producer;

/**
 * Zastavení konzumera signálem SIGTERM (supervisor, `docker stop`): rozdělaný job dojede, další se nebere a proces
 * skončí stejně jako po řídicí zprávě SHUTDOWN. Bez obsluhy by signál proces zabil uprostřed jobu.
 */
class StopSignal
{
	private bool $listening = false;
	private bool $requested = false;
	private bool $idle = false;

	/**
	 * Volá konzumer, ne příkaz: signál smí zachytit jen ten, kdo na něj pak opravdu skončí.
	 */
	public function listen(): void
	{
		// rozšíření nemusí být v image, i když ho composer.json vyžaduje (composer --ignore-platform-req)
		if ($this->listening || !function_exists('pcntl_async_signals')) {
			return;
		}

		$this->listening = true;
		pcntl_async_signals(true);
		pcntl_signal(SIGTERM, function(): void {
			$this->requested = true;
			if ($this->idle) {
				$this->exitIfRequested();
			}
		});
	}

	/**
	 * Čekání, během kterého konzumer nemá převzatý žádný job - signál ho ukončí hned. Kdo si během čekání job převezme
	 * (callback AMQP), musí předtím zavolat busy().
	 */
	public function idle(callable $wait): void
	{
		$this->idle = true;
		try {
			// až po nastavení idle: signál mezi kontrolou a čekáním by jinak čekal na další probuzení
			$this->exitIfRequested();
			$wait();
		} finally {
			$this->idle = false;
		}
	}

	public function busy(): void
	{
		$this->idle = false;
	}

	public function exitIfRequested(): void
	{
		if ($this->requested) {
			exit(Producer::NICE_SHUTDOWN_EXIT_CODE);
		}
	}
}
