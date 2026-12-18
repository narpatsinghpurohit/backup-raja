function getCsrfToken(): string {
  const cookie = document.cookie
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith('XSRF-TOKEN='));

  return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}

/** Ask the server for its SSH fingerprint. No login details are sent. */
export async function fetchFingerprint(host: string, port: string): Promise<string> {
  const response = await fetch('/api/neo4j/fingerprint', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-XSRF-TOKEN': getCsrfToken(),
    },
    credentials: 'same-origin',
    body: JSON.stringify({ host, port }),
  });

  if (response.status === 419) {
    throw new Error('Session expired. Please refresh the page and try again.');
  }

  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(data.message || `Request failed with status ${response.status}`);
  }

  return data.fingerprint;
}
