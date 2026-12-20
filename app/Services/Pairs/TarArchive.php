<?php

namespace App\Services\Pairs;

use Illuminate\Support\Facades\Process;

class TarArchive
{
    public static function create(string $directory, string $archive): void
    {
        self::run(['tar', '-czf', $archive, '-C', $directory, '.'], 'Could not create the archive');
    }

    public static function extract(string $archive, string $directory): void
    {
        self::run(['tar', '-xzf', $archive, '-C', $directory], 'Could not open the archive');
    }

    private static function run(array $command, string $problem): void
    {
        $result = Process::timeout(3000)->run($command);

        if ($result->failed()) {
            throw new \RuntimeException("{$problem}: ".mb_strimwidth(trim($result->errorOutput()), 0, 300, '…'));
        }
    }
}
