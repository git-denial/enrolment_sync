<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use RuntimeException;

final class ApprovalTokenStore
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Cannot create MCP token directory: %s', $this->directory));
        }
    }

    public function issue(string $filePath): string
    {
        $realPath = realpath($filePath);
        $hash = hash_file('sha256', $filePath);
        if ($realPath === false || $hash === false) {
            throw new RuntimeException(sprintf('Cannot fingerprint file: %s', $filePath));
        }

        $token = bin2hex(random_bytes(16));
        $payload = [
            'file_path' => $realPath,
            'sha256' => $hash,
            'used' => false,
            'issued_at' => gmdate('c'),
        ];

        file_put_contents($this->tokenPath($token), json_encode($payload, JSON_THROW_ON_ERROR), LOCK_EX);

        return $token;
    }

    public function consume(string $token, string $filePath): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new RuntimeException('Invalid approval_token format. Run preview_import first.');
        }

        $path = $this->tokenPath($token);
        if (!is_file($path)) {
            throw new RuntimeException('Unknown approval_token. Run preview_import first.');
        }

        $raw = file_get_contents($path);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            throw new RuntimeException('Corrupted approval_token record.');
        }

        if (($data['used'] ?? false) === true) {
            throw new RuntimeException('approval_token has already been used. Run preview_import again.');
        }

        $realPath = realpath($filePath);
        $hash = hash_file('sha256', $filePath);
        if ($realPath === false || $hash === false) {
            throw new RuntimeException(sprintf('Cannot read file for token verification: %s', $filePath));
        }

        if (($data['file_path'] ?? '') !== $realPath || ($data['sha256'] ?? '') !== $hash) {
            throw new RuntimeException('approval_token does not match the specified file or file contents changed.');
        }

        $data['used'] = true;
        $data['used_at'] = gmdate('c');
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function tokenPath(string $token): string
    {
        return $this->directory . '/' . $token . '.json';
    }
}
