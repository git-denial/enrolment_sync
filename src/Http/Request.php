<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, array{name: string, tmp_name: string, error: int, size: int}> $files
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $query[$k] = (string) $v;
            }
        }

        $files = [];
        foreach ($_FILES as $field => $info) {
            if (is_string($field) && is_array($info)) {
                $files[$field] = [
                    'name' => (string) ($info['name'] ?? ''),
                    'tmp_name' => (string) ($info['tmp_name'] ?? ''),
                    'error' => (int) ($info['error'] ?? UPLOAD_ERR_NO_FILE),
                    'size' => (int) ($info['size'] ?? 0),
                ];
            }
        }

        return new self($method, $path, $query, $files);
    }
}
