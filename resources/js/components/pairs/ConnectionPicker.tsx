import { TechnologyIcon } from '@/components/connections/TechnologyIcon';
import { Input } from '@/components/ui/input';
import { useState } from 'react';
import { describeConnection, plural } from './format';
import type { PairConnection, PairSourceOption } from './types';

interface Props {
    title: string;
    name: string;
    searchLabel: string;
    emptyText: string;
    options: (PairConnection | PairSourceOption)[];
    selectedId: number | null;
    onSelect: (id: number) => void;
    error?: string;
    children?: React.ReactNode;
}

const otherNames = (option: PairConnection | PairSourceOption): string[] =>
    'connections' in option && option.connections.length > 1
        ? option.connections
        : [];

/** One end of a pair: pick a saved connection. */
export function ConnectionPicker({
    title,
    name,
    searchLabel,
    emptyText,
    options,
    selectedId,
    onSelect,
    error,
    children,
}: Props) {
    const [search, setSearch] = useState('');
    const matches = options.filter((option) =>
        [option.name, describeConnection(option), ...otherNames(option)]
            .join(' ')
            .toLowerCase()
            .includes(search.trim().toLowerCase()),
    );

    return (
        <fieldset className="flex min-w-0 flex-col rounded-xl border bg-card p-4 shadow-sm">
            <legend className="sr-only">{title}</legend>
            <h2 aria-hidden="true" className="mb-3 text-lg font-semibold">
                {title}
            </h2>

            {options.length > 0 && (
                <Input
                    type="search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={searchLabel}
                    aria-label={searchLabel}
                />
            )}

            <div className="-mx-1 mt-2 grid max-h-[300px] gap-1.5 overflow-y-auto p-1">
                {matches.map((option) => {
                    const names = otherNames(option);

                    return (
                        <label
                            key={option.id}
                            className="flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2 hover:bg-muted/60 has-checked:border-primary has-checked:ring-1 has-checked:ring-primary has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                        >
                            <input
                                type="radio"
                                name={name}
                                value={option.id}
                                checked={selectedId === option.id}
                                onChange={() => onSelect(option.id)}
                                className="size-4 shrink-0 accent-primary outline-none"
                            />
                            <TechnologyIcon type={option.type} size="md" />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-sm font-medium">
                                    {option.name}
                                </span>
                                <span
                                    className="block truncate text-sm text-muted-foreground"
                                    title={names.join(', ') || undefined}
                                >
                                    {names.length
                                        ? `MongoDB, ${plural(names.length, 'saved connection')}`
                                        : describeConnection(option)}
                                </span>
                            </span>
                        </label>
                    );
                })}
                {matches.length === 0 && (
                    <p className="py-2 text-sm text-muted-foreground">
                        {options.length
                            ? `Nothing matches "${search}".`
                            : emptyText}
                    </p>
                )}
            </div>

            {error && (
                <p role="alert" className="mt-2 text-sm text-red-500">
                    {error}
                </p>
            )}

            <div className="mt-2">{children}</div>
        </fieldset>
    );
}
