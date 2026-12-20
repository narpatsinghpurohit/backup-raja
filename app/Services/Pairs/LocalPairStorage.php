<?php

namespace App\Services\Pairs;

use Illuminate\Contracts\Filesystem\Filesystem;

class LocalPairStorage implements PairStorage
{
    public function __construct(
        private Filesystem $disk,
        private string $path
    ) {}

    public function createFolder(string $path): string
    {
        $folder = ltrim(trim($this->path, '/')."/{$path}", '/');

        if (! $this->disk->makeDirectory($folder)) {
            throw new \RuntimeException("Could not create the folder {$folder} on the server.");
        }

        return $folder;
    }

    public function upload(string $localPath, string $folder, string $fileName): string
    {
        $stream = fopen($localPath, 'rb');

        try {
            if (! $this->disk->writeStream("{$folder}/{$fileName}", $stream)) {
                throw new \RuntimeException("Could not write {$fileName} to the server's disk. It may be full.");
            }
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return "{$folder}/{$fileName}";
    }

    public function download(string $file, string $localPath): void
    {
        $stream = $this->disk->readStream($file);

        if (! $stream) {
            throw new \RuntimeException("{$file} is no longer on the server.");
        }

        try {
            $target = fopen($localPath, 'wb');

            if (stream_copy_to_stream($stream, $target) !== $this->disk->size($file)) {
                throw new \RuntimeException("Could not read all of {$file}.");
            }
        } finally {
            fclose($stream);
            isset($target) && is_resource($target) && fclose($target);
        }
    }

    public function deleteFile(string $file): void
    {
        if ($this->disk->exists($file) && ! $this->disk->delete($file)) {
            throw new \RuntimeException("Could not delete {$file} from the server.");
        }
    }

    public function deleteFolder(string $folder, array $files): void
    {
        array_walk($files, fn ($file) => $this->deleteFile($file));

        // Anything else in there was not put there by Backup Raja
        if ($this->disk->exists($folder) && ! $this->disk->allFiles($folder)) {
            $this->disk->deleteDirectory($folder);
        }
    }
}
