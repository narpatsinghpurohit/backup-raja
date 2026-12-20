import { getTechnologyByType } from '@/config/connection-types';
import type { Frequency, Pair, PairConnection } from './types';

export const WEEKDAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

export const plural = (count: number, word: string): string =>
    `${count.toLocaleString('en')} ${word}${count === 1 ? '' : 's'}`;

export function formatSize(bytes: number): string {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const power = Math.min(
        Math.floor(Math.log(Math.max(bytes, 1)) / Math.log(1024)),
        units.length - 1,
    );
    const value = bytes / 1024 ** power;

    return `${value.toFixed(power === 0 || value >= 100 ? 0 : 1)} ${units[power]}`;
}

export function formatDuration(from: string, to: string): string {
    const seconds = Math.max(
        1,
        Math.round((Date.parse(to) - Date.parse(from)) / 1000),
    );

    if (seconds < 60) return `${seconds} sec`;
    if (seconds < 3600) return `${Math.round(seconds / 60)} min`;

    return `${Math.floor(seconds / 3600)} h ${Math.round((seconds % 3600) / 60)} min`;
}

/**
 * Times are shown in the server's time zone, the one that schedules and folder names use.
 */
export function formatWhen(iso: string, timeZone: string, now: string): string {
    const day = (value: string) =>
        new Intl.DateTimeFormat('en-CA', { timeZone }).format(new Date(value));
    const date = new Date(iso);
    const distance = Math.round(
        (Date.parse(day(iso)) - Date.parse(day(now))) / 86_400_000,
    );
    const time = date.toLocaleTimeString('en-GB', {
        timeZone,
        hour: '2-digit',
        minute: '2-digit',
    });
    const sameYear = day(iso).slice(0, 4) === day(now).slice(0, 4);
    const label =
        { '-1': 'Yesterday', '0': 'Today', '1': 'Tomorrow' }[
            String(distance)
        ] ??
        date.toLocaleDateString('en-GB', {
            timeZone,
            day: 'numeric',
            month: 'short',
            year: sameYear ? undefined : 'numeric',
        });

    return `${label}, ${time}`;
}

/** "02:00" on the server as the time on the user's own clock, or null when both are the same. */
export function inLocalTime(time: string, timeZone: string): string | null {
    const [hours, minutes] = time.split(':').map(Number);
    const now = new Date();
    const onServer = now.toLocaleTimeString('en-GB', {
        timeZone,
        hour: '2-digit',
        minute: '2-digit',
    });
    const [nowHours, nowMinutes] = onServer.split(':').map(Number);
    const local = new Date(
        now.getTime() +
            ((hours - nowHours) * 60 + (minutes - nowMinutes)) * 60_000,
    ).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

    return local === time ? null : local;
}

interface ScheduleText {
    frequency: Frequency | null;
    time: string | null;
    weekday: number | null;
    month_day: number | null;
    cron_expression: string | null;
}

export function describeSchedule(
    schedule: ScheduleText,
    timeZone: string,
): string {
    const at = `at ${schedule.time} ${timeZone}`;

    switch (schedule.frequency) {
        case 'hourly':
            return 'Every hour';
        case 'daily':
            return `Every day ${at}`;
        case 'weekly':
            return `Every ${WEEKDAYS[schedule.weekday ?? 0]} ${at}`;
        case 'monthly':
            return `Day ${schedule.month_day} of every month ${at}`;
        case 'custom':
            return `Custom: ${schedule.cron_expression}`;
        default:
            return 'Only when you start it';
    }
}

export function describeScope(pair: Pair): string {
    if (pair.source.type !== 'mongodb') return 'Everything, as one file';
    if (pair.scope === 'selected')
        return plural(pair.databases.length, 'selected database');

    return pair.database_count
        ? `Whole cluster, ${plural(pair.database_count, 'database')}`
        : 'Whole cluster';
}

export function describeRetention(
    pair: Pick<Pair, 'retention_count' | 'retention_days'>,
): string {
    if (pair.retention_count)
        return `Last ${plural(pair.retention_count, 'backup')}`;
    if (pair.retention_days) return `For ${plural(pair.retention_days, 'day')}`;

    return 'Everything';
}

export const describeConnection = (connection: PairConnection): string =>
    [getTechnologyByType(connection.type)?.name, connection.detail]
        .filter((part) => part && part !== connection.name)
        .join(', ');
