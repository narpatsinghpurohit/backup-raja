<?php

namespace App\Services\Pairs;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;

class S3PairStorage implements PairStorage
{
    public const ROOT = 'backups';

    public function __construct(
        private S3Client $client,
        private string $bucket
    ) {}

    public function createFolder(string $path): string
    {
        return self::ROOT."/{$path}"; // S3 has no folders, only names with slashes in them
    }

    public function upload(string $localPath, string $folder, string $fileName): string
    {
        $stream = fopen($localPath, 'rb');

        try {
            // Switches to a multipart upload by itself, which files over 5 GB need
            $this->client->upload($this->bucket, "{$folder}/{$fileName}", $stream);
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return "{$folder}/{$fileName}";
    }

    public function download(string $file, string $localPath): void
    {
        $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $file, 'SaveAs' => $localPath]);
    }

    public function deleteFile(string $file): void
    {
        try {
            $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $file]);
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchKey') {
                throw $e;
            }
        }
    }

    public function deleteFolder(string $folder, array $files): void
    {
        array_walk($files, fn ($file) => $this->deleteFile($file));
    }
}
