<?php

namespace App\Services\Pairs;

/**
 * Where a pair saves its files. Folders and files are addressed by the references the storage itself returns.
 */
interface PairStorage
{
    /**
     * @param  string  $path  for example production-cluster/2026-12-19_02-00-00
     */
    public function createFolder(string $path): string;

    public function upload(string $localPath, string $folder, string $fileName): string;

    public function download(string $file, string $localPath): void;

    /**
     * Files that are already gone are not an error.
     */
    public function deleteFile(string $file): void;

    /**
     * @param  list<string>  $files  the files that were saved in it
     */
    public function deleteFolder(string $folder, array $files): void;
}
