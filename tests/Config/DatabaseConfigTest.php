<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Config;

use EnrolmentSync\Config\DatabaseConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testBuildsFromValidArray(): void
    {
        $config = DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'secret',
        ]);

        self::assertSame('pgsql:host=db;port=5432;dbname=sync', $config->dsn());
        self::assertSame('sync', $config->user);
        self::assertSame('secret', $config->password);
    }

    public function testThrowsWhenRequiredVariableIsMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
        ]);
    }

    public function testThrowsOnInvalidPort(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_PORT' => 'not-a-port',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
        ]);
    }
}
