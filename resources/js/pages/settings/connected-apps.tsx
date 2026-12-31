import { PlugSocketIcon } from '@hugeicons/core-free-icons';
import { HugeiconsIcon } from '@hugeicons/react';
import { Head } from '@inertiajs/react';
import ConnectedAppItem from '@/components/connected-app-item';
import type { ConnectedApp } from '@/components/connected-app-item';
import { SettingsPageHeader } from '@/components/settings-page-header';
import { SettingsPanel } from '@/components/settings-panel';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';

export default function ConnectedApps({ apps }: { apps: ConnectedApp[] }) {
    return (
        <>
            <Head title="Connected apps" />

            <div className="flex flex-col gap-8">
                <SettingsPageHeader title="Connected apps" />
                <SettingsPanel
                    variant="inset"
                    title="Apps with access to your account"
                    description="Apps you have allowed to act as you, such as an AI assistant using Maildun. Disconnect any you no longer use."
                >
                    {apps.length > 0 ? (
                        <div data-test="connected-apps-list">
                            {apps.map((app) => (
                                <ConnectedAppItem key={app.id} app={app} />
                            ))}
                        </div>
                    ) : (
                        <Empty>
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <HugeiconsIcon icon={PlugSocketIcon} />
                                </EmptyMedia>
                                <EmptyTitle>No connected apps</EmptyTitle>
                                <EmptyDescription>
                                    An app appears here after you approve it on
                                    the Maildun consent screen.
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    )}
                </SettingsPanel>
            </div>
        </>
    );
}
