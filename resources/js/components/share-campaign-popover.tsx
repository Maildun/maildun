import {
    Copy01Icon,
    Link01Icon,
    LinkSquare02Icon,
    Tick02Icon,
} from '@hugeicons/core-free-icons';
import { HugeiconsIcon } from '@hugeicons/react';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupButton,
    InputGroupInput,
} from '@/components/ui/input-group';
import {
    Popover,
    PopoverContent,
    PopoverDescription,
    PopoverHeader,
    PopoverTitle,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Spinner } from '@/components/ui/spinner';
import { toast } from '@/components/ui/toast';
import { useClipboard } from '@/hooks/use-clipboard';
import { destroy, store } from '@/routes/emails/share-link';

type Props = {
    teamSlug: string;
    campaignUuid: string;
    shareUrl: string | null;
    disabled?: boolean;
};

/**
 * Creates, copies, resets, and disables a campaign's public view link.
 */
export default function ShareCampaignPopover({
    teamSlug,
    campaignUuid,
    shareUrl,
    disabled = false,
}: Props) {
    const [copiedText, copy] = useClipboard();
    const [processing, setProcessing] = useState(false);

    const visitOptions = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
    };

    const createLink = () => {
        router.post(store.url([teamSlug, campaignUuid]), {}, visitOptions);
    };

    const disableLink = () => {
        router.delete(destroy.url([teamSlug, campaignUuid]), visitOptions);
    };

    const copyLink = async () => {
        if (shareUrl && (await copy(shareUrl))) {
            toast.add({ type: 'success', title: 'Link copied.' });
        }
    };

    return (
        <Popover>
            <PopoverTrigger
                render={
                    <Button
                        type="button"
                        variant="outline"
                        disabled={disabled}
                        data-test="share-campaign-button"
                    />
                }
            >
                <HugeiconsIcon icon={Link01Icon} data-icon="inline-start" />
                Share
            </PopoverTrigger>
            <PopoverContent align="end" className="w-96">
                <PopoverHeader>
                    <PopoverTitle>Public link</PopoverTitle>
                    <PopoverDescription>
                        Anyone with the link can view this campaign. It shows
                        the latest saved design with sample personalization.
                    </PopoverDescription>
                </PopoverHeader>

                {shareUrl ? (
                    <div className="flex flex-col gap-3">
                        <InputGroup>
                            <InputGroupInput
                                readOnly
                                value={shareUrl}
                                placeholder="https://example.com/view/c/…"
                                aria-label="Public link"
                                onFocus={(event) => event.target.select()}
                                data-test="share-campaign-url"
                            />
                            <InputGroupAddon align="inline-end">
                                <InputGroupButton
                                    size="icon-xs"
                                    aria-label="Copy link"
                                    onClick={copyLink}
                                >
                                    <HugeiconsIcon
                                        icon={
                                            copiedText === shareUrl
                                                ? Tick02Icon
                                                : Copy01Icon
                                        }
                                    />
                                </InputGroupButton>
                                <InputGroupButton
                                    size="icon-xs"
                                    aria-label="Open link"
                                    render={
                                        <a
                                            href={shareUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        />
                                    }
                                >
                                    <HugeiconsIcon icon={LinkSquare02Icon} />
                                </InputGroupButton>
                            </InputGroupAddon>
                        </InputGroup>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={processing}
                                onClick={createLink}
                                data-test="share-campaign-reset"
                            >
                                Reset link
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={processing}
                                onClick={disableLink}
                                data-test="share-campaign-disable"
                            >
                                Disable link
                            </Button>
                        </div>
                    </div>
                ) : (
                    <Button
                        type="button"
                        disabled={processing}
                        onClick={createLink}
                        data-test="share-campaign-create"
                    >
                        {processing ? (
                            <Spinner data-icon="inline-start" />
                        ) : (
                            <HugeiconsIcon
                                icon={Link01Icon}
                                data-icon="inline-start"
                            />
                        )}
                        Create public link
                    </Button>
                )}
            </PopoverContent>
        </Popover>
    );
}
