<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\ImportException;

final class PreviewStorage
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir) && !mkdir($this->baseDir, 0775, true) && !is_dir($this->baseDir)) {
            throw new ImportException(sprintf('Cannot create upload directory: %s', $this->baseDir));
        }
    }

    /**
     * @return array{id: string, csv_path: string, rejects_path: string, filename: string, applied: bool}
     */
    public function createFromUpload(string $sourcePath, string $originalFilename): array
    {
        $id = bin2hex(random_bytes(16));
        $csvPath = $this->csvPath($id);
        $rejectsPath = $this->rejectsPath($id);
        $safeFilename = basename($originalFilename) !== '' ? basename($originalFilename) : 'upload.csv';

        if (!copy($sourcePath, $csvPath)) {
            throw new ImportException('Failed to store uploaded CSV file.');
        }

        $meta = [
            'id' => $id,
            'filename' => $safeFilename,
            'applied' => false,
            'created_at' => gmdate('c'),
        ];
        file_put_contents($this->metaPath($id), json_encode($meta, JSON_THROW_ON_ERROR));

        return [
            'id' => $id,
            'csv_path' => $csvPath,
            'rejects_path' => $rejectsPath,
            'filename' => $safeFilename,
            'applied' => false,
        ];
    }

    /**
     * @return ?array{id: string, csv_path: string, rejects_path: string, filename: string, applied: bool}
     */
    public function find(string $id): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return null;
        }

        $metaPath = $this->metaPath($id);
        $csvPath = $this->csvPath($id);
        if (!is_file($metaPath) || !is_file($csvPath)) {
            return null;
        }

        $raw = file_get_contents($metaPath);
        if ($raw === false) {
            return null;
        }

        $meta = json_decode($raw, true);
        if (!is_array($meta)) {
            return null;
        }

        return [
            'id' => $id,
            'csv_path' => $csvPath,
            'rejects_path' => $this->rejectsPath($id),
            'filename' => (string) ($meta['filename'] ?? 'upload.csv'),
            'applied' => (bool) ($meta['applied'] ?? false),
        ];
    }

    public function markApplied(string $id): void
    {
        $record = $this->find($id);
        if ($record === null) {
            return;
        }

        $meta = [
            'id' => $id,
            'filename' => $record['filename'],
            'applied' => true,
            'created_at' => gmdate('c'),
        ];
        file_put_contents($this->metaPath($id), json_encode($meta, JSON_THROW_ON_ERROR));
    }

    public function delete(string $id): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return;
        }

        foreach ([$this->csvPath($id), $this->rejectsPath($id), $this->metaPath($id)] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function csvPath(string $id): string
    {
        return $this->baseDir . '/' . $id . '.csv';
    }

    private function rejectsPath(string $id): string
    {
        return $this->baseDir . '/' . $id . '.rejects.csv';
    }

    private function metaPath(string $id): string
    {
        return $this->baseDir . '/' . $id . '.meta.json';
    }
}
