<?php

namespace App\Services\Pairs;

use App\Models\BackupPair;

/**
 * Something a pair can back up. Each file it lists is copied, stored and restored by itself.
 */
interface PairSource
{
    /**
     * @return list<array{name: string, file_name: string}>
     */
    public function files(BackupPair $pair): array;

    /**
     * @param  string  $directory  an empty temporary directory, removed afterwards
     * @return string the path of the finished archive
     */
    public function backup(string $name, string $directory): string;

    /**
     * @param  string  $directory  an empty temporary directory, removed afterwards
     * @param  callable(string, string): void  $log  receives a level and a message
     */
    public function restore(string $archive, string $directory, string $name, string $target, bool $replace, callable $log): void;
}
