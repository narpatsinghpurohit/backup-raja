import { AlertTriangle } from 'lucide-react';

interface Neo4jDowntimeNoticeProps {
  connection?: { name: string; type: string };
  restore?: boolean;
}

export function Neo4jDowntimeNotice({ connection, restore = false }: Neo4jDowntimeNoticeProps) {
  if (connection?.type !== 'neo4j') return null;

  return (
    <div className="mt-2 flex items-start gap-2 rounded-md bg-yellow-100 p-3 text-sm text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-200">
      <AlertTriangle className="mt-0.5 h-4 w-4 flex-shrink-0" />
      <span>
        {restore ? (
          <>
            Neo4j on <strong>{connection.name}</strong> goes offline during the restore, and its data is replaced. The
            current data is saved on that server first and put back if the restore fails.
          </>
        ) : (
          <>
            Neo4j on <strong>{connection.name}</strong> goes offline during each backup and is started again afterwards.
          </>
        )}
      </span>
    </div>
  );
}
