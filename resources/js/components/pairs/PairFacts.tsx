import { describeSchedule, describeScope, formatWhen } from './format';
import type { Pair } from './types';

export function Fact({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="min-w-0">
            <dt className="text-sm text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm break-words">{children}</dd>
        </div>
    );
}

/** The line of details under a pair. The third one differs per page. */
export function PairFacts({
    pair,
    timezone,
    now,
    children,
}: {
    pair: Pair;
    timezone: string;
    now: string;
    children: React.ReactNode;
}) {
    return (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-3 border-t px-5 py-4 lg:grid-cols-4">
            <Fact label="Backs up">{describeScope(pair)}</Fact>
            <Fact label="Schedule">
                {pair.is_scheduled
                    ? describeSchedule(pair, timezone)
                    : 'Only when you start it'}
            </Fact>
            {children}
            <Fact label="Next backup">
                {pair.next_run_at
                    ? `${formatWhen(pair.next_run_at, timezone, now)} ${timezone}`
                    : 'Not scheduled'}
            </Fact>
        </dl>
    );
}
