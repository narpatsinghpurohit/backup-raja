import { formatWhen } from '@/components/pairs/format';
import { Notice } from '@/components/pairs/Notice';
import { PairEnds } from '@/components/pairs/PairEnds';
import { Fact, PairFacts } from '@/components/pairs/PairFacts';
import { RunBadge } from '@/components/pairs/StatusBadge';
import type { Pair, PairRun } from '@/components/pairs/types';
import { isActive } from '@/components/pairs/types';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Props {
    pairs: (Pair & { latest_run: PairRun | null })[];
    timezone: string;
    now: string;
    notice: string | null;
}

const NewPairButton = () => (
    <Button asChild>
        <Link href="/pairs/create">
            <Plus />
            New pair
        </Link>
    </Button>
);

export default function Index({ pairs, timezone, now, notice }: Props) {
    const [problem, setProblem] = useState('');
    const busy = pairs.some(
        ({ latest_run }) => latest_run && isActive(latest_run.status),
    );
    const { start, stop } = usePoll(
        3000,
        { only: ['pairs', 'now'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (busy) start();

        return stop;
        // start and stop are new functions on every render
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [busy]);

    return (
        <AppLayout breadcrumbs={[{ title: 'Pairs', href: '/pairs' }]}>
            <Head title="Pairs" />

            <div className="py-10">
                <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                    <Notice message={notice} problem={problem} />

                    <div className="mb-7 flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h1 className="text-3xl font-bold">Pairs</h1>
                            <p className="mt-1.5 max-w-[60ch] text-muted-foreground">
                                A pair joins what you back up to where it is
                                saved. Set it up once, then back up with one
                                click or on a schedule.
                            </p>
                        </div>
                        {pairs.length > 0 && <NewPairButton />}
                    </div>

                    {pairs.length === 0 && (
                        <div className="rounded-xl border bg-card px-6 py-12 text-center shadow-sm">
                            <h2 className="text-lg font-semibold">
                                No pairs yet
                            </h2>
                            <p className="mx-auto mt-1.5 mb-5 max-w-[46ch] text-muted-foreground">
                                Choose a source and a destination once, and
                                every later backup is a single click.
                            </p>
                            <NewPairButton />
                        </div>
                    )}

                    <div className="grid gap-4">
                        {pairs.map((pair) => {
                            const run = pair.latest_run;
                            const running = Boolean(
                                run && isActive(run.status),
                            );

                            return (
                                <article
                                    key={pair.id}
                                    aria-label={pair.name}
                                    className="rounded-xl border bg-card shadow-sm"
                                >
                                    <div className="flex flex-col gap-4 px-5 py-4 lg:flex-row lg:items-center lg:gap-6">
                                        <PairEnds
                                            source={pair.source}
                                            destination={pair.destination}
                                            running={running}
                                            className="min-w-0 flex-1"
                                        />
                                        <div className="flex gap-2">
                                            <Button variant="outline" asChild>
                                                <Link
                                                    href={`/pairs/${pair.id}`}
                                                    aria-label={`Open ${pair.name}`}
                                                >
                                                    Open
                                                </Link>
                                            </Button>
                                            <Button
                                                disabled={running}
                                                aria-label={`Back up ${pair.name} now`}
                                                onClick={() =>
                                                    router.post(
                                                        `/pairs/${pair.id}/run`,
                                                        {},
                                                        {
                                                            onError: ({
                                                                error,
                                                            }) =>
                                                                setProblem(
                                                                    error,
                                                                ),
                                                        },
                                                    )
                                                }
                                            >
                                                {running
                                                    ? 'Backing up'
                                                    : 'Back up now'}
                                            </Button>
                                        </div>
                                    </div>
                                    <PairFacts
                                        pair={pair}
                                        timezone={timezone}
                                        now={now}
                                    >
                                        <Fact label="Last backup">
                                            {run ? (
                                                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                    {formatWhen(
                                                        run.created_at,
                                                        timezone,
                                                        now,
                                                    )}{' '}
                                                    {timezone}
                                                    <RunBadge run={run} />
                                                </span>
                                            ) : (
                                                'None yet'
                                            )}
                                        </Fact>
                                    </PairFacts>
                                </article>
                            );
                        })}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
