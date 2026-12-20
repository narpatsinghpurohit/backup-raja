import { TechnologyIcon } from '@/components/connections/TechnologyIcon';
import { cn } from '@/lib/utils';
import { describeConnection } from './format';
import type { PairConnection } from './types';

/** The line from a source to its destination. It moves while a backup is running. */
export function Wire({
    running = false,
    thin = false,
    className,
}: {
    running?: boolean;
    thin?: boolean;
    className?: string;
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex items-center',
                running
                    ? 'text-blue-600 dark:text-blue-400'
                    : 'text-muted-foreground/60',
                className,
            )}
        >
            <span
                className={cn(
                    'flex-1 border-current',
                    thin ? 'border-t' : 'border-t-2',
                    running && 'animate-pulse border-dashed',
                )}
            />
            <span
                className={cn(
                    'rotate-45 border-current',
                    thin
                        ? '-ml-1.5 size-1.5 border-t border-r'
                        : '-ml-2 size-2 border-t-2 border-r-2',
                )}
            />
        </span>
    );
}

function End({ connection }: { connection: PairConnection }) {
    return (
        <div className="flex min-w-0 items-center gap-3">
            <TechnologyIcon type={connection.type} size="md" showBackground />
            <div className="min-w-0">
                <p className="truncate font-semibold" title={connection.name}>
                    {connection.name}
                </p>
                <p className="truncate text-sm text-muted-foreground">
                    {describeConnection(connection)}
                </p>
            </div>
        </div>
    );
}

export function PairEnds({
    source,
    destination,
    running = false,
    className,
}: {
    source: PairConnection;
    destination: PairConnection;
    running?: boolean;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'grid items-center gap-1 sm:grid-cols-[minmax(0,1fr)_clamp(40px,9vw,108px)_minmax(0,1fr)] sm:gap-4',
                className,
            )}
        >
            <End connection={source} />
            <span className="sr-only">saves to</span>
            <Wire
                running={running}
                className="my-3 ml-[7px] w-[26px] rotate-90 sm:m-0 sm:w-auto sm:rotate-0"
            />
            <End connection={destination} />
        </div>
    );
}
