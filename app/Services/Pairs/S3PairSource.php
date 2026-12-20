<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class S3PairSource implements PairSource
{
    public function __construct(
        private S3Client $client,
        private string $bucket
    ) {}

    public function files(BackupPair $pair): array
    {
        $connection = $pair->sourceConnection;

        return [['name' => $connection->name, 'file_name' => (Str::slug($connection->name) ?: 'files').'.tar.gz']];
    }

    public function backup(string $name, string $directory): string
    {
        $count = 0;
        File::ensureDirectoryExists("{$directory}/files");

        // S3 lists 1,000 objects at a time
        foreach ($this->client->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                if (str_ends_with($object['Key'], '/')) {
                    continue; // A placeholder for an empty folder
                }

                if (in_array('..', explode('/', $object['Key']), true)) {
                    throw new \RuntimeException("The object name {$object['Key']} cannot be stored as a file.");
                }

                $path = "{$directory}/files/{$object['Key']}";
                File::ensureDirectoryExists(dirname($path));
                $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $object['Key'], 'SaveAs' => $path]);
                $count++;
            }
        }

        if ($count === 0) {
            throw new \RuntimeException("The bucket {$this->bucket} is empty, so there is nothing to back up.");
        }

        TarArchive::create("{$directory}/files", "{$directory}/files.tar.gz");
        File::deleteDirectory("{$directory}/files");

        return "{$directory}/files.tar.gz";
    }

    public function restore(string $archive, string $directory, string $name, string $target, bool $replace, callable $log): void
    {
        TarArchive::extract($archive, $directory);

        $files = File::allFiles($directory, true);
        $log('info', number_format(count($files))." files to upload to {$this->bucket}");

        foreach ($files as $file) {
            $stream = fopen($file->getPathname(), 'rb');
            $this->client->upload($this->bucket, $file->getRelativePathname(), $stream);
            is_resource($stream) && fclose($stream);
        }

        $log('info', 'All files uploaded');
    }
}
