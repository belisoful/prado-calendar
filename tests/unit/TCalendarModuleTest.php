<?php

use Belisoful\Prado\Util\Calendar\TCalendarModule;
use Prado\Exceptions\TConfigurationException;

class TCalendarModuleTest extends PHPUnit\Framework\TestCase
{
	public function testSettings()
	{
		$module = new TCalendarModule();
		$module->setProductID('-//Example//Events//EN');
		$module->DefaultTimeZone = 'europe/berlin';
		$this->assertSame('Europe/Berlin', $module->getDefaultTimeZone());
		$this->assertSame('Europe/Berlin', $module->createTimeZoneResolver()->getDefaultZone()->getId());
		$this->assertSame('-//Example//Events//EN', $module->createBuilder()->build()->getText('PRODID'));
	}

	public function testTheDefaultZoneIsThatOfPhp()
	{
		$this->assertSame(date_default_timezone_get(), (new TCalendarModule())->getDefaultTimeZone());
	}

	/** @dataProvider invalid */
	public function testInvalidSettings(string $property, string $value)
	{
		$this->expectException(TConfigurationException::class);
		$this->expectExceptionMessage($property);
		$module = new TCalendarModule();
		$module->{$property} = $value;
	}

	public static function invalid(): array
	{
		return [['ProductID', ' '], ['DefaultTimeZone', 'Mars/Olympus'], ['DefaultTimeZone', '+02:00']];
	}
}
