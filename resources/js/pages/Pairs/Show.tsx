import { describeRetention, formatWhen } from '@/components/pairs/format';
import { Notice } from '@/components/pairs/Notice';
import { PairEnds } from '@/components/pairs/PairEnds';
import { Fact, PairFacts } from '@/components/pairs/PairFacts';
import { RestoreDialog } from '@/components/pairs/RestoreDialog';
import { RunCard } from '@/components/pairs/RunCard';
import type {
    Pair,
    PairConnection,
    PairFile,
    PairRun,
} from '@/components/pairs/types';
import { isActive } from '@/components/pairs/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Pause, Pencil, Play, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Props {
    pair: Pair;
    runs: {
        data: PairRun[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    restoreTargets: PairConnection[];
    timezone: string;
    now: string;
    notice: string | null;
}

export default function Show({
    pair,
    runs,
    restoreTargets,
    timezone,
    now,
    notice,
}: Props) {
    const [problem, setProblem] = useState('');
    const [restoring, setRestoring] = useState<{
        run: PairRun;
        files: PairFile[];
    } | null>(null);
    const running = runs.data.some((run) => isActive(run.status));
    const { start, stop } = usePoll(
        2000,
        { only: ['pair', 'runs', 'now'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (running) start();

        return stop;
        // start and stop are new functions on every render
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [running]);

    const act = (path: string) =>
        router.post(
            `/pairs/${pair.id}/${path}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setProblem(''),
                onError: ({ error }) => setProblem(error),
            },
        );

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Pairs', href: '/pairs' },
                { title: pair.name, href: `/pairs/${pair.id}` },
            ]}
        >
            <Head title={pair.name} />

            <div className="py-10">
                <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                    <Notice message={notice} problem={problem} />

                    <div className="mb-7 flex flex-wrap items-start justify-between gap-4">
                        <h1 className="min-w-0 text-3xl font-bold text-balance break-words">
                            {pair.name}
                        </h1>
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href={`/pairs/${pair.id}/edit`}>
                                    <Pencil />
                                    Edit
                                </Link>
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => act('toggle')}
                            >
                                {pair.is_scheduled ? <Pause /> : <Play />}
                                {pair.is_scheduled
                                    ? 'Pause schedule'
                                    : 'Turn on schedule'}
                            </Button>
                            <Button
                                disabled={running}
                                onClick={() => act('run')}
                            >
                                {running ? 'Backing up' : 'Back up now'}
                            </Button>
                        </div>
                    </div>

                    <div className="rounded-xl border bg-card shadow-sm">
                        <PairEnds
                            source={pair.source}
                            destination={pair.destination}
                            running={running}
                            className="p-5"
                        />
                        <PairFacts pair={pair} timezone={timezone} now={now}>
                            <Fact label="Keeps">{describeRetention(pair)}</Fact>
                        </PairFacts>
                    </div>

                    <section className="mt-9">
                        <h2 className="text-lg font-semibold">Backups</h2>
                        <p className="mt-1 font-mono text-[13px] break-all text-muted-foreground">
                            {pair.destination.name}: {pair.destination.root}
                            {pair.folder}/
                        </p>

                        <div className="mt-3 grid gap-2.5">
                            {runs.data.map((run) => (
                                <RunCard
                                    key={run.id}
                                    run={run}
                                    timezone={timezone}
                                    now={now}
                                    busy={running}
                                    canRestore={restoreTargets.length > 0}
                                    onRestore={(files) =>
                                        setRestoring({ run, files })
                                    }
                                    onRetry={() => act(`runs/${run.id}/retry`)}
                                    onStop={() => act(`runs/${run.id}/stop`)}
                                />
                            ))}
                            {runs.data.length === 0 && (
                                <div className="rounded-xl border bg-card px-6 py-12 text-center shadow-sm">
                                    <h3 className="font-semibold">
                                        No backups yet
                                    </h3>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        {pair.next_run_at
                                            ? `The first one runs ${formatWhen(pair.next_run_at, timezone, now).replace(/^T/, 't')} ${timezone}.`
                                            : 'Start the first one whenever you are ready.'}
                                    </p>
                                </div>
                            )}
                        </div>

                        {(runs.prev_page_url || runs.next_page_url) && (
                            <nav
                                aria-label="Backups"
                                className="mt-4 flex justify-between"
                            >
                                {runs.prev_page_url ? (
                                    <Button variant="outline" size="sm" asChild>
                                        <Link
                                            href={runs.prev_page_url}
                                            preserveScroll
                                        >
                                            Newer
                                        </Link>
                                    </Button>
                                ) : (
                                    <span />
                                )}
                                {runs.next_page_url && (
                                    <Button variant="outline" size="sm" asChild>
                                        <Link
                                            href={runs.next_page_url}
                                            preserveScroll
                                        >
                                            Older
                                        </Link>
                                    </Button>
                                )}
                            </nav>
                        )}
                    </section>

                    <section className="mt-10">
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="text-red-600 hover:text-red-600 dark:text-red-400 dark:hover:text-red-400"
                                >
                                    <Trash2 />
                                    Delete pair
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogHeader>
                                    <DialogTitle>Delete this pair?</DialogTitle>
                                    <DialogDescription>
                                        {pair.name} stops running. Files already
                                        saved to {pair.destination.name} stay
                                        there, but Backup Raja no longer lists
                                        them, so you cannot restore them from
                                        here or have them cleaned up.
                                    </DialogDescription>
                                </DialogHeader>
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button variant="outline">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <DialogClose asChild>
                                        <Button
                                            variant="destructive"
                                            onClick={() =>
                                                router.delete(
                                                    `/pairs/${pair.id}`,
                                                    {
                                                        onError: ({ error }) =>
                                                            setProblem(error),
                                                    },
                                                )
                                            }
                                        >
                                            Delete pair
                                        </Button>
                                    </DialogClose>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    </section>
                </div>
            </div>

            {restoring && (
                <RestoreDialog
                    url={`/pairs/${pair.id}/runs/${restoring.run.id}/restores`}
                    sourceType={pair.source.type}
                    // Every Neo4j server looks alike here, so that one is always chosen by hand
                    defaultTarget={
                        pair.source.type === 'neo4j'
                            ? undefined
                            : restoreTargets.find(
                                  ({ id }) => id === pair.source.id,
                              )?.id
                    }
                    targets={restoreTargets}
                    files={restoring.files}
                    takenAt={`${formatWhen(restoring.run.created_at, timezone, now).replace(/^[TY]/, (letter) => letter.toLowerCase())} ${timezone}`}
                    onClose={() => setRestoring(null)}
                />
            )}
        </AppLayout>
    );
}
