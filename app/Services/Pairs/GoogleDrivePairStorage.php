<?php

namespace App\Services\Pairs;

use Google\Client as GoogleClient;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception as GoogleException;

class GoogleDrivePairStorage implements PairStorage
{
    private const FOLDER_TYPE = 'application/vnd.google-apps.folder';

    private const CHUNK_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private GoogleClient $client,
        private Drive $drive,
        private string $rootId
    ) {}

    public function createFolder(string $path): string
    {
        $parent = $this->rootId;

        foreach (explode('/', $path) as $name) {
            $parent = $this->findFolder($name, $parent) ?? $this->drive->files->create(
                new DriveFile(['name' => $name, 'mimeType' => self::FOLDER_TYPE, 'parents' => [$parent]]),
                ['fields' => 'id']
            )->getId();
        }

        return $parent;
    }

    public function upload(string $localPath, string $folder, string $fileName): string
    {
        $this->client->setDefer(true);

        try {
            $request = $this->drive->files->create(new DriveFile(['name' => $fileName, 'parents' => [$folder]]), ['fields' => 'id']);
        } finally {
            $this->client->setDefer(false);
        }

        $upload = new MediaFileUpload($this->client, $request, 'application/gzip', null, true, self::CHUNK_BYTES);
        $upload->setFileSize(filesize($localPath));
        $stream = fopen($localPath, 'rb');
        $result = false;

        try {
            while (! $result && ! feof($stream)) {
                $result = $upload->nextChunk(fread($stream, self::CHUNK_BYTES));
            }
        } finally {
            fclose($stream);
        }

        if (! $result instanceof DriveFile || ! $result->getId()) {
            throw new \RuntimeException("Google Drive did not confirm the upload of {$fileName}.");
        }

        return $result->getId();
    }

    public function download(string $file, string $localPath): void
    {
        // Straight to disk: the Drive library would hold the whole file in memory
        $response = $this->client->authorize()->request('GET', 'https://www.googleapis.com/drive/v3/files/'.rawurlencode($file).'?alt=media', [
            'sink' => $localPath,
            'http_errors' => false,
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException($response->getStatusCode() === 404
                ? 'This file is no longer in Google Drive.'
                : "Google Drive refused the download (error {$response->getStatusCode()}).");
        }
    }

    public function deleteFile(string $file): void
    {
        try {
            $this->drive->files->delete($file);
        } catch (GoogleException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function deleteFolder(string $folder, array $files): void
    {
        array_walk($files, fn ($file) => $this->deleteFile($file));

        // Anything else in there was not put there by Backup Raja
        if (! $this->list("'{$this->quote($folder)}' in parents and trashed=false")) {
            $this->deleteFile($folder);
        }
    }

    private function findFolder(string $name, string $parent): ?string
    {
        $found = $this->list("name='{$this->quote($name)}' and '{$this->quote($parent)}' in parents and mimeType='".self::FOLDER_TYPE."' and trashed=false");

        return $found ? $found[0]->getId() : null;
    }

    /**
     * @return list<DriveFile>
     */
    private function list(string $query): array
    {
        try {
            return $this->drive->files->listFiles(['q' => $query, 'fields' => 'files(id)', 'pageSize' => 1])->getFiles();
        } catch (GoogleException $e) {
            if ($e->getCode() === 404) {
                return [];
            }

            throw $e;
        }
    }

    private function quote(string $value): string
    {
        return addcslashes($value, "\\'");
    }
}
