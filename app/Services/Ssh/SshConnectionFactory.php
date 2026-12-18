<?php

namespace App\Services\Ssh;

use phpseclib3\Net\SSH2;

class SshConnectionFactory
{
    public function make(#[\SensitiveParameter] array $credentials): SshConnection
    {
        return new SshConnection($credentials);
    }

    /**
     * Read the server's fingerprint without logging in, so nothing secret is sent
     * before the user has confirmed that this is their server.
     */
    public function fingerprint(string $host, int $port): string
    {
        try {
            $ssh = new SSH2($host, $port, 10);
            $fingerprint = SshConnection::fingerprintFromKey($ssh->getServerPublicHostKey());
            $ssh->disconnect();

            return $fingerprint;
        } catch (SshException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new SshException("Could not reach an SSH server at {$host}:{$port}. Check the host and port, and that the server's firewall allows this server's IP.");
        }
    }
}
