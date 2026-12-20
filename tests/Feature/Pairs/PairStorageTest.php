<?php

use App\Services\Pairs\GoogleDrivePairStorage;
use App\Services\Pairs\S3PairSource;
use App\Services\Pairs\S3PairStorage;
use Aws\CommandInterface;
use Aws\MockHandler as AwsMockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/pair-storage-'.uniqid();
    File::makeDirectory($this->directory);
});

afterEach(fn () => File::deleteDirectory($this->directory));

describe('S3', function () {
    beforeEach(function () {
        $this->objects = [];
        $this->pageSize = 1000;
        $bucket = function (CommandInterface $command) {
            $key = $command['Key'];

            switch ($command->getName()) {
                case 'PutObject':
                    $this->objects[$key] = (string) $command['Body'];

                    return new Result(['ObjectURL' => "https://bucket/{$key}"]);
                case 'GetObject':
                    file_put_contents($command['SaveAs'] ?? $command['@http']['sink'], $this->objects[$key]);

                    return new Result([]);
                case 'DeleteObject':
                    unset($this->objects[$key]);

                    return new Result([]);
                case 'ListObjectsV2':
                    $start = (int) $command['ContinuationToken'];
                    $keys = array_slice(array_keys($this->objects), $start, $this->pageSize);
                    $more = $start + $this->pageSize < count($this->objects);

                    return new Result([
                        'Contents' => array_map(fn ($key) => ['Key' => (string) $key], $keys),
                        'IsTruncated' => $more,
                        'NextContinuationToken' => $more ? (string) ($start + $this->pageSize) : null,
                    ]);
            }
        };
        $this->client = new S3Client([
            'version' => 'latest', 'region' => 'eu-west-1', 'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => new AwsMockHandler(array_fill(0, 50, $bucket)),
        ]);
    });

    it('stores, returns and deletes the files of a folder', function () {
        $storage = new S3PairStorage($this->client, 'bucket');
        $folder = $storage->createFolder('production/2026-12-19_02-00-00');
        file_put_contents("{$this->directory}/a", 'orders');

        $file = $storage->upload("{$this->directory}/a", $folder, 'orders.tar.gz');
        expect($this->objects)->toBe(['backups/production/2026-12-19_02-00-00/orders.tar.gz' => 'orders']);

        $storage->download($file, "{$this->directory}/b");
        expect(file_get_contents("{$this->directory}/b"))->toBe('orders');

        $this->objects['backups/production/2026-12-20_02-00-00/orders.tar.gz'] = 'newer';
        $storage->deleteFolder($folder, [$file]);
        expect($this->objects)->toBe(['backups/production/2026-12-20_02-00-00/orders.tar.gz' => 'newer']);
    });

    it('backs up every object, also beyond the first page, and restores them', function () {
        $this->pageSize = 2;
        $this->objects = ['a.txt' => 'A', 'folder/' => '', 'folder/b.txt' => 'B', 'folder/deep/c.txt' => 'C', '.hidden' => 'H'];
        $source = new S3PairSource($this->client, 'bucket');
        $archive = $source->backup('Files', $this->directory);

        expect(collect(explode("\n", trim(Process::run(['tar', '-tzf', $archive])->output())))->reject(fn ($path) => str_ends_with($path, '/'))->sort()->values()->all())
            ->toBe(['./.hidden', './a.txt', './folder/b.txt', './folder/deep/c.txt']);

        $this->objects = ['a.txt' => 'changed', 'other.txt' => 'stays'];
        File::makeDirectory("{$this->directory}/restore");
        $source->restore($archive, "{$this->directory}/restore", 'Files', 'Files', true, fn () => null);
        ksort($this->objects);
        expect($this->objects)->toBe(['.hidden' => 'H', 'a.txt' => 'A', 'folder/b.txt' => 'B', 'folder/deep/c.txt' => 'C', 'other.txt' => 'stays']);
    });

    it('does not call an empty bucket a backup', function () {
        (new S3PairSource($this->client, 'bucket'))->backup('Files', $this->directory);
    })->throws(RuntimeException::class, 'is empty');
});

describe('Google Drive', function () {
    beforeEach(function () {
        $this->requests = [];
        $this->drive = function (array $responses) {
            $stack = HandlerStack::create(new MockHandler($responses));
            $stack->push(Middleware::history($this->requests));
            $client = new GoogleClient;
            $client->setAccessToken(['access_token' => 'token', 'created' => time(), 'expires_in' => 3600]);
            $client->setHttpClient(new HttpClient(['handler' => $stack]));

            return new GoogleDrivePairStorage($client, new Drive($client), 'root-folder');
        };
        $this->json = fn (array $data) => new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
        $this->sent = fn (int $index) => $this->requests[$index]['request'];
    });

    it('reuses the folder of the pair and makes a new one for the backup', function () {
        $storage = ($this->drive)([($this->json)(['files' => [['id' => 'pair-folder']]]), ($this->json)(['files' => []]), ($this->json)(['id' => 'run-folder'])]);

        expect($storage->createFolder('production/2026-12-19'))->toBe('run-folder');
        parse_str(($this->sent)(0)->getUri()->getQuery(), $query);
        expect($query['q'])->toBe("name='production' and 'root-folder' in parents and mimeType='application/vnd.google-apps.folder' and trashed=false")
            ->and(json_decode(($this->sent)(2)->getBody(), true))->toMatchArray(['name' => '2026-12-19', 'parents' => ['pair-folder']]);
    });

    it('uploads into the folder in chunks', function () {
        file_put_contents("{$this->directory}/a", str_repeat('x', 9 * 1024 * 1024));
        $storage = ($this->drive)([
            new Response(200, ['Location' => 'https://upload.test/session']),
            new Response(308, ['Range' => 'bytes=0-8388607']),
            ($this->json)(['id' => 'file-id']),
        ]);

        expect($storage->upload("{$this->directory}/a", 'run-folder', 'orders.tar.gz'))->toBe('file-id')
            ->and((string) ($this->sent)(0)->getBody())->toContain('"parents":["run-folder"]')
            ->and(($this->sent)(2)->getHeaderLine('content-range'))->toBe('bytes 8388608-9437183/9437184');
    });

    it('downloads to disk and says when a file is gone', function () {
        $storage = ($this->drive)([new Response(200, [], 'contents'), new Response(404)]);
        $storage->download('file-id', "{$this->directory}/b");

        expect(file_get_contents("{$this->directory}/b"))->toBe('contents')
            ->and(fn () => $storage->download('file-id', "{$this->directory}/b"))->toThrow(RuntimeException::class, 'no longer in Google Drive');
    });

    it('deletes the folder once it is empty, and accepts that files are already gone', function () {
        $storage = ($this->drive)([new Response(204), new Response(404, [], '{}'), ($this->json)(['files' => []]), new Response(204)]);
        $storage->deleteFolder('run-folder', ['a', 'b']);

        expect(array_map(fn ($entry) => $entry['request']->getMethod().' '.basename($entry['request']->getUri()->getPath()), $this->requests))
            ->toBe(['DELETE a', 'DELETE b', 'GET files', 'DELETE run-folder']);
    });
});
