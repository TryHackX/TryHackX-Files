<?php

use PHPUnit\Framework\TestCase;

final class DatabaseConnectionTest extends TestCase
{
	private function setPrivate(string $name, mixed $value): void
	{
		$property = new ReflectionProperty(Database::class, $name);
		$property->setValue(null, $value);
	}

	protected function tearDown(): void
	{
		Database::resetInstance();
		$this->assertInstanceOf(PDO::class, Database::getInstance());
	}

	public function testARefusedConnectionIsBelievedForAFewSeconds(): void
	{
		$this->assertInstanceOf(PDO::class, Database::getInstance());

		$this->setPrivate('instance', null);
		$this->setPrivate('connectFailedAt', microtime(true));
		$this->assertNull(Database::getInstance());
		$this->assertNull(Database::getInstance());

		$this->setPrivate('connectFailedAt', microtime(true) - 10);
		$this->assertInstanceOf(PDO::class, Database::getInstance());
		$this->assertNull((new ReflectionProperty(Database::class, 'connectFailedAt'))->getValue());
	}

	public function testResetForgetsTheRefusal(): void
	{
		$this->setPrivate('instance', null);
		$this->setPrivate('connectFailedAt', microtime(true));
		Database::resetInstance();
		$this->assertInstanceOf(PDO::class, Database::getInstance());
	}

}
