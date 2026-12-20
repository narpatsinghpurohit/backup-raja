import { ConnectionPicker } from '@/components/pairs/ConnectionPicker';
import { describeSchedule, plural } from '@/components/pairs/format';
import { NewClusterForm } from '@/components/pairs/NewClusterForm';
import { Wire } from '@/components/pairs/PairEnds';
import type {
    ClusterContents,
    Pair,
    PairConnection,
    PairDestination,
    PairSourceOption,
} from '@/components/pairs/types';
import {
    WhatGetsSaved,
    type ClusterLookup,
} from '@/components/pairs/WhatGetsSaved';
import {
    WhenToBackUp,
    type ScheduleValues,
} from '@/components/pairs/WhenToBackUp';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { fetchDatabases } from '@/services/pairs-api';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Props {
    pair: Pair | null;
    sources: PairSourceOption[];
    destinations: PairDestination[];
    timezone: string;
}

interface Values extends ScheduleValues {
    name: string;
    source_connection_id: number | null;
    destination_connection_id: number | null;
    scope: 'all' | 'selected';
    databases: string[] | null;
    include_users: boolean;
    run_now: boolean;
}

const initialValues = (pair: Pair | null): Values => ({
    name: pair?.name ?? '',
    source_connection_id: pair?.source.id ?? null,
    destination_connection_id: pair?.destination.id ?? null,
    scope: pair?.scope ?? 'all',
    databases: pair?.scope === 'selected' ? pair.databases : null,
    include_users: pair?.include_users ?? false,
    run_now: false,
    is_scheduled: pair?.is_scheduled ?? true,
    frequency: pair?.frequency ?? 'daily',
    time: pair?.time ?? '02:00',
    weekday: pair?.weekday ?? 0,
    month_day: pair?.month_day ?? 1,
    cron_expression:
        pair?.frequency === 'custom' ? (pair.cron_expression ?? '') : '',
    keep:
        !pair || pair.retention_count
            ? 'count'
            : pair.retention_days
              ? 'days'
              : 'all',
    keep_number: pair
        ? (pair.retention_count ?? pair.retention_days ?? 14)
        : 14,
});

const lookUp = (sourceId: number): Promise<ClusterLookup> =>
    fetchDatabases(sourceId).then(
        (contents) => ({ contents }),
        (error: Error) => ({ problem: error.message }),
    );

function summarize(
    values: Values,
    source: PairConnection | undefined,
    destination: PairConnection | undefined,
    databaseCount: number,
    timezone: string,
): string {
    if (!source || !destination)
        return 'Choose a source and a destination to finish this pair.';

    const what =
        source.type !== 'mongodb'
            ? source.name
            : values.scope === 'all'
              ? `every database in ${source.name}`
              : `${plural(databaseCount, 'database')} from ${source.name}`;
    const when = !values.is_scheduled
        ? 'When you start it'
        : values.frequency === 'custom'
          ? 'On your custom schedule'
          : describeSchedule(values, timezone);
    const number = Number(values.keep_number) || 1;
    const keep =
        values.keep === 'all'
            ? 'Nothing is ever deleted.'
            : values.keep === 'days'
              ? `Backups older than ${plural(number, 'day')} are deleted, except the latest complete one.`
              : `Only the latest ${number === 1 ? 'complete backup is' : `${number} complete backups are`} kept.`;

    return `${when}, Backup Raja will save ${what} to ${destination.name}. ${keep}`;
}

export default function Form({ pair, sources, destinations, timezone }: Props) {
    const { data, setData, transform, post, put, processing, errors } =
        useForm<Values>(initialValues(pair));
    const [lookups, setLookups] = useState<Record<number, ClusterLookup>>({});
    const [addingCluster, setAddingCluster] = useState(false);
    const [nameEdited, setNameEdited] = useState(Boolean(pair));

    const source = sources.find(({ id }) => id === data.source_connection_id);
    const destination = destinations.find(
        ({ id }) => id === data.destination_connection_id,
    );
    const lookup = source && lookups[source.id];
    const databases =
        data.databases ??
        lookup?.contents?.databases.map(({ name }) => name) ??
        [];
    const formErrors = errors as Partial<Record<string, string>>;

    const look = (sourceId: number) =>
        void lookUp(sourceId).then((found) =>
            setLookups((all) => ({ ...all, [sourceId]: found })),
        );

    // When editing, the source is already chosen
    const editedCluster =
        pair?.source.type === 'mongodb' ? pair.source.id : null;

    useEffect(() => {
        if (!editedCluster) return;

        void lookUp(editedCluster).then((found) =>
            setLookups((all) => ({ ...all, [editedCluster]: found })),
        );
    }, [editedCluster]);

    // A connection added in another tab shows up when the user comes back
    useEffect(() => {
        const refresh = () =>
            router.reload({ only: ['sources', 'destinations'] });

        window.addEventListener('focus', refresh);

        return () => window.removeEventListener('focus', refresh);
    }, []);

    const suggestName = (from?: PairConnection, to?: PairConnection) =>
        !nameEdited && from && to ? `${from.name} to ${to.name}` : data.name;

    const chooseSource = (
        chosen: PairSourceOption,
        contents?: ClusterContents,
    ) => {
        setData((values) => ({
            ...values,
            source_connection_id: chosen.id,
            scope: 'all',
            databases: null,
            include_users: false,
            name: suggestName(chosen, destination),
        }));

        if (contents) {
            setLookups((all) => ({ ...all, [chosen.id]: { contents } }));
        } else if (chosen.type === 'mongodb' && !lookups[chosen.id]?.contents) {
            look(chosen.id);
        }
    };

    const chooseDestination = (id: number) =>
        setData((values) => ({
            ...values,
            destination_connection_id: id,
            name: suggestName(
                source,
                destinations.find((option) => option.id === id),
            ),
        }));

    const submit = (runNow: boolean) => {
        transform(({ keep, keep_number, ...values }) => ({
            ...values,
            databases: values.scope === 'selected' ? databases : null,
            retention_count: keep === 'count' ? keep_number || 0 : null,
            retention_days: keep === 'days' ? keep_number || 0 : null,
            run_now: runNow,
        }));

        const options = {
            onError: () =>
                setTimeout(() =>
                    document
                        .querySelector('[role="alert"]')
                        ?.scrollIntoView({ block: 'center' }),
                ),
        };

        if (pair) {
            put(`/pairs/${pair.id}`, options);
        } else {
            post('/pairs', options);
        }
    };

    const title = pair ? 'Edit pair' : 'New pair';
    const breadcrumbs = [
        { title: 'Pairs', href: '/pairs' },
        ...(pair ? [{ title: pair.name, href: `/pairs/${pair.id}` }] : []),
        { title: pair ? 'Edit' : title, href: '#' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <div className="py-10">
                <form
                    className="mx-auto max-w-5xl space-y-10 px-4 sm:px-6 lg:px-8"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit(false);
                    }}
                    noValidate
                >
                    <div>
                        <h1 className="text-3xl font-bold">{title}</h1>
                        <p className="mt-1.5 text-muted-foreground">
                            {pair
                                ? 'Changes apply from the next backup. Backups already saved stay where they are.'
                                : 'Choose both ends once. You will not be asked again when you back up.'}
                        </p>
                    </div>

                    <div className="grid items-stretch md:grid-cols-[minmax(0,1fr)_64px_minmax(0,1fr)]">
                        <ConnectionPicker
                            title="Back up from"
                            name="source"
                            searchLabel="Search your sources"
                            emptyText="You have no saved sources yet."
                            options={sources}
                            selectedId={data.source_connection_id}
                            onSelect={(id) => {
                                const chosen = sources.find(
                                    (option) => option.id === id,
                                );

                                if (chosen) chooseSource(chosen);
                            }}
                            error={formErrors.source_connection_id}
                        >
                            {addingCluster ? (
                                <NewClusterForm
                                    onCancel={() => setAddingCluster(false)}
                                    onAdded={(added, contents) =>
                                        router.reload({
                                            only: ['sources'],
                                            onSuccess: () => {
                                                setAddingCluster(false);
                                                chooseSource(added, contents);
                                            },
                                        })
                                    }
                                />
                            ) : (
                                <div className="-ml-2 flex flex-wrap">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setAddingCluster(true)}
                                    >
                                        <Plus />
                                        New MongoDB cluster
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        asChild
                                        className="text-muted-foreground"
                                    >
                                        <a
                                            href="/connections/create"
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            Other source (new tab)
                                        </a>
                                    </Button>
                                </div>
                            )}
                        </ConnectionPicker>

                        <div className="grid place-items-center py-5 md:py-0">
                            <Wire className="w-8 rotate-90 md:w-11 md:rotate-0" />
                        </div>

                        <ConnectionPicker
                            title="Save to"
                            name="destination"
                            searchLabel="Search your destinations"
                            emptyText="You have no saved destinations yet."
                            options={destinations}
                            selectedId={data.destination_connection_id}
                            onSelect={chooseDestination}
                            error={formErrors.destination_connection_id}
                        >
                            {destination?.is_public && (
                                <p className="mb-2 flex items-start gap-2.5 rounded-lg bg-amber-100 px-3 py-2.5 text-sm text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">
                                    <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                    This is the server's public disk. Anyone who
                                    guesses the address of a backup can download
                                    it. A connection on the local disk is safer.
                                </p>
                            )}
                            <Button
                                variant="ghost"
                                size="sm"
                                asChild
                                className="-ml-2"
                            >
                                <a
                                    href="/connections/create"
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    <Plus />
                                    New destination (new tab)
                                </a>
                            </Button>
                        </ConnectionPicker>
                    </div>

                    <WhatGetsSaved
                        source={source}
                        folder={
                            (destination?.root ?? '') +
                            (pair && source?.id === pair.source.id
                                ? pair.folder
                                : (source?.folder ?? ''))
                        }
                        scope={data.scope}
                        databases={data.databases}
                        includeUsers={data.include_users}
                        lookup={lookup}
                        onScope={(scope) => setData('scope', scope)}
                        onDatabases={(ticked) => setData('databases', ticked)}
                        onIncludeUsers={(include) =>
                            setData('include_users', include)
                        }
                        onRetry={() => {
                            if (!source) return;
                            setLookups((all) => ({ ...all, [source.id]: {} }));
                            look(source.id);
                        }}
                        error={
                            formErrors.databases ??
                            Object.entries(formErrors).find(([key]) =>
                                key.startsWith('databases.'),
                            )?.[1]
                        }
                    />

                    <WhenToBackUp
                        values={data}
                        timezone={timezone}
                        onChange={(changes) =>
                            setData((values) => ({ ...values, ...changes }))
                        }
                        errors={formErrors}
                    />

                    <div className="grid max-w-md gap-2">
                        <Label htmlFor="name">Pair name</Label>
                        <Input
                            id="name"
                            value={data.name}
                            onChange={(e) => {
                                setNameEdited(e.target.value !== '');
                                setData('name', e.target.value);
                            }}
                            autoComplete="off"
                            aria-invalid={Boolean(formErrors.name)}
                        />
                        {formErrors.name && source && destination && (
                            <p role="alert" className="text-sm text-red-500">
                                {formErrors.name}
                            </p>
                        )}
                    </div>

                    <div className="border-t pt-6">
                        <p
                            aria-live="polite"
                            className="max-w-[68ch] text-pretty"
                        >
                            {summarize(
                                data,
                                source,
                                destination,
                                databases.length,
                                timezone,
                            )}
                        </p>
                        {formErrors.error && (
                            <p
                                role="alert"
                                className="mt-2 text-sm text-red-500"
                            >
                                {formErrors.error}
                            </p>
                        )}
                        <div className="mt-5 flex flex-wrap gap-2">
                            <Button type="submit" disabled={processing}>
                                {pair ? 'Save changes' : 'Create pair'}
                            </Button>
                            {!pair && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={processing}
                                    onClick={() => submit(true)}
                                >
                                    Create and back up now
                                </Button>
                            )}
                            <Button variant="ghost" asChild>
                                <Link
                                    href={pair ? `/pairs/${pair.id}` : '/pairs'}
                                >
                                    Cancel
                                </Link>
                            </Button>
                        </div>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
