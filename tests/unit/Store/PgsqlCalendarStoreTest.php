<?php

use Prado\Data\TDbConnection;

require_once(__DIR__ . '/DbCalendarStoreTestCase.php');

class PgsqlCalendarStoreTest extends DbCalendarStoreTestCase
{
	protected function createConnection(): TDbConnection
	{
		return self::connect('PGSQL');
	}
}
