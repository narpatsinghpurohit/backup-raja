import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { fetchFingerprint } from '@/services/neo4j-api';
import { ShieldCheck } from 'lucide-react';

export const NEO4J_DEFAULTS: Record<string, string> = {
  host: '',
  port: '22',
  username: '',
  auth_method: 'key',
  private_key: '',
  passphrase: '',
  password: '',
  database: 'neo4j',
  service_manager: 'neo4j',
  remote_path: 'dumps',
  host_fingerprint: '',
  accepts_downtime: '',
};

export const pickNeo4jCredentials = (credentials: Record<string, string>): Record<string, string> =>
  Object.fromEntries(Object.keys(NEO4J_DEFAULTS).map((field) => [field, credentials[field] ?? '']));

interface Neo4jFieldsProps {
  credentials: Record<string, string>;
  errors: Record<string, string | undefined>;
  onChange: (field: string, value: string) => void;
  /** Editing: an empty key or password keeps the saved one. */
  hasSavedSecret?: boolean;
  wrapHost?: (content: React.ReactNode) => React.ReactNode;
}

export function Neo4jFields({
  credentials,
  errors,
  onChange,
  hasSavedSecret = false,
  wrapHost = (content) => content,
}: Neo4jFieldsProps) {
  const [checking, setChecking] = useState(false);
  const [checkError, setCheckError] = useState<string | null>(null);
  const [foundFingerprint, setFoundFingerprint] = useState<string | null>(null);

  const usesKey = credentials.auth_method !== 'password';
  const secretHint = hasSavedSecret ? 'Leave empty to keep the saved one' : undefined;

  const errorFor = (field: string) =>
    errors[`credentials.${field}`] && (
      <p className="mt-1 text-sm text-red-500">{errors[`credentials.${field}`]}</p>
    );

  // A confirmed fingerprint belongs to one server only
  const changeServer = (field: 'host' | 'port', value: string) => {
    onChange(field, value);
    onChange('host_fingerprint', '');
    setFoundFingerprint(null);
    setCheckError(null);
  };

  const checkServer = async () => {
    setChecking(true);
    setCheckError(null);
    setFoundFingerprint(null);
    onChange('host_fingerprint', '');
    try {
      setFoundFingerprint(await fetchFingerprint(credentials.host, credentials.port));
    } catch (error) {
      setCheckError(error instanceof Error ? error.message : 'Could not check the server');
    } finally {
      setChecking(false);
    }
  };

  const fingerprint = foundFingerprint || credentials.host_fingerprint;

  return (
    <>
      <div className="grid gap-4 sm:grid-cols-[1fr_7rem]">
        {wrapHost(
          <div>
            <Label htmlFor="host">Server Host</Label>
            <Input
              id="host"
              value={credentials.host}
              onChange={(e) => changeServer('host', e.target.value.trim())}
              placeholder="IP address or host name"
              required
            />
            {errorFor('host')}
          </div>
        )}
        <div>
          <Label htmlFor="port">SSH Port</Label>
          <Input
            id="port"
            type="number"
            min={1}
            max={65535}
            value={credentials.port}
            onChange={(e) => changeServer('port', e.target.value)}
            required
          />
          {errorFor('port')}
        </div>
      </div>

      <div className="space-y-3 rounded-lg border bg-muted/30 p-4">
        <div className="flex items-center justify-between gap-4">
          <div>
            <p className="text-sm font-medium">Server identity</p>
            <p className="text-xs text-muted-foreground">
              Confirm this once. Backup Raja refuses to log in if it ever changes.
            </p>
          </div>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={checkServer}
            disabled={checking || !credentials.host || !credentials.port}
          >
            <ShieldCheck className="mr-2 h-4 w-4" />
            {checking ? 'Checking...' : 'Check server'}
          </Button>
        </div>
        {checkError && <p className="text-sm text-red-500">{checkError}</p>}
        {fingerprint && (
          <>
            <p className="font-mono text-xs break-all">{fingerprint}</p>
            <div className="flex items-start gap-2">
              <Checkbox
                id="confirm_fingerprint"
                className="border-muted-foreground"
                checked={credentials.host_fingerprint === fingerprint}
                onCheckedChange={(checked) => {
                  setFoundFingerprint(fingerprint);
                  onChange('host_fingerprint', checked ? fingerprint : '');
                }}
              />
              <Label htmlFor="confirm_fingerprint" className="text-sm leading-snug font-normal">
                This is my server
              </Label>
            </div>
            <p className="text-xs text-muted-foreground">
              To compare, run this on the server:{' '}
              <code>for f in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf $f; done</code>
            </p>
          </>
        )}
        {errorFor('host_fingerprint')}
      </div>

      <div>
        <Label htmlFor="username">SSH Username</Label>
        <Input
          id="username"
          value={credentials.username}
          onChange={(e) => onChange('username', e.target.value)}
          placeholder="ubuntu"
          autoComplete="off"
          required
        />
        <p className="mt-1 text-xs text-muted-foreground">Needs sudo without a password prompt, or use root.</p>
        {errorFor('username')}
      </div>

      <div>
        <Label htmlFor="auth_method">Login Method</Label>
        <Select value={credentials.auth_method} onValueChange={(value) => onChange('auth_method', value)}>
          <SelectTrigger id="auth_method">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="key">Private key (.pem)</SelectItem>
            <SelectItem value="password">Password</SelectItem>
          </SelectContent>
        </Select>
        {errorFor('auth_method')}
      </div>

      {usesKey ? (
        <>
          <div>
            <Label htmlFor="private_key">Private Key</Label>
            <textarea
              id="private_key"
              value={credentials.private_key}
              onChange={(e) => onChange('private_key', e.target.value)}
              placeholder={secretHint ?? 'Paste the whole .pem file here'}
              rows={5}
              spellCheck={false}
              autoComplete="off"
              className="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-xs shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
              required={!hasSavedSecret}
            />
            {errorFor('private_key')}
          </div>
          <div>
            <Label htmlFor="passphrase">Key Passphrase (Optional)</Label>
            <Input
              id="passphrase"
              type="password"
              value={credentials.passphrase}
              onChange={(e) => onChange('passphrase', e.target.value)}
              placeholder="Only if the key has one"
              autoComplete="new-password"
            />
            {errorFor('passphrase')}
          </div>
        </>
      ) : (
        <div>
          <Label htmlFor="password">SSH Password</Label>
          <Input
            id="password"
            type="password"
            value={credentials.password}
            onChange={(e) => onChange('password', e.target.value)}
            placeholder={secretHint}
            autoComplete="new-password"
            required={!hasSavedSecret}
          />
          {errorFor('password')}
        </div>
      )}

      <div>
        <Label htmlFor="database">Database Name</Label>
        <Input
          id="database"
          value={credentials.database}
          onChange={(e) => onChange('database', e.target.value)}
          required
        />
        {errorFor('database')}
      </div>

      <details
        className="rounded-lg border p-4"
        // Never hide an error in here
        open={errors['credentials.remote_path'] || errors['credentials.service_manager'] ? true : undefined}
      >
        <summary className="cursor-pointer text-sm font-medium">Advanced settings</summary>
        <div className="mt-4 space-y-4">
          <div>
            <Label htmlFor="service_manager">How to stop and start Neo4j</Label>
            <Select value={credentials.service_manager} onValueChange={(value) => onChange('service_manager', value)}>
              <SelectTrigger id="service_manager">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="neo4j">neo4j stop / neo4j start</SelectItem>
                <SelectItem value="systemctl">systemctl stop / start neo4j</SelectItem>
              </SelectContent>
            </Select>
            {errorFor('service_manager')}
          </div>
          <div>
            <Label htmlFor="remote_path">Temporary folder on the server</Label>
            <Input
              id="remote_path"
              value={credentials.remote_path}
              onChange={(e) => onChange('remote_path', e.target.value)}
            />
            <p className="mt-1 text-xs text-muted-foreground">
              Inside the SSH user&apos;s home folder, unless it starts with a slash. Needs room for one dump.
            </p>
            {errorFor('remote_path')}
          </div>
        </div>
      </details>

      <div className="flex items-start gap-3 rounded-lg border border-orange-200 bg-orange-50 p-4 dark:border-orange-900 dark:bg-orange-950">
        <Checkbox
          id="accepts_downtime"
          className="mt-0.5 border-muted-foreground"
          checked={credentials.accepts_downtime === '1'}
          onCheckedChange={(checked) => onChange('accepts_downtime', checked ? '1' : '')}
        />
        <div>
          <Label htmlFor="accepts_downtime" className="text-sm leading-snug font-medium">
            I understand that Neo4j goes offline during every backup and restore
          </Label>
          <p className="mt-1 text-xs text-muted-foreground">
            Saving this connection only checks the server. It does not stop Neo4j.
          </p>
          {errorFor('accepts_downtime')}
        </div>
      </div>
    </>
  );
}
