<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body = '',
        public ?string $filePath = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(int $status, array $data): self
    {
        return new self(
            status: $status,
            headers: ['Content-Type' => 'application/json; charset=utf-8'],
            body: json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    public static function fileDownload(string $filePath, string $downloadName, string $contentType): self
    {
        return new self(
            status: 200,
            headers: [
                'Content-Type' => $contentType,
                'Content-Disposition' => sprintf('attachment; filename="%s"', $downloadName),
            ],
            filePath: $filePath,
        );
    }

    public function send(string $corsOrigin = '*'): void
    {
        http_response_code($this->status);
        header('Access-Control-Allow-Origin: ' . $corsOrigin);
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');

        foreach ($this->headers as $name => $value) {
            header(sprintf('%s: %s', $name, $value));
        }

        if ($this->filePath !== null) {
            readfile($this->filePath);
            return;
        }

        echo $this->body;
    }
}
