<?php

use App\Services\Pairs\MongoCluster;
use Illuminate\Support\Facades\File;

describe('the URI', function () {
    it('points at the whole cluster and keeps logging in where it did', function (string $saved, string $expected) {
        expect((new MongoCluster($saved))->uri())->toBe($expected);
    })->with([
        'no login' => ['mongodb://localhost:27017', 'mongodb://localhost:27017/'],
        'no login, with database' => ['mongodb://localhost/shop', 'mongodb://localhost/'],
        'login' => ['mongodb://u:p@host', 'mongodb://u:p@host/?authSource=admin'],
        'login against the database' => ['mongodb://u:p@host/shop', 'mongodb://u:p@host/?authSource=shop'],
        'explicit login database' => ['mongodb://u:p@host/shop?authSource=admin&tls=true', 'mongodb://u:p@host/?authSource=admin&tls=true'],
        'option in another case' => ['mongodb://u:p@host/shop?authsource=users', 'mongodb://u:p@host/?authsource=users'],
        'Atlas' => ['mongodb+srv://u:p@c0.ab1.mongodb.net/shop?retryWrites=true', 'mongodb+srv://u:p@c0.ab1.mongodb.net/?retryWrites=true&authSource=admin'],
        'another login method' => ['mongodb://u@host/shop?authMechanism=MONGODB-X509', 'mongodb://u@host/?authMechanism=MONGODB-X509'],
        'encoded password' => ['mongodb://u:a%40b%2Fc@host', 'mongodb://u:a%40b%2Fc@host/?authSource=admin'],
        'password that was not encoded' => ['mongodb://u:a@b/c?d@host', 'mongodb://u:a%40b%2Fc%3Fd@host/?authSource=admin'],
        'replica set' => ['mongodb://u:p@a:27017,b:27018/shop?replicaSet=rs0', 'mongodb://u:p@a:27017,b:27018/?replicaSet=rs0&authSource=shop'],
    ]);

    it('rejects anything else', function (string $uri) {
        new MongoCluster($uri);
    })->with(['localhost:27017', 'https://host', 'mongodb://', 'mongodb:///shop', 'mongodb://u:p@'])->throws(InvalidArgumentException::class);

    it('recognizes the same cluster', function () {
        $key = fn ($uri) => (new MongoCluster($uri))->key();

        expect($key('mongodb://u:p@a:27017,b/shop?authSource=admin'))->toBe($key('mongodb://u:other@B,a/auth?authSource=admin'))
            ->not->toBe($key('mongodb://v:p@a,b/?authSource=admin'))
            ->not->toBe($key('mongodb://u:p@a,c/?authSource=admin'));
    });
});

describe('running the tools', function () {
    beforeEach(function () {
        $this->cluster = new MongoCluster('mongodb://backup:top-secret@host:27018/shop');
        $this->directory = sys_get_temp_dir().'/cluster-test-'.uniqid();
        File::makeDirectory("{$this->directory}/bin", recursive: true);
        $this->path = getenv('PATH');
        putenv("PATH={$this->directory}/bin:{$this->path}");
        $_SERVER['PATH'] = getenv('PATH');
    });

    afterEach(function () {
        putenv("PATH={$this->path}");
        $_SERVER['PATH'] = $this->path;
        File::deleteDirectory($this->directory);
    });

    /** Put a stand-in for a MongoDB tool first in the PATH. It notes down how it was called. */
    function fakeTool(string $name, string $output = '', int $code = 0, string $then = ''): void
    {
        $directory = test()->directory;
        File::put("{$directory}/output", $output);
        File::put("{$directory}/bin/{$name}", <<<SH
            #!/bin/sh
            printf '%s\n' "\$@" > {$directory}/arguments
            config="\${1#--config=}"
            cp -p "\$config" {$directory}/config
            {$then}
            cat {$directory}/output >&2
            exit {$code}
            SH);
        chmod("{$directory}/bin/{$name}", 0755);
    }

    function toolArguments(): array
    {
        return file(test()->directory.'/arguments', FILE_IGNORE_NEW_LINES);
    }

    it('dumps one database without showing the password in the command', function () {
        fakeTool('mongodump', then: "mkdir {$this->directory}/orders");
        $this->cluster->dump('orders', $this->directory);

        expect(array_slice(toolArguments(), 1))->toBe(['--gzip', '--db=orders', "--out={$this->directory}"])
            ->and(implode(' ', toolArguments()))->not->toContain('top-secret')
            ->and(File::get("{$this->directory}/config"))->toBe('uri: "mongodb://backup:top-secret@host:27018/?authSource=shop"'."\n")
            ->and(fileperms("{$this->directory}/config") & 0777)->toBe(0600)
            ->and(file_exists(substr(toolArguments()[0], strlen('--config='))))->toBeFalse();
    });

    it('notices a database that is gone, which mongodump does not', function () {
        fakeTool('mongodump');
        $this->cluster->dump('orders', $this->directory);
    })->throws(RuntimeException::class, 'orders was not found on host:27018');

    it('explains failures without the password', function (string $output, int $code, string $message) {
        fakeTool('mongodump', $output, $code);

        expect(fn () => $this->cluster->dump('orders', $this->directory))->toThrow(fn (RuntimeException $e) => expect($e->getMessage())
            ->toBe($message)->not->toContain('top-secret'));
    })->with([
        'login' => ["2026-12-19T18:19:32.412+0530\tFailed: can't create session: failed to connect to mongodb://backup:top-secret@host:27018/?authSource=shop: auth error\n", 1, "can't create session: failed to connect to mongodb://backup:****@host:27018/?authSource=shop: auth error"],
        'rights' => ["2026-12-19T18:19:32.412+0530\tFailed: error getting collections for database `orders`: (Unauthorized) not authorized on orders to execute command { listCollections: 1 }\n", 1, 'This MongoDB user does not have the rights it needs on orders.'],
        'not installed' => ['sh: mongodump: not found', 127, 'mongodump is not installed on the Backup Raja server.'],
        'no explanation' => ['', 2, 'mongodump failed with exit code 2.'],
    ]);

    it('restores under another name', function () {
        fakeTool('mongorestore', "2026-12-19T18:19:31\t3000 document(s) restored successfully. 0 document(s) failed to restore.\n");

        expect($this->cluster->restore($this->directory, 'orders', 'copy', true))->toBe(['restored' => 3000, 'skipped' => 0])
            ->and(array_slice(toolArguments(), 1))->toBe([
                '--gzip', '--nsInclude=orders.*', '--nsFrom=orders.*', '--nsTo=copy.*', '--drop', $this->directory,
            ]);
    });

    it('never drops users', function () {
        fakeTool('mongorestore');
        $this->cluster->restore($this->directory, 'admin', 'admin', true);

        expect(toolArguments())->toContain('--nsInclude=admin.*')->not->toContain('--drop');
    });

    it('accepts documents that already exist only when merging', function () {
        fakeTool('mongorestore', "2026-12-19T18:19:31\tcontinuing through error: E11000 duplicate key error\n"
            ."2026-12-19T18:19:31\t10 document(s) restored successfully. 1 document(s) failed to restore.\n");

        expect($this->cluster->restore($this->directory, 'orders', 'orders', false))->toBe(['restored' => 10, 'skipped' => 1])
            ->and(fn () => $this->cluster->restore($this->directory, 'orders', 'orders', true))->toThrow(RuntimeException::class, '1 documents could not be restored');
    });

    it('reports other errors when merging', function () {
        fakeTool('mongorestore', "2026-12-19T18:19:31\tcontinuing through error: document is too large\n"
            ."2026-12-19T18:19:31\t10 document(s) restored successfully. 1 document(s) failed to restore."); // No line break at the end
        $this->cluster->restore($this->directory, 'orders', 'orders', false);
    })->throws(RuntimeException::class, 'document is too large');
});
