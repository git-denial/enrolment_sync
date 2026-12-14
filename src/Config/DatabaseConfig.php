<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

use InvalidArgumentException;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $user,
        public string $password,
    ) {
        if ($this->host === '') {
            throw new InvalidArgumentException('DB_HOST must not be empty.');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.');
        }

        if ($this->database === '') {
            throw new InvalidArgumentException('DB_NAME must not be empty.');
        }

        if ($this->user === '') {
            throw new InvalidArgumentException('DB_USER must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        $host = self::readRequiredString($env, 'DB_HOST');
        $portRaw = self::readOptionalString($env, 'DB_PORT') ?? '5432';
        $database = self::readRequiredString($env, 'DB_NAME');
        $user = self::readRequiredString($env, 'DB_USER');
        $password = self::readOptionalString($env, 'DB_PASSWORD') ?? '';

        if (filter_var($portRaw, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('DB_PORT must be a valid integer.');
        }

        return new self(
            host: $host,
            port: (int) $portRaw,
            database: $database,
            user: $user,
            password: $password,
        );
    }

    public static function fromEnvironment(): self
    {
        $vars = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
            $value = $_ENV[$key] ?? getenv($key);
            if ($value !== false && $value !== null) {
                $vars[$key] = $value;
            }
        }

        return self::fromArray($vars);
    }

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->database,
        );
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function readRequiredString(array $env, string $key): string
    {
        $value = self::readOptionalString($env, $key);
        if ($value === null || $value === '') {
            throw new InvalidArgumentException(sprintf('Missing required environment variable: %s', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function readOptionalString(array $env, string $key): ?string
    {
        if (!array_key_exists($key, $env)) {
            return null;
        }

        $value = $env[$key];
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException(sprintf('Environment variable %s must be a string.', $key));
        }

        return trim((string) $value);
    }
}
