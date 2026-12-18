import { Head, useForm } from '@inertiajs/react';
import AppLayout from '@/layouts/app-layout';
import { Neo4jDowntimeNotice } from '@/components/connections/Neo4jDowntimeNotice';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';

interface Connection {
    id: number;
    name: string;
    type: string;
}

interface Schedule {
    id: number;
    name: string;
    source_connection_id: number;
    destination_connection_id: number;
    frequency_preset: string;
    cron_expression: string;
    is_active: boolean;
    retention_count: number | null;
    retention_days: number | null;
}

interface Props {
    schedule: Schedule;
    sources: Connection[];
    destinations: Connection[];
}

const frequencyOptions = [
    { value: 'hourly', label: 'Every hour', description: 'Runs at the start of every hour' },
    { value: 'daily', label: 'Daily', description: 'Runs daily at midnight' },
    { value: 'weekly', label: 'Weekly', description: 'Runs every Sunday at midnight' },
    { value: 'monthly', label: 'Monthly', description: 'Runs on the 1st of every month at midnight' },
    { value: 'custom', label: 'Custom', description: 'Define your own cron expression' },
];

export default function Edit({ schedule, sources, destinations }: Props) {
    const getInitialRetentionType = () => {
        if (!schedule.retention_count && !schedule.retention_days) return 'forever';
        if (schedule.retention_count && schedule.retention_days) return 'custom';
        if (schedule.retention_count) return 'count';
        return 'days';
    };

    const { data, setData, put, processing, errors } = useForm({
        name: schedule.name,
        source_connection_id: schedule.source_connection_id.toString(),
        destination_connection_id: schedule.destination_connection_id.toString(),
        frequency_preset: schedule.frequency_preset,
        cron_expression: schedule.cron_expression,
        is_active: schedule.is_active,
        retention_type: getInitialRetentionType(),
        retention_count: schedule.retention_count?.toString() || '',
        retention_days: schedule.retention_days?.toString() || '',
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        put(`/schedules/${schedule.id}`, {
            data: {
                ...data,
                retention_count: data.retention_count || null,
                retention_days: data.retention_days || null,
            },
        });
    };

    const selectedFrequency = frequencyOptions.find((f) => f.value === data.frequency_preset);


    return (
        <AppLayout>
            <Head title="Edit Schedule" />

            <div className="py-12">
                <div className="mx-auto max-w-2xl sm:px-6 lg:px-8">
                    <Card>
                        <CardHeader>
                            <CardTitle>Edit Schedule</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div>
                                    <Label htmlFor="name">Schedule Name</Label>
                                    <Input
                                        id="name"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        placeholder="e.g., Daily MongoDB Backup"
                                    />
                                    {errors.name && (
                                        <p className="text-sm text-red-500">{errors.name}</p>
                                    )}
                                </div>

                                <div>
                                    <Label htmlFor="source">Source Connection</Label>
                                    <Select
                                        value={data.source_connection_id}
                                        onValueChange={(value) => setData('source_connection_id', value)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="Select source" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {sources.map((source) => (
                                                <SelectItem key={source.id} value={source.id.toString()}>
                                                    {source.name} ({source.type})
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {errors.source_connection_id && (
                                        <p className="text-sm text-red-500">{errors.source_connection_id}</p>
                                    )}
                                    <Neo4jDowntimeNotice connection={sources.find((source) => source.id.toString() === data.source_connection_id)} />
                                </div>

                                <div>
                                    <Label htmlFor="destination">Destination Connection</Label>
                                    <Select
                                        value={data.destination_connection_id}
                                        onValueChange={(value) => setData('destination_connection_id', value)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="Select destination" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {destinations.map((dest) => (
                                                <SelectItem key={dest.id} value={dest.id.toString()}>
                                                    {dest.name} ({dest.type})
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {errors.destination_connection_id && (
                                        <p className="text-sm text-red-500">{errors.destination_connection_id}</p>
                                    )}
                                </div>

                                <div>
                                    <Label htmlFor="frequency">Frequency</Label>
                                    <Select
                                        value={data.frequency_preset}
                                        onValueChange={(value) => setData('frequency_preset', value)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="Select frequency" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {frequencyOptions.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {selectedFrequency && (
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {selectedFrequency.description}
                                        </p>
                                    )}
                                    {errors.frequency_preset && (
                                        <p className="text-sm text-red-500">{errors.frequency_preset}</p>
                                    )}
                                </div>

                                {data.frequency_preset === 'custom' && (
                                    <div>
                                        <Label htmlFor="cron_expression">Cron Expression</Label>
                                        <Input
                                            id="cron_expression"
                                            value={data.cron_expression}
                                            onChange={(e) => setData('cron_expression', e.target.value)}
                                            placeholder="e.g., 0 2 * * * (daily at 2 AM)"
                                        />
                                        {errors.cron_expression && (
                                            <p className="text-sm text-red-500">{errors.cron_expression}</p>
                                        )}
                                    </div>
                                )}

                                <div className="flex items-center gap-2">
                                    <Switch
                                        id="is_active"
                                        checked={data.is_active}
                                        onCheckedChange={(checked) => setData('is_active', checked)}
                                    />
                                    <Label htmlFor="is_active">Active</Label>
                                </div>

                                <div className="border-t pt-4 mt-4">
                                    <Label className="text-base font-medium">Retention Policy</Label>
                                    <p className="text-sm text-muted-foreground mb-3">
                                        Configure how long backups should be kept
                                    </p>

                                    <div className="space-y-3">
                                        <Select
                                            value={data.retention_type}
                                            onValueChange={(value) => {
                                                setData('retention_type', value);
                                                if (value === 'forever') {
                                                    setData('retention_count', '');
                                                    setData('retention_days', '');
                                                }
                                            }}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Select retention policy" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="forever">Keep Forever</SelectItem>
                                                <SelectItem value="count">Keep Last N Backups</SelectItem>
                                                <SelectItem value="days">Keep for X Days</SelectItem>
                                                <SelectItem value="custom">Custom (Count + Days)</SelectItem>
                                            </SelectContent>
                                        </Select>

                                        {(data.retention_type === 'count' || data.retention_type === 'custom') && (
                                            <div>
                                                <Label htmlFor="retention_count">Keep Last N Backups</Label>
                                                <Input
                                                    id="retention_count"
                                                    type="number"
                                                    min="1"
                                                    value={data.retention_count}
                                                    onChange={(e) => setData('retention_count', e.target.value)}
                                                    placeholder="e.g., 10"
                                                />
                                            </div>
                                        )}

                                        {(data.retention_type === 'days' || data.retention_type === 'custom') && (
                                            <div>
                                                <Label htmlFor="retention_days">Keep for X Days</Label>
                                                <Input
                                                    id="retention_days"
                                                    type="number"
                                                    min="1"
                                                    value={data.retention_days}
                                                    onChange={(e) => setData('retention_days', e.target.value)}
                                                    placeholder="e.g., 30"
                                                />
                                            </div>
                                        )}

                                        <p className="text-sm text-muted-foreground">
                                            {data.retention_type === 'forever' && 'Backups will never be automatically deleted'}
                                            {data.retention_type === 'count' && data.retention_count && `Keep the last ${data.retention_count} backups`}
                                            {data.retention_type === 'days' && data.retention_days && `Keep backups for ${data.retention_days} days`}
                                            {data.retention_type === 'custom' && data.retention_count && data.retention_days && `Keep last ${data.retention_count} backups or ${data.retention_days} days (whichever is more restrictive)`}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex gap-2">
                                    <Button type="submit" disabled={processing}>
                                        Update Schedule
                                    </Button>
                                    <Button type="button" variant="outline" onClick={() => window.history.back()}>
                                        Cancel
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
