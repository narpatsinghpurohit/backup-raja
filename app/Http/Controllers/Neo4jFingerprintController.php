<?php

namespace App\Http\Controllers;

use App\Services\Neo4j\Neo4jCredentials;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class Neo4jFingerprintController extends Controller
{
    /**
     * Show the identity of an SSH server, so the user can confirm it before any credentials are sent.
     */
    public function __invoke(Request $request, SshConnectionFactory $factory): JsonResponse
    {
        $rules = Neo4jCredentials::rules(true);
        $validated = $request->validate([
            'host' => $rules['credentials.host'],
            'port' => $rules['credentials.port'],
        ], [
            'host.*' => 'Enter a host name or IP address, without http:// or a port.',
            'port.*' => 'The SSH port must be a number between 1 and 65535.',
        ]);

        try {
            return response()->json(['fingerprint' => $factory->fingerprint($validated['host'], (int) $validated['port'])]);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
