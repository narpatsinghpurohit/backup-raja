import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { inLocalTime, WEEKDAYS } from './format';
import type { Frequency } from './types';

export interface ScheduleValues {
    is_scheduled: boolean;
    frequency: Frequency;
    time: string;
    weekday: number;
    month_day: number;
    cron_expression: string;
    keep: 'count' | 'days' | 'all';
    keep_number: number | '';
}

interface Props {
    values: ScheduleValues;
    timezone: string;
    onChange: (changes: Partial<ScheduleValues>) => void;
    errors: Partial<Record<string, string>>;
}

function Choice({
    id,
    label,
    value,
    options,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    options: [string, string][];
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map(([option, text]) => (
                        <SelectItem key={option} value={option}>
                            {text}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

export function WhenToBackUp({ values, timezone, onChange, errors }: Props) {
    const { is_scheduled: scheduled, frequency } = values;
    const atTime = ['daily', 'weekly', 'monthly'].includes(frequency);
    const localTime = atTime && inLocalTime(values.time, timezone);
    const problem =
        errors.time ||
        errors.cron_expression ||
        errors.retention_count ||
        errors.retention_days;

    return (
        <section>
            <h2 className="text-lg font-semibold">When to back up</h2>
            <p className="mt-1 text-sm text-muted-foreground">
                This schedule belongs to the pair, so there is nothing to set up
                under Schedules.
            </p>

            <div className="mt-4 rounded-xl border bg-card p-4 shadow-sm">
                <div className="flex items-center justify-between gap-4">
                    <Label htmlFor="is_scheduled">Back up automatically</Label>
                    <Switch
                        id="is_scheduled"
                        checked={scheduled}
                        onCheckedChange={(on) => onChange({ is_scheduled: on })}
                    />
                </div>

                <div className="mt-4 grid items-start gap-4 border-t pt-4 sm:grid-cols-2 lg:grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                    {scheduled && (
                        <Choice
                            id="frequency"
                            label="How often"
                            value={frequency}
                            onChange={(value) =>
                                onChange({ frequency: value as Frequency })
                            }
                            options={[
                                ['hourly', 'Every hour'],
                                ['daily', 'Every day'],
                                ['weekly', 'Every week'],
                                ['monthly', 'Every month'],
                                ['custom', 'Custom (cron)'],
                            ]}
                        />
                    )}
                    {scheduled && frequency === 'weekly' && (
                        <Choice
                            id="weekday"
                            label="Day"
                            value={String(values.weekday)}
                            onChange={(value) =>
                                onChange({ weekday: Number(value) })
                            }
                            options={WEEKDAYS.map((day, index) => [
                                String(index),
                                day,
                            ])}
                        />
                    )}
                    {scheduled && frequency === 'monthly' && (
                        <Choice
                            id="month_day"
                            label="Day of the month"
                            value={String(values.month_day)}
                            onChange={(value) =>
                                onChange({ month_day: Number(value) })
                            }
                            options={Array.from({ length: 28 }, (_, index) => [
                                String(index + 1),
                                String(index + 1),
                            ])}
                        />
                    )}
                    {scheduled && frequency === 'custom' && (
                        <div className="grid gap-2">
                            <Label htmlFor="cron_expression">
                                Cron expression ({timezone})
                            </Label>
                            <Input
                                id="cron_expression"
                                value={values.cron_expression}
                                onChange={(e) =>
                                    onChange({
                                        cron_expression: e.target.value,
                                    })
                                }
                                placeholder="0 2 * * 1-5"
                                className="font-mono"
                            />
                        </div>
                    )}
                    {scheduled && atTime && (
                        <div className="grid gap-2">
                            <Label htmlFor="time">Time ({timezone})</Label>
                            <Input
                                id="time"
                                type="time"
                                value={values.time}
                                onChange={(e) =>
                                    onChange({ time: e.target.value })
                                }
                            />
                            {localTime && (
                                <p className="text-sm text-muted-foreground">
                                    {localTime} on your clock
                                </p>
                            )}
                        </div>
                    )}
                    <div
                        className="grid gap-2"
                        role="group"
                        aria-labelledby="keep-label"
                    >
                        <Label id="keep-label" asChild>
                            <span>Keep</span>
                        </Label>
                        <div className="flex gap-2">
                            {values.keep !== 'all' && (
                                <Input
                                    type="number"
                                    min={1}
                                    aria-label="How many"
                                    value={values.keep_number}
                                    onChange={(e) =>
                                        onChange({
                                            keep_number: e.target.value
                                                ? Number(e.target.value)
                                                : '',
                                        })
                                    }
                                    className="w-20"
                                />
                            )}
                            <Select
                                value={values.keep}
                                onValueChange={(keep) =>
                                    onChange({
                                        keep: keep as ScheduleValues['keep'],
                                    })
                                }
                            >
                                <SelectTrigger
                                    aria-label="Keep by"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="count">
                                        latest backups
                                    </SelectItem>
                                    <SelectItem value="days">
                                        days of backups
                                    </SelectItem>
                                    <SelectItem value="all">
                                        Everything
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                </div>

                {problem && (
                    <p role="alert" className="mt-3 text-sm text-red-500">
                        {problem}
                    </p>
                )}
            </div>
        </section>
    );
}
