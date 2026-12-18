<?php

namespace App\Services\Neo4j;

class Neo4jCredentials
{
    private const PUBLIC_FIELDS = [
        'host', 'port', 'username', 'auth_method', 'database', 'service_manager', 'remote_path', 'host_fingerprint',
    ];

    /**
     * The values end up in commands on the Neo4j server, so the formats are strict.
     *
     * @param  bool  $secretsRequired  false when editing, where an empty secret means "keep the saved one"
     */
    public static function rules(bool $secretsRequired): array
    {
        $secret = $secretsRequired ? 'required_if' : 'exclude_unless';

        return [
            'credentials.host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.:-]*[A-Za-z0-9])?$/D'],
            'credentials.port' => ['required', 'integer', 'between:1,65535'],
            'credentials.username' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z_][A-Za-z0-9_.-]*$/D'],
            'credentials.auth_method' => ['required', 'in:key,password'],
            'credentials.private_key' => [$secret.':credentials.auth_method,key', 'nullable', 'string', 'max:20000'],
            'credentials.passphrase' => ['nullable', 'string', 'max:1000'],
            'credentials.password' => [$secret.':credentials.auth_method,password', 'nullable', 'string', 'max:1000'],
            'credentials.database' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9.-]{2,62}$/D'],
            'credentials.service_manager' => ['required', 'in:neo4j,systemctl'],
            'credentials.remote_path' => ['required', 'string', 'max:255', 'regex:/^(?!.*\.\.)[A-Za-z0-9_.\/][A-Za-z0-9_.\/-]*$/D'],
            'credentials.host_fingerprint' => ['required', 'string', 'regex:/^SHA256:[A-Za-z0-9+\/]{43}$/D'],
            'credentials.accepts_downtime' => ['accepted'],
        ];
    }

    public static function messages(): array
    {
        return [
            'credentials.host.required' => 'The server host is required.',
            'credentials.host.regex' => 'Enter a host name or IP address, without http:// or a port.',
            'credentials.port.*' => 'The SSH port must be a number between 1 and 65535.',
            'credentials.username.required' => 'The SSH username is required.',
            'credentials.username.regex' => 'The SSH username contains characters that are not allowed.',
            'credentials.private_key.required_if' => 'The private key is required.',
            'credentials.password.required_if' => 'The SSH password is required.',
            'credentials.database.regex' => 'A Neo4j database name has 3 to 63 letters, numbers, dots or dashes, and starts with a letter.',
            'credentials.remote_path.required' => 'The temporary folder is required.',
            'credentials.remote_path.regex' => 'The temporary folder may only contain letters, numbers, dots, dashes, underscores and slashes.',
            'credentials.host_fingerprint.*' => 'Check the server and confirm its fingerprint first.',
            'credentials.accepts_downtime.accepted' => 'Please confirm that Neo4j may go offline during backups and restores.',
        ];
    }

    /**
     * What gets stored: known fields only, with just the secret that is in use.
     */
    public static function normalize(#[\SensitiveParameter] array $credentials): array
    {
        $usesKey = ($credentials['auth_method'] ?? 'key') === 'key';
        $secrets = $usesKey ? ['private_key', 'passphrase'] : ['password'];

        $stored = self::withoutSecrets($credentials);
        $stored['port'] = (int) ($stored['port'] ?? 22);

        foreach ($secrets as $field) {
            $stored[$field] = (string) ($credentials[$field] ?? '');
        }

        return $stored;
    }

    /**
     * Combine an edit with the saved connection, keeping the saved secret if none was entered.
     */
    public static function merge(#[\SensitiveParameter] array $new, #[\SensitiveParameter] array $saved): array
    {
        $merged = self::normalize($new);
        $secret = $merged['auth_method'] === 'key' ? 'private_key' : 'password';

        if ($merged[$secret] === '') {
            $merged[$secret] = $saved[$secret] ?? '';

            if ($secret === 'private_key' && $merged['passphrase'] === '') {
                $merged['passphrase'] = $saved['passphrase'] ?? '';
            }
        }

        if ($merged[$secret] === '') {
            throw new \InvalidArgumentException($secret === 'private_key' ? 'The private key is required.' : 'The SSH password is required.');
        }

        return $merged;
    }

    /**
     * Safe to send to the browser.
     */
    public static function withoutSecrets(#[\SensitiveParameter] array $credentials): array
    {
        return array_intersect_key($credentials, array_flip(self::PUBLIC_FIELDS));
    }
}
