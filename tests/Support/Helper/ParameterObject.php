<?php

namespace Tests\Support\Helper;

/**
 * Objekt v parametrech jobu, který se ukládá přes serialize(). Počítá, kolikrát se při unserialize
 * spustil jeho __wakeup() - podle toho testy poznají, že instance třídy opravdu vznikla.
 */
class ParameterObject
{
	public static int $wakeups = 0;

	public function __construct(
		public mixed $value = null,
	) {
	}

	public function __wakeup(): void
	{
		self::$wakeups++;
	}
}
