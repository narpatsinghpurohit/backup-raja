import { AlertCircle, CheckCircle2 } from 'lucide-react';

/** What just happened, above the page it happened on. */
export function Notice({
    message,
    problem,
}: {
    message?: string | null;
    problem?: string | null;
}) {
    if (problem) {
        return (
            <div
                role="alert"
                className="mb-6 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 p-4 text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300"
            >
                <AlertCircle className="mt-0.5 h-5 w-5 shrink-0" />
                <p>{problem}</p>
            </div>
        );
    }

    if (message) {
        return (
            <div
                role="status"
                className="mb-6 flex items-center gap-3 rounded-lg border border-green-200 bg-green-50 p-4 text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300"
            >
                <CheckCircle2 className="h-5 w-5 shrink-0" />
                <p>{message}</p>
            </div>
        );
    }

    return null;
}
