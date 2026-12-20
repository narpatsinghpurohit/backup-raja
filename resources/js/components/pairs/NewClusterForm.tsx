import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { addCluster } from '@/services/pairs-api';
import { useState } from 'react';
import type { ClusterContents, PairSourceOption } from './types';

interface Props {
    onAdded: (source: PairSourceOption, contents: ClusterContents) => void;
    onCancel: () => void;
}

/** Add a MongoDB cluster from within the pair form. It sits inside another form, so it has no form of its own. */
export function NewClusterForm({ onAdded, onCancel }: Props) {
    const [name, setName] = useState('');
    const [uri, setUri] = useState('');
    const [connecting, setConnecting] = useState(false);
    const [problem, setProblem] = useState('');

    const connect = async () => {
        setConnecting(true);
        setProblem('');

        try {
            const { source, ...contents } = await addCluster({ name, uri });
            onAdded(source, contents);
        } catch (error) {
            setProblem((error as Error).message);
            setConnecting(false);
        }
    };

    const connectOnEnter = (e: React.KeyboardEvent) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            void connect();
        }
    };

    return (
        <div className="grid gap-4 border-t pt-4">
            <div className="grid gap-2">
                <Label htmlFor="cluster-name">Cluster name</Label>
                <Input
                    id="cluster-name"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    onKeyDown={connectOnEnter}
                    placeholder="Production Cluster"
                    autoFocus
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="cluster-uri">Connection URI</Label>
                <Input
                    id="cluster-uri"
                    value={uri}
                    onChange={(e) => setUri(e.target.value)}
                    onKeyDown={connectOnEnter}
                    placeholder="mongodb+srv://user:password@cluster.mongodb.net"
                    className="font-mono"
                    autoComplete="off"
                    spellCheck={false}
                    aria-describedby="cluster-uri-help"
                />
                <p
                    id="cluster-uri-help"
                    className="text-sm text-muted-foreground"
                >
                    No database name needed. The user must be able to read every
                    database you want to back up. The cluster is also saved
                    under Connections.
                </p>
            </div>
            {problem && (
                <p role="alert" className="text-sm text-red-500">
                    {problem}
                </p>
            )}
            <div className="flex gap-2">
                <Button type="button" onClick={connect} disabled={connecting}>
                    {connecting ? 'Connecting' : 'Find databases'}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    onClick={onCancel}
                    disabled={connecting}
                >
                    Cancel
                </Button>
            </div>
        </div>
    );
}
