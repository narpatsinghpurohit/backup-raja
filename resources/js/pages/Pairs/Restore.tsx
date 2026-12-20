import { describeConnection, formatWhen } from '@/components/pairs/format';
import { ToneBadge } from '@/components/pairs/StatusBadge';
import type { PairConnection } from '@/components/pairs/types';
import { isActive } from '@/components/pairs/types';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { Head, Link, usePoll } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useEffect } from 'react';

type ItemStatus = 'waiting' | 'restoring' | 'restored' | 'failed';

interface Props {
    pair: { id: number; name: string };
    restore: {
        id: number;
        status: 'pending' | 'running' | 'completed' | 'partial' | 'failed';
        destination: PairConnection;
        replace_existing: boolean;
        backup_taken_at: string;
        items: {
            file_id: number;
            name: string;
            target: string;
            status: ItemStatus;
            error?: string;
        }[];
        logs: {
            id: number;
            level: string;
            message: string;
            created_at: string;
        }[];
    };
    timezone: string;
    now: string;
}

const HEADLINES: Record<Props['restore']['status'], string> = {
    pending: 'Waiting for the queue worker to pick this up',
    running: 'Restoring',
    completed: 'Restore completed',
    partial: 'Restore finished with problems',
    failed: 'Restore failed',
};

const ITEMS: Record<
    ItemStatus,
    [React.ComponentProps<typeof ToneBadge>['tone'], string]
> = {
    waiting: ['quiet', 'Waiting'],
    restoring: ['busy', 'Restoring'],
    restored: ['good', 'Restored'],
    failed: ['bad', 'Failed'],
};

export default function Restore({ pair, restore, timezone, now }: Props) {
    const active = isActive(restore.status);
    const { start, stop } = usePoll(
        2000,
        { only: ['restore', 'now'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (active) start();

        return stop;
        // start and stop are new functions on every render
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [active]);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pairs', href: '/pairs' },
                { title: pair.name, href: `/pairs/${pair.id}` },
                { title: 'Restore', href: '#' },
            ]}
        >
            <Head title="Restore" />

            <div className="py-10">
                <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                    <div className="mb-7 flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h1
                                className="text-3xl font-bold"
                                aria-live="polite"
                            >
                                {HEADLINES[restore.status]}
                            </h1>
                            <p className="mt-1.5 text-muted-foreground">
                                {formatWhen(
                                    restore.backup_taken_at,
                                    timezone,
                                    now,
                                )}{' '}
                                {timezone} backup into{' '}
                                {restore.destination.name} (
                                {describeConnection(restore.destination)})
                            </p>
                        </div>
                        <Button variant="outline" asChild>
                            <Link href={`/pairs/${pair.id}`}>Back to pair</Link>
                        </Button>
                    </div>

                    <ul className="overflow-hidden rounded-xl border bg-card shadow-sm">
                        {restore.items.map((item) => (
                            <li
                                key={item.file_id}
                                className="border-b px-4 py-3 text-sm last:border-b-0"
                            >
                                <div className="flex items-center gap-3">
                                    <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 font-mono text-[13px]">
                                        <span className="truncate">
                                            {item.name}
                                        </span>
                                        {item.target !== item.name && (
                                            <>
                                                <ArrowRight
                                                    className="size-3.5 text-muted-foreground"
                                                    aria-label="restored as"
                                                />
                                                <span className="truncate">
                                                    {item.target}
                                                </span>
                                            </>
                                        )}
                                    </span>
                                    <ToneBadge tone={ITEMS[item.status][0]}>
                                        {ITEMS[item.status][1]}
                                    </ToneBadge>
                                </div>
                                {item.error && (
                                    <p className="mt-1.5 break-words text-red-600 dark:text-red-400">
                                        {item.error}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>

                    <section className="mt-9">
                        <h2 className="text-lg font-semibold">Log</h2>
                        <ol className="mt-3 grid max-h-96 gap-1 overflow-y-auto rounded-xl bg-black p-4 font-mono text-[13px] text-neutral-200">
                            {restore.logs.map((log) => (
                                <li key={log.id} className="flex gap-3">
                                    <time
                                        dateTime={log.created_at}
                                        className="shrink-0 text-neutral-400"
                                    >
                                        {new Date(
                                            log.created_at,
                                        ).toLocaleTimeString('en-GB', {
                                            timeZone: timezone,
                                        })}
                                    </time>
                                    <span
                                        className={cn(
                                            'min-w-0 break-words',
                                            log.level === 'error' &&
                                                'text-red-400',
                                        )}
                                    >
                                        {log.message}
                                    </span>
                                </li>
                            ))}
                            {restore.logs.length === 0 && (
                                <li className="text-neutral-400">
                                    Nothing yet
                                </li>
                            )}
                        </ol>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
