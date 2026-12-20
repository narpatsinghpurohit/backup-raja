import { Neo4jDowntimeNotice } from '@/components/connections/Neo4jDowntimeNotice';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { describeConnection, plural } from './format';
import type { PairConnection, PairFile } from './types';
import { USERS_DATABASE } from './types';

interface Props {
    url: string;
    sourceType: string;
    /** Preselected, unless choosing the server has to be a deliberate step. */
    defaultTarget?: number;
    targets: PairConnection[];
    files: PairFile[];
    takenAt: string;
    onClose: () => void;
}

export function RestoreDialog({
    url,
    sourceType,
    defaultTarget,
    targets,
    files,
    takenAt,
    onClose,
}: Props) {
    const isMongo = sourceType === 'mongodb';
    const { data, setData, post, processing, errors } = useForm({
        destination_connection_id: defaultTarget ?? null,
        replace_existing: true,
        files: files.map(({ id, name }) => ({ id, target: name })),
    });
    const target = targets.find(
        ({ id }) => id === data.destination_connection_id,
    );
    const databases = files.filter(({ name }) => name !== USERS_DATABASE);
    const title =
        files.length === 1
            ? files[0].name === USERS_DATABASE && isMongo
                ? 'Restore users and roles'
                : `Restore ${files[0].name}`
            : `Restore ${plural(files.length, 'file')}`;
    const problem = Object.values(errors as Record<string, string>)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post(url);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>
                            From the backup taken {takenAt}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="restore-target">Restore into</Label>
                        <Select
                            value={target ? String(target.id) : ''}
                            onValueChange={(id) =>
                                setData('destination_connection_id', Number(id))
                            }
                        >
                            <SelectTrigger
                                id="restore-target"
                                className="w-full"
                            >
                                <SelectValue placeholder="Choose a connection" />
                            </SelectTrigger>
                            <SelectContent>
                                {targets.map((option) => (
                                    <SelectItem
                                        key={option.id}
                                        value={String(option.id)}
                                    >
                                        {option.name} (
                                        {describeConnection(option)})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Neo4jDowntimeNotice connection={target} restore />
                    </div>

                    {isMongo && databases.length > 0 && (
                        <>
                            <fieldset className="grid gap-2">
                                <legend className="mb-2 text-sm font-medium">
                                    Database name after restore
                                </legend>
                                <div className="-m-1 grid max-h-60 gap-2 overflow-y-auto p-1">
                                    {files.map((file, index) =>
                                        file.name === USERS_DATABASE ? null : (
                                            <label
                                                key={file.id}
                                                className="grid grid-cols-[minmax(0,1fr)_16px_minmax(0,1.2fr)] items-center gap-2"
                                            >
                                                <span
                                                    className="truncate font-mono text-[13px]"
                                                    title={file.name}
                                                >
                                                    {file.name}
                                                </span>
                                                <ArrowRight className="size-4 text-muted-foreground" />
                                                <Input
                                                    value={
                                                        data.files[index].target
                                                    }
                                                    onChange={(e) =>
                                                        setData(
                                                            'files',
                                                            data.files.map(
                                                                (item) =>
                                                                    item.id ===
                                                                    file.id
                                                                        ? {
                                                                              ...item,
                                                                              target: e
                                                                                  .target
                                                                                  .value,
                                                                          }
                                                                        : item,
                                                            ),
                                                        )
                                                    }
                                                    className="font-mono"
                                                    aria-label={`New name for ${file.name}`}
                                                />
                                            </label>
                                        ),
                                    )}
                                </div>
                            </fieldset>

                            <fieldset className="grid gap-2 text-sm">
                                <legend className="mb-2 font-medium">
                                    If a database with that name exists
                                </legend>
                                {[
                                    {
                                        replace: true,
                                        text: 'Replace its collections with the ones in this backup',
                                    },
                                    {
                                        replace: false,
                                        text: 'Keep what is there and only add missing documents',
                                    },
                                ].map(({ replace, text }) => (
                                    <label
                                        key={String(replace)}
                                        className="flex cursor-pointer items-start gap-2.5"
                                    >
                                        <input
                                            type="radio"
                                            name="replace_existing"
                                            checked={
                                                data.replace_existing ===
                                                replace
                                            }
                                            onChange={() =>
                                                setData(
                                                    'replace_existing',
                                                    replace,
                                                )
                                            }
                                            className="mt-0.5 size-4 shrink-0 accent-primary"
                                        />
                                        {text}
                                    </label>
                                ))}
                            </fieldset>

                            {data.replace_existing && target && (
                                <p className="rounded-lg bg-amber-100 px-3 py-2.5 text-sm text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">
                                    Collections on {target.name} that are also
                                    in this backup will be dropped and replaced.
                                </p>
                            )}
                        </>
                    )}

                    {isMongo &&
                        files.some(({ name }) => name === USERS_DATABASE) && (
                            <p className="text-sm text-muted-foreground">
                                Users and roles that are missing are added.
                                Existing ones keep their passwords.
                            </p>
                        )}

                    {sourceType === 's3' && (
                        <p className="rounded-lg bg-amber-100 px-3 py-2.5 text-sm text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">
                            Files in the bucket with the same name will be
                            overwritten.
                        </p>
                    )}

                    {problem && (
                        <p role="alert" className="text-sm text-red-500">
                            {problem}
                        </p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing || !target}>
                            {title}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
