<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Import\ImportEngine;
use Throwable;

final class McpServer
{
    /**
     * @param resource $stdin
     * @param resource $stdout
     */
    public function __construct(
        private readonly ImportEngine $engine,
        private readonly ApprovalTokenStore $tokenStore,
        private readonly mixed $stdin = STDIN,
        private readonly mixed $stdout = STDOUT,
    ) {
    }

    public function run(): void
    {
        while (($line = fgets($this->stdin)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $response = $this->handleLine($trimmed);
            if ($response !== null) {
                fwrite($this->stdout, json_encode($response, JSON_THROW_ON_ERROR) . "\n");
                fflush($this->stdout);
            }
        }
    }

    /**
     * @return ?array<string, mixed>
     */
    public function handleLine(string $jsonLine): ?array
    {
        try {
            $request = json_decode($jsonLine, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->errorResponse(null, -32700, 'Parse error');
        }

        if (!is_array($request)) {
            return $this->errorResponse(null, -32600, 'Invalid Request');
        }

        $id = $request['id'] ?? null;
        $method = $request['method'] ?? null;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        if (!is_string($method)) {
            return $this->errorResponse($id, -32600, 'Invalid Request');
        }

        if ($id === null) {
            // Notification (e.g. notifications/initialized) requires no response.
            return null;
        }

        return match ($method) {
            'initialize' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => (object) []],
                    'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
                ],
            ],
            'tools/list' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['tools' => $this->toolDefinitions()],
            ],
            'tools/call' => $this->handleToolCall($id, $params),
            default => $this->errorResponse($id, -32601, sprintf('Method not found: %s', $method)),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolCall(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            if ($name === 'preview_import') {
                $filePath = $this->requireStringArg($args, 'file_path');
                $page = $this->engine->preview($filePath, limit: 50, offset: 0);
                $token = $this->tokenStore->issue($filePath);

                return $this->toolSuccess($id, [
                    'approval_token' => $token,
                    'summary' => $page->summary->toArray(),
                    'sample_rows' => $page->rows,
                ]);
            }

            if ($name === 'apply_import') {
                $filePath = $this->requireStringArg($args, 'file_path');
                $token = $this->requireStringArg($args, 'approval_token');

                $this->tokenStore->consume($token, $filePath);
                $summary = $this->engine->execute($filePath, false);

                return $this->toolSuccess($id, [
                    'applied' => true,
                    'summary' => $summary->toArray(),
                ]);
            }

            return $this->errorResponse($id, -32602, sprintf('Unknown tool: %s', (string) $name));
        } catch (Throwable $e) {
            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'isError' => true,
                    'content' => [
                        ['type' => 'text', 'text' => $e->getMessage()],
                    ],
                ],
            ];
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    private function requireStringArg(array $args, string $key): string
    {
        $value = $args[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('Missing required argument: %s', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function toolSuccess(mixed $id, array $payload): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($payload, JSON_THROW_ON_ERROR)],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Dry-run an enrolment CSV and return diff summary plus an approval_token.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => ['type' => 'string'],
                    ],
                    'required' => ['file_path'],
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previously previewed CSV import. Requires approval_token.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => ['type' => 'string'],
                        'approval_token' => ['type' => 'string'],
                    ],
                    'required' => ['file_path', 'approval_token'],
                ],
            ],
        ];
    }
}
