import { Neo4jDowntimeNotice } from '@/components/connections/Neo4jDowntimeNotice';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import { AlertTriangle, Database, FileArchive, Folder } from 'lucide-react';
import { formatSize } from './format';
import { Wire } from './PairEnds';
import type { ClusterContents, PairConnection } from './types';
import { USERS_DATABASE } from './types';

export interface ClusterLookup {
    contents?: ClusterContents;
    problem?: string;
}

interface Props {
    source?: PairConnection;
    folder: string;
    scope: 'all' | 'selected';
    /** Null until the user changes a tick, which means all of them. */
    databases: string[] | null;
    includeUsers: boolean;
    lookup?: ClusterLookup;
    onScope: (scope: 'all' | 'selected') => void;
    onDatabases: (databases: string[]) => void;
    onIncludeUsers: (include: boolean) => void;
    onRetry: () => void;
    error?: string;
}

const SCOPES = [
    {
        value: 'all',
        title: 'Whole cluster',
        help: 'Every database, including ones you add later',
    },
    {
        value: 'selected',
        title: 'Selected databases',
        help: 'Only the ones you tick',
    },
] as const;

/** A database on the left, the file it becomes on the right. */
function Row({
    left,
    right,
    head = false,
    skipped = false,
}: {
    left: React.ReactNode;
    right: React.ReactNode;
    head?: boolean;
    skipped?: boolean;
}) {
    return (
        <div
            className={cn(
                'grid min-h-10 grid-cols-[minmax(0,1fr)_34px_minmax(0,1fr)] items-center border-b text-sm last:border-b-0 sm:grid-cols-[minmax(0,1fr)_64px_minmax(0,1fr)]',
                head && 'bg-muted',
                skipped && 'text-muted-foreground',
            )}
        >
            <div className="flex min-w-0 items-center gap-2.5 py-2 pl-4">
                {left}
            </div>
            {head || skipped ? (
                <span />
            ) : (
                <Wire thin className="mx-2 sm:mx-3.5" />
            )}
            <div className="flex min-w-0 items-center gap-2.5 py-2 pr-4">
                {right}
            </div>
        </div>
    );
}

const FileName = ({ name }: { name: string }) => (
    <>
        <FileArchive className="hidden size-4 shrink-0 sm:block" />
        <span className="truncate font-mono text-[13px]" title={name}>
            {name}
        </span>
    </>
);

export function WhatGetsSaved({
    source,
    folder,
    scope,
    databases,
    includeUsers,
    lookup,
    onScope,
    onDatabases,
    onIncludeUsers,
    onRetry,
    error,
}: Props) {
    const isMongo = !source || source.type === 'mongodb';
    const found = lookup?.contents?.databases ?? [];
    const names = found.map((database) => database.name);
    const ticked = databases ?? names;
    // Ticked earlier, but the cluster does not list them any more
    const missing = lookup?.contents
        ? ticked.filter((name) => !names.includes(name))
        : [];

    const tick = (name: string, on: boolean) =>
        onDatabases(
            on ? [...ticked, name] : ticked.filter((other) => other !== name),
        );

    const head = source && (
        <Row
            head
            left={
                <>
                    <Database className="hidden size-4 shrink-0 sm:block" />
                    <span className="truncate">{source.name}</span>
                </>
            }
            right={
                <>
                    <Folder className="hidden size-4 shrink-0 sm:block" />
                    <span className="font-mono text-[13px] break-all">
                        {folder}/date_time/
                    </span>
                </>
            }
        />
    );

    return (
        <section>
            <h2 className="text-lg font-semibold">What gets saved</h2>
            <p className="mt-1 max-w-[64ch] text-sm text-muted-foreground">
                {isMongo
                    ? 'Each backup makes a new folder. Every database becomes its own file inside it, so you can restore one without touching the rest.'
                    : 'Each backup makes a new folder with one file in it.'}
            </p>

            {source && !isMongo && (
                <>
                    <Neo4jDowntimeNotice connection={source} />
                    <div className="mt-4 overflow-hidden rounded-xl border bg-card shadow-sm">
                        {head}
                        <Row
                            left={
                                source.type === 's3'
                                    ? 'All files in the bucket'
                                    : 'The whole graph'
                            }
                            right={
                                <FileName
                                    name={
                                        source.type === 's3'
                                            ? 'One .tar.gz file'
                                            : 'One .dump file'
                                    }
                                />
                            }
                        />
                    </div>
                </>
            )}

            {isMongo && (
                <div
                    role="radiogroup"
                    aria-label="Databases to back up"
                    className="mt-4 grid gap-2 sm:grid-cols-2"
                >
                    {SCOPES.map((option) => (
                        <label
                            key={option.value}
                            className="flex cursor-pointer gap-3 rounded-lg border bg-card px-3.5 py-3 text-sm hover:bg-muted/60 has-checked:border-primary has-checked:ring-1 has-checked:ring-primary has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                        >
                            <input
                                type="radio"
                                name="scope"
                                value={option.value}
                                checked={scope === option.value}
                                onChange={() => onScope(option.value)}
                                className="mt-0.5 size-4 shrink-0 accent-primary outline-none"
                            />
                            <span>
                                <span className="block font-medium">
                                    {option.title}
                                </span>
                                <span className="text-muted-foreground">
                                    {option.help}
                                </span>
                            </span>
                        </label>
                    ))}
                </div>
            )}

            {!source && (
                <p className="mt-3 rounded-xl border border-dashed p-5 text-center text-sm text-muted-foreground">
                    Choose a MongoDB source above to see its databases.
                </p>
            )}

            {source && isMongo && lookup?.problem && (
                <div
                    role="alert"
                    className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300"
                >
                    <p className="min-w-0 flex-1 break-words">
                        {lookup.problem}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={onRetry}
                    >
                        Try again
                    </Button>
                </div>
            )}

            {source && isMongo && !lookup?.problem && (
                <div className="mt-3 overflow-hidden rounded-xl border bg-card shadow-sm">
                    {head}
                    {!lookup?.contents && (
                        <p
                            role="status"
                            className="p-5 text-center text-sm text-muted-foreground"
                        >
                            Looking up the databases
                        </p>
                    )}
                    {lookup?.contents && !lookup.contents.complete && (
                        <p className="flex items-start gap-2.5 border-b bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/20 dark:text-amber-200">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            This MongoDB user may not see every database. Give
                            it the "backup" role to be sure the whole cluster is
                            saved.
                        </p>
                    )}
                    {lookup?.contents && names.length === 0 && (
                        <p className="p-5 text-center text-sm text-muted-foreground">
                            This user cannot see any databases here.
                        </p>
                    )}
                    {found.map(({ name, size }) => {
                        const saved = scope === 'all' || ticked.includes(name);
                        const details = (
                            <>
                                <span className="truncate" title={name}>
                                    {name}
                                </span>
                                <span className="ml-auto text-muted-foreground tabular-nums">
                                    {formatSize(size)}
                                </span>
                            </>
                        );

                        return (
                            <Row
                                key={name}
                                skipped={!saved}
                                left={
                                    scope === 'all' ? (
                                        details
                                    ) : (
                                        <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-2.5">
                                            <Checkbox
                                                checked={saved}
                                                onCheckedChange={(on) =>
                                                    tick(name, on === true)
                                                }
                                            />
                                            {details}
                                        </label>
                                    )
                                }
                                right={
                                    saved ? (
                                        <FileName name={`${name}.tar.gz`} />
                                    ) : (
                                        'Not saved'
                                    )
                                }
                            />
                        );
                    })}
                    {scope === 'selected' &&
                        missing.map((name) => (
                            <Row
                                key={name}
                                skipped
                                left={
                                    <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-2.5">
                                        <Checkbox
                                            checked
                                            onCheckedChange={() =>
                                                tick(name, false)
                                            }
                                        />
                                        <span className="truncate">{name}</span>
                                    </label>
                                }
                                right="Not found on this cluster"
                            />
                        ))}
                    {includeUsers && (
                        <Row
                            left="Users and roles"
                            right={
                                <FileName name={`${USERS_DATABASE}.tar.gz`} />
                            }
                        />
                    )}
                    {lookup?.contents &&
                        (lookup.contents.can_include_users ? (
                            <label className="flex cursor-pointer items-start gap-2.5 px-4 py-3 text-sm">
                                <Checkbox
                                    checked={includeUsers}
                                    onCheckedChange={(on) =>
                                        onIncludeUsers(on === true)
                                    }
                                    className="mt-0.5"
                                />
                                <span>
                                    Also save database users and roles
                                    <span className="block text-muted-foreground">
                                        Needed if you ever rebuild this cluster
                                        from nothing.
                                    </span>
                                </span>
                            </label>
                        ) : (
                            <p className="px-4 py-3 text-sm text-muted-foreground">
                                Atlas manages database users itself, so they are
                                not part of this backup.
                            </p>
                        ))}
                </div>
            )}

            {error && (
                <p role="alert" className="mt-2 text-sm text-red-500">
                    {error}
                </p>
            )}
        </section>
    );
}
