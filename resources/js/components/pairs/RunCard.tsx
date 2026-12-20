import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { ChevronDown, FileArchive, Folder } from 'lucide-react';
import { useState } from 'react';
import { formatDuration, formatSize, formatWhen, plural } from './format';
import { FileBadge, RunBadge } from './StatusBadge';
import type { FileStatus, PairFile, PairRun } from './types';
import { isActive } from './types';

interface Props {
    run: PairRun;
    timezone: string;
    now: string;
    /** Another backup of this pair is running, so this one cannot be tried again yet. */
    busy: boolean;
    canRestore: boolean;
    onRestore: (files: PairFile[]) => void;
    onRetry: () => void;
    onStop: () => void;
}

const BAR: Record<FileStatus, string> = {
    waiting: 'w-0',
    copying: 'w-1/2 animate-pulse bg-blue-600 dark:bg-blue-400',
    uploading: 'w-4/5 animate-pulse bg-blue-600 dark:bg-blue-400',
    saved: 'w-full bg-green-600 dark:bg-green-500',
    failed: 'w-full bg-red-600 dark:bg-red-500',
    stopped: 'w-0',
};

/** One backup: a folder, with the files in it when opened. */
export function RunCard({
    run,
    timezone,
    now,
    busy,
    canRestore,
    onRestore,
    onRetry,
    onStop,
}: Props) {
    const live = isActive(run.status);
    const [opened, setOpened] = useState(live);
    const open = live || opened;
    const saved = run.files.filter((file) => file.status === 'saved');
    const size = saved.reduce((total, file) => total + (file.size ?? 0), 0);
    const retryable =
        !live && (run.files.length === 0 || saved.length < run.files.length);

    const heading = (
        <>
            <Folder className="size-4 shrink-0" />
            <span className="font-medium whitespace-nowrap">
                {formatWhen(run.created_at, timezone, now)} {timezone}
            </span>
            <span className="order-last min-w-0 basis-full truncate font-mono text-[13px] text-muted-foreground sm:order-none sm:flex-1 sm:basis-0">
                {run.folder}
            </span>
            <span className="text-sm text-muted-foreground tabular-nums">
                {live
                    ? run.files.length > 0 &&
                      `${saved.length} of ${run.files.length} saved`
                    : [
                          plural(saved.length, 'file'),
                          saved.length > 0 && formatSize(size),
                          run.started_at &&
                              run.completed_at &&
                              formatDuration(run.started_at, run.completed_at),
                      ]
                          .filter(Boolean)
                          .join(', ')}
            </span>
            <span className="ml-auto sm:ml-0">
                <RunBadge run={run} />
            </span>
        </>
    );
    const headingClass =
        'flex w-full flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-3 text-left text-sm';

    return (
        <article className="overflow-hidden rounded-xl border bg-card shadow-sm">
            {live ? (
                <div className={headingClass}>
                    {heading}
                    <Button variant="outline" size="sm" onClick={onStop}>
                        Stop
                    </Button>
                </div>
            ) : (
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={() => setOpened(!opened)}
                    className={cn(
                        headingClass,
                        'cursor-pointer outline-none hover:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:ring-inset',
                    )}
                >
                    {heading}
                    <ChevronDown
                        className={cn(
                            'size-4 text-muted-foreground transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </button>
            )}

            {live && run.files.length > 0 && (
                <div
                    role="img"
                    aria-label={`${saved.length} of ${run.files.length} saved`}
                    className="flex gap-[3px] px-4 pb-3.5"
                >
                    {run.files.map((file) => (
                        <span
                            key={file.id}
                            className="h-1.5 flex-1 overflow-hidden rounded-full bg-border"
                        >
                            <span
                                className={cn(
                                    'block h-full rounded-full transition-[width] duration-500',
                                    BAR[file.status],
                                )}
                            />
                        </span>
                    ))}
                </div>
            )}

            {open && live && run.files.length === 0 && (
                <p className="border-t px-4 py-4 text-sm text-muted-foreground">
                    {run.started_at
                        ? 'Looking up what to back up.'
                        : 'Waiting for the queue worker to pick this up.'}
                </p>
            )}

            {open && run.error_message && (
                <p className="border-t px-4 py-3 text-sm break-words text-red-600 dark:text-red-400">
                    {run.error_message}
                </p>
            )}

            {open && run.files.length > 0 && (
                <ul className="border-t">
                    {run.files.map((file) => (
                        <li
                            key={file.id}
                            className="border-b px-4 py-1.5 text-sm last:border-b-0"
                        >
                            <div className="flex min-h-8 flex-wrap items-center gap-x-3 gap-y-1 sm:grid sm:grid-cols-[minmax(0,1fr)_120px_90px_90px]">
                                <span className="flex min-w-0 flex-1 items-center gap-2.5">
                                    <FileArchive className="size-4 shrink-0" />
                                    <span
                                        className="truncate font-mono text-[13px]"
                                        title={file.file_name}
                                    >
                                        {file.file_name}
                                    </span>
                                </span>
                                <span>
                                    <FileBadge status={file.status} />
                                </span>
                                <span className="text-right text-muted-foreground tabular-nums">
                                    {file.size !== null &&
                                        formatSize(file.size)}
                                </span>
                                <span className="text-right">
                                    {!live &&
                                        canRestore &&
                                        file.status === 'saved' && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    onRestore([file])
                                                }
                                                aria-label={`Restore ${file.name}`}
                                            >
                                                Restore
                                            </Button>
                                        )}
                                </span>
                            </div>
                            {file.error_message && (
                                <p className="pb-2 break-words text-red-600 sm:pl-6 dark:text-red-400">
                                    {file.error_message}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {open &&
                !live &&
                (retryable || (canRestore && saved.length > 1)) && (
                    <div className="flex flex-wrap items-center justify-end gap-2 border-t px-4 py-3">
                        {saved.length > 1 && (
                            <p className="mr-auto text-sm text-muted-foreground">
                                Every file here can be restored by itself.
                            </p>
                        )}
                        {retryable && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={onRetry}
                                disabled={busy}
                            >
                                {run.files.length === 0
                                    ? 'Try again'
                                    : `Try ${plural(run.files.length - saved.length, 'unsaved file')} again`}
                            </Button>
                        )}
                        {canRestore && saved.length > 1 && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => onRestore(saved)}
                            >
                                Restore all {saved.length}
                            </Button>
                        )}
                    </div>
                )}
        </article>
    );
}
