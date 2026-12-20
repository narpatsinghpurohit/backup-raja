import { cn } from '@/lib/utils';
import type { FileStatus, PairRun } from './types';

type Tone = 'good' | 'bad' | 'warn' | 'busy' | 'quiet';

const TONES: Record<Tone, string> = {
    good: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    bad: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    warn: 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200',
    busy: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    quiet: 'bg-muted text-muted-foreground',
};

export function ToneBadge({
    tone,
    children,
}: {
    tone: Tone;
    children: React.ReactNode;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                TONES[tone],
            )}
        >
            {children}
        </span>
    );
}

export function RunBadge({ run }: { run: PairRun }) {
    const saved = run.files.filter((file) => file.status === 'saved').length;

    switch (run.status) {
        case 'pending':
            return <ToneBadge tone="busy">Starting</ToneBadge>;
        case 'running':
            return <ToneBadge tone="busy">Backing up</ToneBadge>;
        case 'completed':
            return <ToneBadge tone="good">Completed</ToneBadge>;
        case 'partial':
            return (
                <ToneBadge tone="warn">
                    {saved} of {run.files.length} saved
                </ToneBadge>
            );
        case 'stopped':
            return <ToneBadge tone="quiet">Stopped</ToneBadge>;
        default:
            return <ToneBadge tone="bad">Failed</ToneBadge>;
    }
}

const FILE_STATUSES: Record<FileStatus, [Tone, string]> = {
    waiting: ['quiet', 'Waiting'],
    copying: ['busy', 'Copying'],
    uploading: ['busy', 'Uploading'],
    saved: ['good', 'Saved'],
    failed: ['bad', 'Failed'],
    stopped: ['quiet', 'Stopped'],
};

export function FileBadge({ status }: { status: FileStatus }) {
    const [tone, label] = FILE_STATUSES[status];

    return <ToneBadge tone={tone}>{label}</ToneBadge>;
}
