<?php

namespace App\Services\Ssh;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

class SshConnection
{
    private const TRANSFER_TIMEOUT = 120;

    private ?SFTP $sftp = null;

    public function __construct(
        #[\SensitiveParameter] private array $credentials
    ) {}

    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * Same format as `ssh-keygen -lf`, so the user can compare the two.
     */
    public static function fingerprintFromKey(string|false $publicKey): string
    {
        $blob = $publicKey ? base64_decode(explode(' ', $publicKey)[1] ?? '', true) : false;

        if (! $blob) {
            throw new SshException('The server did not present a valid identity.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public function connect(): void
    {
        if ($this->sftp?->isConnected()) {
            return;
        }

        $host = $this->credentials['host'];
        $port = (int) $this->credentials['port'];

        try {
            $sftp = new SFTP($host, $port, 15);
            $hostKey = $sftp->getServerPublicHostKey();
        } catch (\Throwable) {
            throw new SshException("Could not reach an SSH server at {$host}:{$port}. Check the host and port, and that the server's firewall allows this server's IP.");
        }

        // Checked before logging in, so credentials are never sent to an impostor
        if (! hash_equals($this->credentials['host_fingerprint'] ?? '', self::fingerprintFromKey($hostKey))) {
            $sftp->disconnect();

            throw new SshException("The identity of {$host} does not match the fingerprint you confirmed. If the server was rebuilt, edit the connection and confirm the new fingerprint. Otherwise, do not continue.");
        }

        $secret = $this->loginSecret();

        try {
            $loggedIn = $sftp->login($this->credentials['username'], $secret);
        } catch (\Throwable) {
            $loggedIn = false;
        }

        if (! $loggedIn) {
            $sftp->disconnect();

            throw new SshException("{$host} refused the login for '{$this->credentials['username']}'. Check the username and the private key or password.");
        }

        $sftp->setKeepAlive(30);
        $this->sftp = $sftp;
    }

    public function disconnect(): void
    {
        try {
            $this->sftp?->disconnect();
        } catch (\Throwable) {
            // The connection is already gone
        }

        $this->sftp = null;
    }

    public function run(string $command, int $timeout = 60): SshResult
    {
        return $this->attempt(function (SFTP $sftp) use ($command, $timeout) {
            $sftp->setTimeout($timeout);
            $output = $sftp->exec('sh -c '.self::quote($command));

            if ($sftp->isTimeout()) {
                throw new SshException("The server did not answer within {$timeout} seconds.");
            }

            $exitCode = $sftp->getExitStatus();

            return new SshResult($exitCode === false ? 255 : $exitCode, (string) $output);
        });
    }

    public function upload(string $localPath, string $remotePath): void
    {
        $this->attempt(function (SFTP $sftp) use ($localPath, $remotePath) {
            $sftp->setTimeout(self::TRANSFER_TIMEOUT);
            $sftp->clearStatCache();

            if (! $sftp->put($remotePath, $localPath, SFTP::SOURCE_LOCAL_FILE) || $sftp->filesize($remotePath) !== filesize($localPath)) {
                throw new SshException("Uploading to {$remotePath} did not complete.");
            }
        });
    }

    public function download(string $remotePath, string $localPath): void
    {
        $this->attempt(function (SFTP $sftp) use ($remotePath, $localPath) {
            $sftp->setTimeout(self::TRANSFER_TIMEOUT);
            $sftp->clearStatCache();
            $expected = $sftp->filesize($remotePath);
            $complete = $expected !== false && $sftp->get($remotePath, $localPath);
            clearstatcache(true, $localPath);

            if (! $complete || filesize($localPath) !== $expected) {
                throw new SshException("Downloading {$remotePath} did not complete.");
            }
        });
    }

    /**
     * Any failure drops the connection, so that the next call starts with a clean one.
     */
    private function attempt(callable $callback): mixed
    {
        $this->connect();

        try {
            return $callback($this->sftp);
        } catch (SshException $e) {
            $this->disconnect();

            throw $e;
        } catch (\Throwable $e) {
            $this->disconnect();

            throw new SshException('The connection to the server was lost: '.$e->getMessage());
        }
    }

    private function loginSecret(): mixed
    {
        if ($this->credentials['auth_method'] === 'password') {
            return $this->credentials['password'];
        }

        try {
            return PublicKeyLoader::loadPrivateKey(
                $this->credentials['private_key'],
                ($this->credentials['passphrase'] ?? '') ?: false
            );
        } catch (\Throwable) {
            throw new SshException('The private key could not be read. Paste the whole .pem file, and check the passphrase if the key has one.');
        }
    }
}
