export interface PairConnection {
    id: number;
    name: string;
    type: string;
    detail: string | null;
}

export interface PairDestination extends PairConnection {
    /** The path that pairs save below. */
    root: string;
    /** On the server's public disk, where a link is enough to open a file. */
    is_public: boolean;
}

export interface PairSourceOption extends PairConnection {
    /** Where a new pair keeps its backups, below the destination. */
    folder: string;
    /** Names of every saved connection to this source. */
    connections: string[];
    ids: number[];
}

export type Frequency = 'hourly' | 'daily' | 'weekly' | 'monthly' | 'custom';

export interface Pair {
    id: number;
    name: string;
    source: PairConnection;
    destination: PairDestination;
    folder: string;
    scope: 'all' | 'selected';
    databases: string[];
    database_count: number | null;
    include_users: boolean;
    is_scheduled: boolean;
    frequency: Frequency | null;
    cron_expression: string | null;
    time: string | null;
    weekday: number | null;
    month_day: number | null;
    next_run_at: string | null;
    retention_count: number | null;
    retention_days: number | null;
}

export type FileStatus =
    | 'waiting'
    | 'copying'
    | 'uploading'
    | 'saved'
    | 'failed'
    | 'stopped';

export interface PairFile {
    id: number;
    name: string;
    file_name: string;
    status: FileStatus;
    size: number | null;
    error_message: string | null;
}

export type RunStatus =
    | 'pending'
    | 'running'
    | 'completed'
    | 'partial'
    | 'failed'
    | 'stopped';

export interface PairRun {
    id: number;
    status: RunStatus;
    folder: string;
    created_at: string;
    started_at: string | null;
    completed_at: string | null;
    error_message: string | null;
    files: PairFile[];
}

export interface ClusterContents {
    databases: { name: string; size: number }[];
    /** False when this MongoDB user can only see some of the databases. */
    complete: boolean;
    can_include_users: boolean;
}

/** The file that holds a cluster's users and roles. */
export const USERS_DATABASE = 'admin';

export const isActive = (status: string): boolean =>
    status === 'pending' || status === 'running';
