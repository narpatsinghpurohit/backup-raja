import type {
    ClusterContents,
    PairSourceOption,
} from '@/components/pairs/types';

async function request<T>(url: string, body?: object): Promise<T> {
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1];
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
        },
        credentials: 'same-origin',
        body: body && JSON.stringify(body),
    });
    const data = await response.json().catch(() => null);

    if (!response.ok || !data) {
        throw new Error(
            response.status === 419 || response.status === 401
                ? 'Your session has expired. Reload the page and try again.'
                : (data?.message ?? 'Something went wrong. Please try again.'),
        );
    }

    return data;
}

export const fetchDatabases = (sourceId: number): Promise<ClusterContents> =>
    request(`/pairs/sources/${sourceId}/databases`);

export const addCluster = (cluster: {
    name: string;
    uri: string;
}): Promise<ClusterContents & { source: PairSourceOption }> =>
    request('/pairs/sources', cluster);
