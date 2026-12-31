import { PlugSocketIcon } from '@hugeicons/core-free-icons';
import { HugeiconsIcon } from '@hugeicons/react';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { destroy } from '@/actions/App/Http/Controllers/Settings/ConnectedAppController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { toast } from '@/components/ui/toast';

export type ConnectedApp = {
    id: string;
    name: string;
    scopes: string[];
    last_renewed_at_diff: string | null;
};

/**
 * What each OAuth scope lets an app do, in the words of the consent screen.
 * A scope with no entry is shown as its raw name rather than hidden.
 */
const SCOPE_COPY: Record<string, string> = {
    'mcp:use':
        'Can read, create, send and delete content in your workspaces, within your role.',
};

/**
 * One row of the connected apps list. The server flashes the toast when the
 * app is disconnected, so only a failed request is reported from here.
 */
export default function ConnectedAppItem({ app }: { app: ConnectedApp }) {
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    function disconnect(): void {
        router.delete(destroy.url(app.id), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onError: () =>
                toast.add({
                    type: 'error',
                    title: 'Failed to disconnect the app.',
                }),
            onFinish: () => {
                setProcessing(false);
                setConfirmOpen(false);
            },
        });
    }

    return (
        <div
            className="flex flex-col gap-4 border-b px-6 py-5 last:border-b-0 sm:flex-row sm:items-center sm:justify-between sm:gap-8 sm:px-7"
            data-test="connected-app"
        >
            <div className="flex min-w-0 items-start gap-4">
                <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted">
                    <HugeiconsIcon
                        icon={PlugSocketIcon}
                        className="size-5 text-muted-foreground"
                        aria-hidden="true"
                    />
                </div>
                <div className="min-w-0 space-y-1">
                    <p className="truncate font-medium tracking-tight">
                        {app.name}
                    </p>
                    {app.scopes.map((scope) => (
                        <p
                            key={scope}
                            className="text-sm text-muted-foreground"
                        >
                            {SCOPE_COPY[scope] ?? scope}
                        </p>
                    ))}
                    {app.last_renewed_at_diff && (
                        <p className="text-xs text-muted-foreground">
                            Access last renewed {app.last_renewed_at_diff}
                        </p>
                    )}
                </div>
            </div>

            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogTrigger
                    render={
                        <Button
                            variant="outline"
                            className="w-full shrink-0 sm:w-auto"
                            data-test="disconnect-app-button"
                        />
                    }
                >
                    Disconnect
                </DialogTrigger>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Disconnect {app.name}</DialogTitle>
                        <DialogDescription>
                            {app.name} will stop being able to act as you right
                            away. You can connect it again at any time by
                            authorizing it from the app.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <DialogClose render={<Button variant="secondary" />}>
                            Cancel
                        </DialogClose>
                        <Button
                            variant="destructive"
                            disabled={processing}
                            onClick={disconnect}
                            data-test="confirm-disconnect-app-button"
                        >
                            {processing && <Spinner data-icon="inline-start" />}
                            Disconnect
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
