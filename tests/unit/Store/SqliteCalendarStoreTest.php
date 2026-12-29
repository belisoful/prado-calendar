<?php

use Belisoful\Prado\Util\Calendar\Store\TDbCalendarStore;
use Prado\Data\TDbConnection;
use Prado\Exceptions\TInvalidDataValueException;

require_once(__DIR__ . '/DbCalendarStoreTestCase.php');

class SqliteCalendarStoreTest extends DbCalendarStoreTestCase
{
	private ?string $_file = null;

	protected function createConnection(): TDbConnection
	{
		$this->_file ??= (string) tempnam(sys_get_temp_dir(), 'cal');
		return new TDbConnection('sqlite:' . $this->_file);
	}

	protected function tearDown(): void
	{
		parent::tearDown();
		$this->store->deactivateDbConnection(true);
		foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
			if ($this->_file !== null && is_file($this->_file . $suffix)) {
				unlink($this->_file . $suffix);
			}
		}
	}

	public function testThePrefixIsChecked()
	{
		$store = new TDbCalendarStore();
		$store->setTablePrefix('app_');
		$this->assertSame('app_', $store->getTablePrefix());
		$this->assertTrue($store->getAutoCreateTables());
		$this->expectException(TInvalidDataValueException::class);
		$store->setTablePrefix('x; DROP TABLE y');
	}
}
