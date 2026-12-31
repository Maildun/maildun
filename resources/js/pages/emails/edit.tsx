import {
    Alert01Icon,
    ArrowLeft01Icon,
    Attachment01Icon,
    CheckmarkCircle02Icon,
    Clock01Icon,
    Delete02Icon,
    Edit03Icon,
    File01Icon,
    FolderLibraryIcon,
    Link01Icon,
    MoreHorizontalIcon,
    TagsIcon,
    Upload01Icon,
} from '@hugeicons/core-free-icons';
import { HugeiconsIcon } from '@hugeicons/react';
import {
    Head,
    Link,
    router,
    setLayoutProps,
    useForm,
    useHttp,
} from '@inertiajs/react';
import type {
    EmailEditorHandle,
    MergeTag,
} from '@maildun/email-builder/editor';
import type { FormEvent } from 'react';
import { Suspense, useEffect, useMemo, useRef, useState } from 'react';
import { AddMergeFieldDialog } from '@/components/add-merge-field-dialog';
import { CampaignSetupRow } from '@/components/campaign-setup-row';
import DeleteEmailModal from '@/components/delete-email-modal';
import type { AssistantModel } from '@/components/design-assistant';
import { DesignAssistantIcon } from '@/components/design-assistant-icon';
import { EmailBuilderActions } from '@/components/email-builder-actions';
import {
    DesignAssistant,
    EmailBuilderEditor,
    EmailEditorFallback,
    EmailHtmlEditor,
    EmailSourceEditor,
} from '@/components/lazy-email-editors';
import MediaLibraryDialog from '@/components/media-library-dialog';
import PersonalizationTagsDialog from '@/components/personalization-tags-dialog';
import SaveEmailAsTemplateDialog from '@/components/save-email-as-template-dialog';
import { useSavedSectionsGroup } from '@/components/saved-sections-group';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import {
    Callout,
    CalloutActions,
    CalloutContent,
    CalloutHeading,
    CalloutText,
} from '@/components/ui/callout';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/components/ui/toast';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useBuilderMediaPicker } from '@/hooks/use-builder-media-picker';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import {
    firstUploadErrorMessage,
    useUploadToast,
} from '@/hooks/use-upload-toast';
import { readStoredModel } from '@/lib/assistant-model';
import {
    BUILDER_MERGE_TAGS,
    builderConditions,
    EMPTY_BUILDER_DOCUMENT,
    getChildrenIds,
    htmlToBuilderDocument,
    isSourceEditor,
    renderBuilderHtml,
    renderSourceHtml,
    toBuilderDocument,
} from '@/lib/email-builder';
import type { SavedSection } from '@/lib/email-builder';
import { generatePreheader } from '@/lib/generate-preheader';
import { cn } from '@/lib/utils';
import {
    checkLinks,
    designAssistant,
    index,
    preheader as preheaderRoute,
    previewAndSend,
    unschedule,
    update,
} from '@/routes/emails';
import {
    destroy as destroyAttachment,
    store as storeAttachments,
} from '@/routes/emails/attachments';
import { edit as editWorkspaceSenders } from '@/routes/teams/sender';
import type {
    EmailAudienceOption,
    EmailBuilderDocument,
    EmailDetail,
    EmailEditorMode,
    EmailSenderDefaults,
    EmailSenderOption,
    MediaLibraryData,
    SendReadiness,
    Team,
} from '@/types';
import type { AudienceAttributeTypeOption } from '@/types/audiences';

type Props = {
    email: EmailDetail;
    attachmentLimitMegabytes: number;
    audiences: EmailAudienceOption[];
    defaults: EmailSenderDefaults;
    senders: EmailSenderOption[];
    selectedSenderUuid: string | null;
    canManage: boolean;
    currentTeam: Team;
    mediaLibrary: MediaLibraryData | null;
    savedSections: SavedSection[];
    sendReadiness: SendReadiness;
    assistantModels: AssistantModel[];
    canAddFields: boolean;
    attributeTypes: AudienceAttributeTypeOption[];
    tags: { uuid: string; name: string }[];
};

/** The Select primitive has no "empty" value, so absence gets its own key. */
const NONE = '__none__';
const AUDIENCE_DEFAULT_SENDER = 'audience-default';
const CURRENT_SENDER = 'current-sender';

const ATTACHMENT_ACCEPT =
    'image/jpeg,image/gif,image/png,application/pdf,application/zip,.jpeg,.jpg,.gif,.png,.pdf,.zip';

type LinkCheckResponse = {
    checked: number;
    broken: { url: string; status: number | null; reason: string }[];
};

type SectionValue =
    'name' | 'sender' | 'recipients' | 'subject' | 'design' | 'settings';

type DialogSection = Exclude<SectionValue, 'design'>;

const SECTIONS: { value: SectionValue; fields: string[] }[] = [
    { value: 'name', fields: ['name'] },
    {
        value: 'sender',
        fields: ['sender_uuid'],
    },
    { value: 'recipients', fields: ['audience', 'segment'] },
    { value: 'subject', fields: ['subject', 'preheader'] },
    { value: 'design', fields: ['html', 'source', 'design'] },
    {
        value: 'settings',
        fields: [
            'plain_text',
            'query_string',
            'track_clicks',
            'track_opens',
            'attachments',
        ],
    },
];

function CampaignDesignPreview({
    editor,
    design,
    html,
    source,
}: {
    editor: EmailEditorMode;
    design: EmailBuilderDocument | null;
    html: string;
    source: string;
}) {
    const previewHtml =
        editor === 'builder' && design
            ? renderBuilderHtml(toBuilderDocument(design))
            : isSourceEditor(editor) && source.trim() !== ''
              ? renderSourceHtml(source, editor)
              : html;
    const preview =
        previewHtml.trim() !== '' ? (
            <iframe
                title="Campaign design preview"
                sandbox=""
                srcDoc={previewHtml}
                tabIndex={-1}
                className="pointer-events-none h-full w-full border-0 bg-background"
            />
        ) : null;

    if (!preview) {
        return null;
    }

    return (
        <div className="px-6 pb-6" data-test="campaign-design-preview">
            <div className="flex h-72 items-start justify-center overflow-hidden rounded-lg bg-muted">
                <div className="pointer-events-none h-[800px] w-[600px] shrink-0 origin-top scale-[0.48]">
                    {preview}
                </div>
            </div>
        </div>
    );
}

export default function EmailEdit({
    email,
    attachmentLimitMegabytes,
    audiences,
    defaults,
    senders,
    selectedSenderUuid,
    canManage,
    currentTeam,
    mediaLibrary,
    savedSections,
    sendReadiness,
    assistantModels,
    canAddFields,
    attributeTypes,
    tags,
}: Props) {
    const [view, setView] = useState<'hub' | 'design'>('hub');
    const [assistantOpen, setAssistantOpen] = useState(false);
    const [assistantWorking, setAssistantWorking] = useState(false);
    const assistantAvailable =
        email.editor === 'builder' && canManage && assistantModels.length > 0;
    const [openSection, setOpenSection] = useState<DialogSection | null>(null);
    const [cancellingSchedule, setCancellingSchedule] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [tagsDialogOpen, setTagsDialogOpen] = useState(false);
    const [uploadingAttachments, setUploadingAttachments] = useState(false);
    const [linkCheckResult, setLinkCheckResult] =
        useState<LinkCheckResponse | null>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const builderRef = useRef<EmailEditorHandle>(null);
    const savedSectionsGroup = useSavedSectionsGroup({
        teamSlug: currentTeam.slug,
        sections: savedSections,
        canManage,
    });
    const paletteGroups = useMemo(
        () => [savedSectionsGroup],
        [savedSectionsGroup],
    );
    const uploadToast = useUploadToast();
    const linkCheck = useHttp<Record<string, never>, LinkCheckResponse>({});
    const [templateBody, setTemplateBody] = useState<{
        html: string;
        source: string;
        design: EmailBuilderDocument | null;
        subject: string;
        preheader: string;
    } | null>(null);

    const form = useForm<{
        name: string;
        subject: string;
        preheader: string;
        sender_uuid: string | null;
        html: string;
        source: string;
        plain_text: string;
        query_string: string;
        track_clicks: boolean;
        track_opens: boolean;
        attachments: string;
        design: EmailBuilderDocument | null;
        audience: string | null;
        segment: string | null;
    }>({
        name: email.name,
        subject: email.subject,
        preheader: email.preheader ?? '',
        sender_uuid: selectedSenderUuid,
        html: email.html ?? '',
        source: email.source,
        plain_text: email.plain_text,
        query_string: email.query_string,
        track_clicks: email.track_clicks,
        track_opens: email.track_opens,
        attachments: '',
        design:
            email.editor === 'builder'
                ? email.design
                    ? toBuilderDocument(email.design)
                    : htmlToBuilderDocument(email.html ?? '')
                : null,
        audience: email.audience,
        segment: email.segment,
    });

    const selectedAudience = audiences.find(
        (audience) => audience.uuid === form.data.audience,
    );
    const selectedSegment = selectedAudience?.segments.find(
        (segment) => segment.uuid === form.data.segment,
    );

    const {
        mediaDialogOpen,
        setMediaDialogOpen,
        changeMediaDialogOpen,
        pickBuilderImage,
        insertMedia,
        uploadBuilderImage,
    } = useBuilderMediaPicker({
        builderRef,
        canEdit: canManage && !form.processing,
        hasMediaLibrary: Boolean(mediaLibrary),
        uploadTeamSlug:
            canManage && mediaLibrary?.canUpload ? currentTeam.slug : null,
    });
    const [addFieldOpen, setAddFieldOpen] = useState(false);
    const addFieldResolve = useRef<((tag: MergeTag | null) => void) | null>(
        null,
    );

    useEffect(() => {
        return () => addFieldResolve.current?.(null);
    }, []);

    const createMergeField = (): Promise<MergeTag | null> => {
        addFieldResolve.current?.(null);

        return new Promise((resolve) => {
            addFieldResolve.current = resolve;
            setAddFieldOpen(true);
        });
    };

    const finishAddField = (tag: MergeTag | null) => {
        addFieldResolve.current?.(tag);
        addFieldResolve.current = null;
        setAddFieldOpen(false);
    };

    const uploadAttachments = (files: FileList) => {
        if (files.length === 0 || uploadingAttachments) {
            return;
        }

        router.post(
            storeAttachments.url([currentTeam.slug, email.uuid]),
            { attachments: Array.from(files) },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                only: ['email'],
                onStart: () => {
                    setUploadingAttachments(true);
                    uploadToast.begin({
                        title:
                            files.length === 1
                                ? 'Uploading attachment…'
                                : `Uploading ${files.length} attachments…`,
                        files: Array.from(files),
                    });
                },
                onProgress: (progress) => uploadToast.setProgress(progress),
                onSuccess: () => {
                    form.clearErrors('attachments');
                    uploadToast.succeed({
                        title:
                            files.length === 1
                                ? 'Attachment uploaded.'
                                : `${files.length} attachments uploaded.`,
                    });
                },
                onError: (errors) => {
                    const message = Object.entries(errors).find(([key]) =>
                        key.startsWith('attachments'),
                    )?.[1];

                    form.setError(
                        'attachments',
                        typeof message === 'string'
                            ? message
                            : 'Failed to upload attachments.',
                    );
                    uploadToast.fail({
                        title: firstUploadErrorMessage(
                            errors,
                            'Failed to upload attachments.',
                        ),
                    });
                },
                onHttpException: () => {
                    uploadToast.fail({
                        title: 'Failed to upload attachments.',
                    });
                },
                onNetworkError: () => {
                    uploadToast.fail({
                        title: 'Failed to upload attachments.',
                    });
                },
                onCancel: () =>
                    uploadToast.fail({ title: 'Upload cancelled.' }),
                onFinish: () => {
                    setUploadingAttachments(false);

                    if (fileInputRef.current) {
                        fileInputRef.current.value = '';
                    }
                },
            },
        );
    };

    const removeAttachment = (uuid: string) => {
        router.delete(
            destroyAttachment.url([currentTeam.slug, email.uuid, uuid]),
            {
                preserveScroll: true,
                preserveState: true,
                only: ['email'],
                onSuccess: () =>
                    toast.add({
                        type: 'success',
                        title: 'Attachment removed.',
                    }),
            },
        );
    };

    const cancelSchedule = () => {
        router.delete(unschedule.url([currentTeam.slug, email.uuid]), {
            preserveScroll: true,
            onStart: () => setCancellingSchedule(true),
            onFinish: () => setCancellingSchedule(false),
            onError: () =>
                toast.add({
                    type: 'error',
                    title: 'The schedule could not be cancelled.',
                }),
        });
    };

    const runLinkCheck = () => {
        void linkCheck
            .get(checkLinks.url([currentTeam.slug, email.uuid]), {
                onSuccess: setLinkCheckResult,
            })
            .catch(() => {
                toast.add({
                    type: 'error',
                    title: 'Links could not be checked.',
                });
            });
    };

    const errorFor = (value: SectionValue) =>
        SECTIONS.find((entry) => entry.value === value)?.fields.some(
            (field) => form.errors[field as keyof typeof form.errors],
        ) ?? false;

    const revealSection = (section: SectionValue) => {
        if (section === 'design') {
            setOpenSection(null);
            setView('design');

            return;
        }

        setView('hub');
        setOpenSection(section);
    };

    const saveDraft = (onSuccess?: () => void) => {
        setLinkCheckResult(null);

        form.transform((data) => ({
            ...data,
            html:
                email.editor === 'builder' && data.design
                    ? renderBuilderHtml(data.design)
                    : email.editor === 'plain_text' ||
                        email.editor === 'markdown'
                      ? renderSourceHtml(data.source, email.editor)
                      : data.html,
            source:
                email.editor === 'plain_text' || email.editor === 'markdown'
                    ? data.source
                    : '',
            plain_text:
                email.editor === 'plain_text' ? data.source : data.plain_text,
            design: email.editor === 'builder' ? data.design : null,
        }));

        form.patch(update.url([currentTeam.slug, email.uuid]), {
            preserveScroll: true,
            onSuccess: () => {
                form.setDefaults();
                onSuccess?.();
            },
            onError: (errors) => {
                const firstSection = SECTIONS.find((entry) =>
                    entry.fields.some((field) => errors[field]),
                );

                if (firstSection) {
                    revealSection(firstSection.value);
                }
            },
        });
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        saveDraft();
    };

    const saveSection = () => {
        saveDraft(() => setOpenSection(null));
    };

    /**
     * Closing a section dialog without saving (Cancel, Esc, clicking outside)
     * puts that section's fields back to their saved values, so abandoned
     * edits never linger in the form or block Preview and Send.
     */
    const changeSection = (section: DialogSection, open: boolean) => {
        if (open) {
            setOpenSection(section);

            return;
        }

        const fields = (SECTIONS.find((entry) => entry.value === section)
            ?.fields ?? []) as (keyof typeof form.data)[];

        form.reset(...fields);
        form.clearErrors(...fields);
        setOpenSection(null);
    };

    const openTemplateDialog = () => {
        const isBuilder = email.editor === 'builder';
        const sourceEditor = isSourceEditor(email.editor) ? email.editor : null;

        setTemplateBody({
            html:
                isBuilder && form.data.design
                    ? renderBuilderHtml(form.data.design)
                    : sourceEditor
                      ? renderSourceHtml(form.data.source, sourceEditor)
                      : form.data.html,
            source: sourceEditor ? form.data.source : '',
            design: isBuilder ? form.data.design : null,
            subject: form.data.subject,
            preheader: form.data.preheader,
        });
    };

    const recipientCount = selectedSegment
        ? selectedSegment.subscribed_count
        : (selectedAudience?.subscribed_count ?? 0);

    const hasBody =
        email.editor === 'builder'
            ? form.data.design !== null &&
              getChildrenIds(form.data.design).length > 0
            : email.editor === 'plain_text' || email.editor === 'markdown'
              ? form.data.source.trim() !== ''
              : form.data.html.trim() !== '';

    const selectedSender = senders.find(
        (sender) => sender.uuid === form.data.sender_uuid,
    );
    const audienceSenderName =
        selectedAudience?.from_name ?? defaults.from_name;
    const audienceSenderAddress =
        selectedAudience?.from_address ?? defaults.from_address;
    const senderName =
        form.data.sender_uuid === AUDIENCE_DEFAULT_SENDER
            ? audienceSenderName
            : form.data.sender_uuid === CURRENT_SENDER
              ? email.from_name
              : selectedSender?.name;
    const senderAddress =
        form.data.sender_uuid === AUDIENCE_DEFAULT_SENDER
            ? audienceSenderAddress
            : form.data.sender_uuid === CURRENT_SENDER
              ? email.from_address
              : selectedSender?.email;
    const senderDone = Boolean(senderAddress);
    const recipientsDone = form.data.audience !== null && recipientCount > 0;
    const subjectDone = form.data.subject.trim() !== '';
    // Workspace setup the hub cannot fix itself; recipients and content are
    // covered by the live form checks below.
    const setupProblems = sendReadiness.checks.filter(
        (check) =>
            !check.passed &&
            (check.key === 'provider' || check.key === 'sender'),
    );
    const sendBlockers = [
        !subjectDone && 'Add a subject line',
        !hasBody && 'Design the email',
        form.data.audience === null && 'Choose recipients',
        form.data.audience !== null &&
            recipientCount === 0 &&
            'The selected recipients have nobody to send to',
        form.isDirty && 'Save your changes',
        ...setupProblems.map((check) => check.message),
    ].filter((blocker): blocker is string => typeof blocker === 'string');
    const readyToSend = sendBlockers.length === 0;

    useUnsavedChanges(form.isDirty);

    const senderSummary = senderAddress
        ? [senderName, senderAddress].filter(Boolean).join(' · ')
        : 'Select a verified sender';
    const audienceDefaultSender = audienceSenderAddress
        ? `${audienceSenderName ? `${audienceSenderName} — ` : ''}${audienceSenderAddress}`
        : 'Not configured';
    const senderItems = [
        {
            label: `${selectedAudience ? `${selectedAudience.name} default` : 'Audience default'} — ${audienceDefaultSender}`,
            value: AUDIENCE_DEFAULT_SENDER,
        },
        ...(form.data.sender_uuid === CURRENT_SENDER
            ? [
                  {
                      label: `Current sender — ${[email.from_name, email.from_address].filter(Boolean).join(' — ') || 'Custom sender'}`,
                      value: CURRENT_SENDER,
                  },
              ]
            : []),
        ...senders.map((sender) => ({
            label: sender.name
                ? `${sender.name} — ${sender.email}`
                : sender.email,
            value: sender.uuid,
        })),
    ];
    const recipientsSummary = selectedAudience
        ? `${selectedAudience.name}${selectedSegment ? ` · ${selectedSegment.name}` : ''} · ${recipientCount} ${recipientCount === 1 ? 'person' : 'people'}`
        : 'The people who receive your campaign';
    const subjectSummary = subjectDone
        ? form.data.subject
        : 'Add a subject line for this campaign.';
    const designSummary = hasBody
        ? 'Email content ready'
        : 'Create your email content.';
    const settingsBits = [
        email.attachments.length > 0
            ? `${email.attachments.length} attachment${email.attachments.length === 1 ? '' : 's'}`
            : null,
        form.data.track_opens ? 'Opens tracked' : null,
        form.data.track_clicks ? 'Clicks tracked' : null,
    ].filter(Boolean);
    const settingsSummary =
        settingsBits.length > 0
            ? settingsBits.join(' · ')
            : 'Plain text, tracking, and attachments';

    const designing = view === 'design';

    setLayoutProps({ fullscreen: designing });

    const writePreheader = async (
        design: EmailBuilderDocument,
    ): Promise<string> => {
        const text = await generatePreheader(
            preheaderRoute.url([currentTeam.slug, email.uuid]),
            {
                design,
                subject: form.data.subject,
                model: readStoredModel(assistantModels),
            },
        );
        // The form's preheader is what gets sent, so keep it equal to the design's.
        form.setData('preheader', text);

        return text;
    };

    return (
        <>
            <Head title={`Edit ${form.data.name || email.name}`} />

            <form
                onSubmit={save}
                className={cn(
                    designing
                        ? 'relative flex h-dvh min-h-0 w-full flex-col overflow-hidden bg-background'
                        : 'flex min-w-0 flex-col gap-6',
                )}
                data-test={
                    designing ? 'campaign-design-shell' : 'campaign-setup-hub'
                }
            >
                {designing ? (
                    <>
                        <header
                            className="flex h-14 shrink-0 items-center justify-between gap-3 border-b bg-background px-3 sm:px-4"
                            data-test="campaign-design-navbar"
                        >
                            <div className="flex min-w-0 items-center gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label="Back to campaign setup"
                                    data-test="campaign-design-back"
                                    onClick={() => setView('hub')}
                                >
                                    <HugeiconsIcon icon={ArrowLeft01Icon} />
                                </Button>
                                <Separator
                                    orientation="vertical"
                                    className="hidden h-5 sm:block"
                                />
                                {canManage ? (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        className="group max-w-36 min-w-0 justify-start px-2 sm:max-w-56 lg:max-w-80"
                                        data-test="campaign-design-rename"
                                        onClick={() => setOpenSection('name')}
                                    >
                                        <span className="truncate">
                                            {form.data.name || email.name}
                                        </span>
                                        <span className="flex size-6 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground transition-colors group-hover:bg-accent group-hover:text-foreground">
                                            <HugeiconsIcon
                                                icon={Edit03Icon}
                                                className="size-3.5"
                                                data-icon="inline-end"
                                            />
                                        </span>
                                    </Button>
                                ) : (
                                    <p className="max-w-36 truncate px-2 text-sm font-medium sm:max-w-56 lg:max-w-80">
                                        {form.data.name || email.name}
                                    </p>
                                )}
                                <Badge
                                    variant="secondary"
                                    className="hidden md:inline-flex"
                                >
                                    Draft
                                </Badge>
                            </div>
                            <div className="flex shrink-0 flex-wrap items-center justify-end gap-2">
                                {email.editor === 'builder' ? (
                                    <EmailBuilderActions
                                        editor={builderRef}
                                        name={form.data.name || email.name}
                                        brandTheme={currentTeam.brandTheme}
                                        canManage={canManage}
                                    />
                                ) : null}
                                {email.editor === 'builder' ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        aria-label="Open media library"
                                        data-test="open-media-library"
                                        onClick={() => setMediaDialogOpen(true)}
                                    >
                                        <HugeiconsIcon
                                            icon={FolderLibraryIcon}
                                            data-icon="inline-start"
                                        />
                                        <span className="hidden lg:inline">
                                            Open media
                                        </span>
                                    </Button>
                                ) : null}
                                {assistantAvailable ? (
                                    <Button
                                        type="button"
                                        variant={
                                            assistantOpen
                                                ? 'secondary'
                                                : 'outline'
                                        }
                                        size="sm"
                                        aria-pressed={assistantOpen}
                                        aria-busy={assistantWorking}
                                        data-test="toggle-design-assistant"
                                        onClick={() =>
                                            setAssistantOpen((open) => !open)
                                        }
                                    >
                                        <DesignAssistantIcon
                                            loading={assistantWorking}
                                            data-icon="inline-start"
                                        />
                                        Assistant
                                    </Button>
                                ) : null}
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={!canManage}
                                    data-test="personalization-tags"
                                    onClick={() => setTagsDialogOpen(true)}
                                >
                                    <HugeiconsIcon
                                        icon={TagsIcon}
                                        data-icon="inline-start"
                                    />
                                    Personalization tags
                                </Button>
                                {canManage ? (
                                    <Button
                                        type="submit"
                                        size="sm"
                                        data-test="save-email-button"
                                        disabled={form.processing}
                                    >
                                        {form.processing && (
                                            <Spinner data-icon="inline-start" />
                                        )}
                                        Save
                                    </Button>
                                ) : null}
                            </div>
                        </header>
                        <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                            <Suspense fallback={<EmailEditorFallback />}>
                                {email.editor === 'builder' ? (
                                    <>
                                        <div className="flex min-h-0 min-w-0 flex-1">
                                            <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                                                <EmailBuilderEditor
                                                    ref={builderRef}
                                                    onPickImage={
                                                        mediaLibrary
                                                            ? pickBuilderImage
                                                            : undefined
                                                    }
                                                    onUploadImage={
                                                        uploadBuilderImage
                                                    }
                                                    onGeneratePreheader={
                                                        assistantAvailable
                                                            ? writePreheader
                                                            : undefined
                                                    }
                                                    conditions={builderConditions(
                                                        selectedAudience?.segments ??
                                                            [],
                                                        tags,
                                                    )}
                                                    onCreateMergeTag={
                                                        canAddFields &&
                                                        selectedAudience
                                                            ? createMergeField
                                                            : undefined
                                                    }
                                                    paletteGroups={
                                                        paletteGroups
                                                    }
                                                    assistantOpen={
                                                        assistantAvailable &&
                                                        assistantOpen
                                                    }
                                                    document={
                                                        form.data.design ??
                                                        EMPTY_BUILDER_DOCUMENT
                                                    }
                                                    disabled={!canManage}
                                                    fill
                                                    mergeTags={[
                                                        ...BUILDER_MERGE_TAGS,
                                                        ...(
                                                            selectedAudience?.attributes ??
                                                            []
                                                        ).map((attribute) => ({
                                                            key: attribute.key,
                                                            label: attribute.name,
                                                        })),
                                                    ]}
                                                    onChange={(design) =>
                                                        form.setData(
                                                            'design',
                                                            design,
                                                        )
                                                    }
                                                />
                                            </div>
                                            {assistantAvailable ? (
                                                <Suspense fallback={null}>
                                                    <DesignAssistant
                                                        url={designAssistant.url(
                                                            [
                                                                currentTeam.slug,
                                                                email.uuid,
                                                            ],
                                                        )}
                                                        models={assistantModels}
                                                        editor={builderRef}
                                                        open={assistantOpen}
                                                        campaign={{
                                                            name: form.data
                                                                .name,
                                                            subject:
                                                                form.data
                                                                    .subject,
                                                            preheader:
                                                                form.data
                                                                    .preheader,
                                                            audience:
                                                                selectedAudience?.name ??
                                                                null,
                                                        }}
                                                        onStreamingChange={
                                                            setAssistantWorking
                                                        }
                                                        onClose={() =>
                                                            setAssistantOpen(
                                                                false,
                                                            )
                                                        }
                                                    />
                                                </Suspense>
                                            ) : null}
                                        </div>
                                        <FieldError>
                                            {form.errors.design}
                                        </FieldError>
                                    </>
                                ) : email.editor === 'html' ? (
                                    <>
                                        <EmailHtmlEditor
                                            value={form.data.html}
                                            disabled={!canManage}
                                            aria-invalid={Boolean(
                                                form.errors.html,
                                            )}
                                            onChange={(html) =>
                                                form.setData('html', html)
                                            }
                                        />
                                        <FieldError>
                                            {form.errors.html}
                                        </FieldError>
                                    </>
                                ) : (
                                    <>
                                        <EmailSourceEditor
                                            editor={email.editor}
                                            value={form.data.source}
                                            disabled={!canManage}
                                            aria-invalid={Boolean(
                                                form.errors.source,
                                            )}
                                            onChange={(source) =>
                                                form.setData('source', source)
                                            }
                                        />
                                        <FieldError>
                                            {form.errors.source}
                                        </FieldError>
                                    </>
                                )}
                            </Suspense>
                        </div>
                    </>
                ) : (
                    <div className="mx-auto flex w-full max-w-3xl flex-col gap-6">
                        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                            <div className="flex min-w-0 flex-1 items-center gap-2">
                                <Link
                                    href={index(currentTeam.slug)}
                                    aria-label="Back to campaigns"
                                    className={cn(
                                        buttonVariants({
                                            variant: 'ghost',
                                            size: 'icon-sm',
                                        }),
                                        'shrink-0',
                                    )}
                                >
                                    <HugeiconsIcon icon={ArrowLeft01Icon} />
                                </Link>
                                <h1 className="min-w-0 flex-1 truncate text-xl font-semibold tracking-tight">
                                    {form.data.name || email.name}
                                </h1>
                                {canManage ? (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        className="shrink-0"
                                        aria-label="Rename campaign"
                                        data-test="rename-campaign"
                                        onClick={() => setOpenSection('name')}
                                    >
                                        <HugeiconsIcon icon={Edit03Icon} />
                                    </Button>
                                ) : null}
                                <Badge variant="secondary" className="shrink-0">
                                    Draft
                                </Badge>
                            </div>
                            <div className="flex flex-wrap items-center justify-end gap-2 sm:shrink-0 sm:flex-nowrap">
                                {canManage && (
                                    <>
                                        {readyToSend ? (
                                            <Link
                                                href={previewAndSend([
                                                    currentTeam.slug,
                                                    email.uuid,
                                                ])}
                                                className={buttonVariants()}
                                                data-test="preview-and-send-button"
                                            >
                                                Preview and Send
                                            </Link>
                                        ) : (
                                            <Tooltip>
                                                <TooltipTrigger
                                                    render={<span />}
                                                >
                                                    <Button
                                                        type="button"
                                                        disabled
                                                        data-test="preview-and-send-button"
                                                        aria-describedby="preview-and-send-blockers"
                                                    >
                                                        Preview and Send
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <ul
                                                        id="preview-and-send-blockers"
                                                        data-test="preview-and-send-blockers"
                                                        className="flex flex-col gap-0.5"
                                                    >
                                                        {sendBlockers.map(
                                                            (blocker) => (
                                                                <li
                                                                    key={
                                                                        blocker
                                                                    }
                                                                >
                                                                    {blocker}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </TooltipContent>
                                            </Tooltip>
                                        )}
                                        <DropdownMenu>
                                            <DropdownMenuTrigger
                                                render={
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        aria-label="Campaign actions"
                                                        data-test="campaign-hub-overflow"
                                                    />
                                                }
                                            >
                                                <HugeiconsIcon
                                                    icon={MoreHorizontalIcon}
                                                />
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent
                                                align="end"
                                                className="w-52"
                                            >
                                                <DropdownMenuGroup>
                                                    <DropdownMenuItem
                                                        data-test="save-as-template-button"
                                                        onClick={
                                                            openTemplateDialog
                                                        }
                                                    >
                                                        <HugeiconsIcon
                                                            icon={File01Icon}
                                                        />
                                                        Save as template
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem
                                                        variant="destructive"
                                                        data-test="delete-email-button"
                                                        onClick={() =>
                                                            setDeleteOpen(true)
                                                        }
                                                    >
                                                        <HugeiconsIcon
                                                            icon={Delete02Icon}
                                                        />
                                                        Delete campaign
                                                    </DropdownMenuItem>
                                                </DropdownMenuGroup>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </>
                                )}
                            </div>
                        </div>
                        {email.scheduled_at ? (
                            <Callout
                                variant="success"
                                icon={Clock01Icon}
                                inline
                                data-test="campaign-scheduled"
                            >
                                <CalloutContent>
                                    <CalloutHeading>
                                        Scheduled to send{' '}
                                        {new Date(
                                            email.scheduled_at,
                                        ).toLocaleString(undefined, {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        })}
                                    </CalloutHeading>
                                    <CalloutText>
                                        Maildun starts the send at this time
                                        (shown in your browser's time zone).
                                        Edits you save before then are included.
                                    </CalloutText>
                                </CalloutContent>
                                {canManage ? (
                                    <CalloutActions>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            data-test="cancel-schedule-button"
                                            disabled={cancellingSchedule}
                                            onClick={cancelSchedule}
                                        >
                                            Cancel schedule
                                        </Button>
                                    </CalloutActions>
                                ) : null}
                            </Callout>
                        ) : null}
                        {email.schedule_error ? (
                            <Callout
                                variant="danger"
                                icon={Alert01Icon}
                                role="alert"
                                data-test="campaign-schedule-error"
                            >
                                <CalloutContent>
                                    <CalloutHeading>
                                        The scheduled send did not start
                                    </CalloutHeading>
                                    <CalloutText>
                                        {email.schedule_error} Fix the problem,
                                        then send or schedule the campaign
                                        again.
                                    </CalloutText>
                                </CalloutContent>
                            </Callout>
                        ) : null}
                        {canManage && setupProblems.length > 0 ? (
                            <Callout
                                variant="warning"
                                icon={Alert01Icon}
                                data-test="campaign-setup-problems"
                            >
                                <CalloutContent>
                                    <CalloutHeading>
                                        This workspace cannot send yet
                                    </CalloutHeading>
                                    <CalloutText>
                                        <ul className="flex flex-col gap-1">
                                            {setupProblems.map((check) => (
                                                <li key={check.key}>
                                                    {check.message}{' '}
                                                    {check.action_url ? (
                                                        <a
                                                            href={
                                                                check.action_url
                                                            }
                                                            className="font-medium text-foreground underline underline-offset-4"
                                                        >
                                                            {check.key ===
                                                            'provider'
                                                                ? 'Set up email delivery'
                                                                : 'Manage senders'}
                                                        </a>
                                                    ) : null}
                                                </li>
                                            ))}
                                        </ul>
                                    </CalloutText>
                                </CalloutContent>
                            </Callout>
                        ) : null}
                        <div className="overflow-hidden rounded-2xl border bg-card">
                            <div className="divide-y">
                                <CampaignSetupRow
                                    testId="campaign-setup-sender"
                                    done={senderDone}
                                    title="Sender"
                                    summary={
                                        senderDone ? (
                                            <>
                                                {senderName ? (
                                                    <span className="font-medium text-foreground">
                                                        {senderName}
                                                    </span>
                                                ) : null}
                                                {senderName && senderAddress
                                                    ? ' · '
                                                    : null}
                                                {senderAddress}
                                            </>
                                        ) : (
                                            senderSummary
                                        )
                                    }
                                    actionLabel="Manage sender"
                                    hasError={errorFor('sender')}
                                    disabled={!canManage}
                                    onAction={() => setOpenSection('sender')}
                                />
                                <CampaignSetupRow
                                    testId="campaign-setup-recipients"
                                    done={recipientsDone}
                                    title="Recipients"
                                    summary={recipientsSummary}
                                    actionLabel={
                                        selectedAudience
                                            ? 'Manage recipients'
                                            : 'Add recipients'
                                    }
                                    hasError={errorFor('recipients')}
                                    disabled={!canManage}
                                    onAction={() =>
                                        setOpenSection('recipients')
                                    }
                                />
                                <CampaignSetupRow
                                    testId="campaign-setup-subject"
                                    done={subjectDone}
                                    title="Subject"
                                    summary={subjectSummary}
                                    actionLabel={
                                        subjectDone
                                            ? 'Edit subject'
                                            : 'Add subject'
                                    }
                                    hasError={errorFor('subject')}
                                    disabled={!canManage}
                                    onAction={() => setOpenSection('subject')}
                                />
                                <CampaignSetupRow
                                    testId="campaign-setup-design"
                                    done={hasBody}
                                    title="Design"
                                    summary={
                                        hasBody ? undefined : designSummary
                                    }
                                    actionLabel={
                                        hasBody
                                            ? 'Edit design'
                                            : 'Start designing'
                                    }
                                    hasError={errorFor('design')}
                                    disabled={!canManage}
                                    onAction={() => setView('design')}
                                >
                                    {hasBody ? (
                                        <CampaignDesignPreview
                                            editor={email.editor}
                                            design={form.data.design}
                                            html={form.data.html}
                                            source={form.data.source}
                                        />
                                    ) : null}
                                </CampaignSetupRow>
                                <CampaignSetupRow
                                    testId="campaign-setup-settings"
                                    done={false}
                                    title="Additional settings"
                                    summary={settingsSummary}
                                    actionLabel="Edit settings"
                                    hasError={errorFor('settings')}
                                    disabled={!canManage}
                                    onAction={() => setOpenSection('settings')}
                                />
                            </div>
                        </div>
                    </div>
                )}
            </form>

            {mediaLibrary ? (
                <MediaLibraryDialog
                    teamSlug={currentTeam.slug}
                    library={mediaLibrary}
                    open={mediaDialogOpen}
                    onOpenChange={changeMediaDialogOpen}
                    onInsert={canManage && designing ? insertMedia : undefined}
                    insertDisabled={form.processing}
                />
            ) : null}

            {selectedAudience ? (
                <AddMergeFieldDialog
                    teamSlug={currentTeam.slug}
                    audience={selectedAudience}
                    types={attributeTypes}
                    open={addFieldOpen}
                    onOpenChange={(open) => {
                        if (!open) {
                            finishAddField(null);
                        }
                    }}
                    onCreated={finishAddField}
                />
            ) : null}

            <PersonalizationTagsDialog
                attributes={selectedAudience?.attributes ?? []}
                audienceName={selectedAudience?.name ?? null}
                open={tagsDialogOpen}
                onOpenChange={setTagsDialogOpen}
            />

            <Dialog
                open={openSection === 'name'}
                onOpenChange={(open) => changeSection('name', open)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Campaign name</DialogTitle>
                        <DialogDescription>
                            Only your team sees this.
                        </DialogDescription>
                    </DialogHeader>
                    <Field data-invalid={Boolean(form.errors.name)}>
                        <FieldLabel htmlFor="name">Internal name</FieldLabel>
                        <Input
                            id="name"
                            data-test="email-name"
                            disabled={!canManage}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            placeholder="March newsletter"
                            aria-invalid={Boolean(form.errors.name)}
                        />
                        <FieldError>{form.errors.name}</FieldError>
                    </Field>
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={saveSection}
                        >
                            {form.processing && (
                                <Spinner data-icon="inline-start" />
                            )}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={openSection === 'sender'}
                onOpenChange={(open) => changeSection('sender', open)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Sender</DialogTitle>
                        <DialogDescription>
                            Use the audience sender by default, or choose a
                            different verified workspace sender for this
                            campaign.
                        </DialogDescription>
                    </DialogHeader>
                    <FieldGroup>
                        <Field data-invalid={Boolean(form.errors.sender_uuid)}>
                            <FieldLabel htmlFor="sender_uuid">
                                Sender
                            </FieldLabel>
                            <Select
                                items={senderItems}
                                value={form.data.sender_uuid}
                                onValueChange={(value) =>
                                    form.setData(
                                        'sender_uuid',
                                        typeof value === 'string'
                                            ? value
                                            : null,
                                    )
                                }
                                disabled={!canManage}
                            >
                                <SelectTrigger
                                    id="sender_uuid"
                                    className="w-full"
                                    data-test="campaign-sender-select"
                                    aria-invalid={Boolean(
                                        form.errors.sender_uuid,
                                    )}
                                >
                                    <SelectValue placeholder="Select a sender" />
                                </SelectTrigger>
                                <SelectContent alignItemWithTrigger={false}>
                                    <SelectGroup>
                                        {senderItems.map((sender) => (
                                            <SelectItem
                                                key={sender.value}
                                                value={sender.value}
                                            >
                                                {sender.label}
                                            </SelectItem>
                                        ))}
                                    </SelectGroup>
                                </SelectContent>
                            </Select>
                            <FieldDescription>
                                Only verified workspace senders are available.{' '}
                                <Link
                                    href={editWorkspaceSenders(
                                        currentTeam.slug,
                                    )}
                                    className="font-medium underline-offset-4 hover:underline"
                                >
                                    Manage senders
                                </Link>
                                .
                            </FieldDescription>
                            <FieldError>{form.errors.sender_uuid}</FieldError>
                        </Field>
                    </FieldGroup>
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={
                                form.processing ||
                                form.data.sender_uuid === null
                            }
                            onClick={saveSection}
                        >
                            {form.processing && (
                                <Spinner data-icon="inline-start" />
                            )}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={openSection === 'recipients'}
                onOpenChange={(open) => changeSection('recipients', open)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Recipients</DialogTitle>
                        <DialogDescription>
                            Who this campaign goes to when it is sent.
                        </DialogDescription>
                    </DialogHeader>
                    <FieldGroup>
                        <Field data-invalid={Boolean(form.errors.audience)}>
                            <FieldLabel htmlFor="audience">Audience</FieldLabel>
                            <Select
                                value={form.data.audience ?? NONE}
                                disabled={!canManage}
                                onValueChange={(value) =>
                                    form.setData({
                                        ...form.data,
                                        audience: value === NONE ? null : value,
                                        segment: null,
                                    })
                                }
                            >
                                <SelectTrigger
                                    id="audience"
                                    data-test="email-audience"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectGroup>
                                        <SelectItem value={NONE}>
                                            Not set
                                        </SelectItem>
                                        {audiences.map((audience) => (
                                            <SelectItem
                                                key={audience.uuid}
                                                value={audience.uuid}
                                            >
                                                {audience.name}
                                            </SelectItem>
                                        ))}
                                    </SelectGroup>
                                </SelectContent>
                            </Select>
                            <FieldError>{form.errors.audience}</FieldError>
                        </Field>
                        <Field data-invalid={Boolean(form.errors.segment)}>
                            <FieldLabel htmlFor="segment">Segment</FieldLabel>
                            <Select
                                value={form.data.segment ?? NONE}
                                disabled={
                                    !canManage ||
                                    !selectedAudience ||
                                    selectedAudience.segments.length === 0
                                }
                                onValueChange={(value) =>
                                    form.setData(
                                        'segment',
                                        value === NONE ? null : value,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="segment"
                                    data-test="email-segment"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectGroup>
                                        <SelectItem value={NONE}>
                                            Whole audience
                                        </SelectItem>
                                        {(selectedAudience?.segments ?? []).map(
                                            (segment) => (
                                                <SelectItem
                                                    key={segment.uuid}
                                                    value={segment.uuid}
                                                >
                                                    {segment.name}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectGroup>
                                </SelectContent>
                            </Select>
                            <FieldDescription>
                                Narrows the audience to a saved segment.
                            </FieldDescription>
                            <FieldError>{form.errors.segment}</FieldError>
                        </Field>
                    </FieldGroup>
                    {selectedAudience ? (
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="email-recipient-count"
                        >
                            <span className="font-medium text-foreground">
                                {recipientCount}
                            </span>{' '}
                            subscribed{' '}
                            {recipientCount === 1 ? 'person' : 'people'} in{' '}
                            {selectedSegment?.name ?? selectedAudience.name}.
                        </p>
                    ) : null}
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={saveSection}
                        >
                            {form.processing && (
                                <Spinner data-icon="inline-start" />
                            )}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={openSection === 'subject'}
                onOpenChange={(open) => changeSection('subject', open)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Subject</DialogTitle>
                        <DialogDescription>
                            How the campaign appears in the inbox.
                        </DialogDescription>
                    </DialogHeader>
                    <FieldGroup>
                        <Field data-invalid={Boolean(form.errors.subject)}>
                            <FieldLabel htmlFor="subject">Subject</FieldLabel>
                            <Input
                                id="subject"
                                data-test="email-subject"
                                disabled={!canManage}
                                value={form.data.subject}
                                onChange={(event) =>
                                    form.setData('subject', event.target.value)
                                }
                                placeholder="What's new this month"
                                aria-invalid={Boolean(form.errors.subject)}
                            />
                            <FieldError>{form.errors.subject}</FieldError>
                        </Field>
                        <Field data-invalid={Boolean(form.errors.preheader)}>
                            <FieldLabel htmlFor="preheader">
                                Preheader
                            </FieldLabel>
                            <Input
                                id="preheader"
                                disabled={!canManage}
                                value={form.data.preheader}
                                onChange={(event) =>
                                    form.setData(
                                        'preheader',
                                        event.target.value,
                                    )
                                }
                                placeholder="A quick look at this month's updates"
                                aria-invalid={Boolean(form.errors.preheader)}
                            />
                            <FieldDescription>
                                The preview line shown after the subject.
                            </FieldDescription>
                            <FieldError>{form.errors.preheader}</FieldError>
                        </Field>
                    </FieldGroup>
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={saveSection}
                        >
                            {form.processing && (
                                <Spinner data-icon="inline-start" />
                            )}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={openSection === 'settings'}
                onOpenChange={(open) => changeSection('settings', open)}
            >
                <DialogContent className="max-h-[min(40rem,calc(100vh-4rem))] w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Additional settings</DialogTitle>
                        <DialogDescription>
                            Plain text, tracking, and attachments.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-col gap-6">
                        {email.editor !== 'plain_text' ? (
                            <Field
                                data-invalid={Boolean(form.errors.plain_text)}
                            >
                                <FieldLabel htmlFor="plain_text">
                                    Plain text version
                                </FieldLabel>
                                <Textarea
                                    id="plain_text"
                                    className="field-sizing-fixed h-64 resize-y font-mono text-xs"
                                    disabled={!canManage}
                                    value={form.data.plain_text}
                                    placeholder={
                                        "Hello {{ name }},\n\nRead this month's update…"
                                    }
                                    aria-invalid={Boolean(
                                        form.errors.plain_text,
                                    )}
                                    onChange={(event) =>
                                        form.setData(
                                            'plain_text',
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldDescription>
                                    Used by inboxes that prefer text-only mail.
                                    Leave blank to generate it from the HTML.
                                </FieldDescription>
                                <FieldError>
                                    {form.errors.plain_text}
                                </FieldError>
                            </Field>
                        ) : null}

                        <FieldGroup>
                            <Field
                                data-invalid={Boolean(form.errors.query_string)}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <FieldLabel htmlFor="query_string">
                                        Query string
                                    </FieldLabel>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={
                                            !canManage ||
                                            form.isDirty ||
                                            linkCheck.processing
                                        }
                                        data-test="check-email-links"
                                        onClick={runLinkCheck}
                                    >
                                        {linkCheck.processing ? (
                                            <Spinner data-icon="inline-start" />
                                        ) : (
                                            <HugeiconsIcon
                                                icon={Link01Icon}
                                                data-icon="inline-start"
                                            />
                                        )}
                                        Check links
                                    </Button>
                                </div>
                                <Input
                                    id="query_string"
                                    disabled={!canManage}
                                    value={form.data.query_string}
                                    placeholder="utm_source=newsletter&utm_campaign=launch"
                                    aria-invalid={Boolean(
                                        form.errors.query_string,
                                    )}
                                    onChange={(event) =>
                                        form.setData(
                                            'query_string',
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldDescription>
                                    Appended to every HTTP or HTTPS link. A
                                    leading ? is optional.
                                </FieldDescription>
                                <FieldError>
                                    {form.errors.query_string}
                                </FieldError>
                            </Field>

                            {form.isDirty ? (
                                <p className="text-xs text-muted-foreground">
                                    Save changes before checking links.
                                </p>
                            ) : null}

                            {linkCheckResult && !form.isDirty ? (
                                <Callout
                                    variant={
                                        linkCheckResult.broken.length > 0
                                            ? 'danger'
                                            : 'success'
                                    }
                                    icon={
                                        linkCheckResult.broken.length > 0
                                            ? Alert01Icon
                                            : CheckmarkCircle02Icon
                                    }
                                    role={
                                        linkCheckResult.broken.length > 0
                                            ? 'alert'
                                            : undefined
                                    }
                                >
                                    <CalloutContent>
                                        <CalloutHeading>
                                            {linkCheckResult.broken.length > 0
                                                ? `${linkCheckResult.broken.length} broken or unreachable link${linkCheckResult.broken.length === 1 ? '' : 's'}`
                                                : `${linkCheckResult.checked} link${linkCheckResult.checked === 1 ? '' : 's'} checked`}
                                        </CalloutHeading>
                                        <CalloutText>
                                            {linkCheckResult.broken.length >
                                            0 ? (
                                                <ul className="flex flex-col gap-1">
                                                    {linkCheckResult.broken.map(
                                                        (result) => (
                                                            <li
                                                                key={result.url}
                                                                className="break-all"
                                                            >
                                                                {result.url} —{' '}
                                                                {result.reason}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            ) : (
                                                'No broken links were found.'
                                            )}
                                        </CalloutText>
                                    </CalloutContent>
                                </Callout>
                            ) : null}

                            <Field
                                orientation="horizontal"
                                data-disabled={!canManage}
                            >
                                <FieldContent>
                                    <FieldLabel htmlFor="track_clicks">
                                        Track clicks
                                    </FieldLabel>
                                    <FieldDescription>
                                        Route links through signed campaign
                                        redirects.
                                    </FieldDescription>
                                </FieldContent>
                                <Switch
                                    id="track_clicks"
                                    checked={form.data.track_clicks}
                                    disabled={!canManage}
                                    onCheckedChange={(checked) =>
                                        form.setData('track_clicks', checked)
                                    }
                                />
                            </Field>
                            <Field
                                orientation="horizontal"
                                data-disabled={!canManage}
                            >
                                <FieldContent>
                                    <FieldLabel htmlFor="track_opens">
                                        Track opens
                                    </FieldLabel>
                                    <FieldDescription>
                                        Add a private one-pixel open signal to
                                        each delivery.
                                    </FieldDescription>
                                </FieldContent>
                                <Switch
                                    id="track_opens"
                                    checked={form.data.track_opens}
                                    disabled={!canManage}
                                    onCheckedChange={(checked) =>
                                        form.setData('track_opens', checked)
                                    }
                                />
                            </Field>
                        </FieldGroup>

                        <div className="flex flex-col gap-4">
                            <div>
                                <p className="font-medium">Attachments</p>
                                <p className="text-sm text-muted-foreground">
                                    Add up to 10 JPEG, JPG, GIF, PNG, PDF, or
                                    ZIP files. Each file may be up to 10 MB, and
                                    together they may add up to{' '}
                                    {attachmentLimitMegabytes} MB.
                                </p>
                            </div>
                            {email.attachments.length > 0 ? (
                                <ul className="flex flex-col gap-2">
                                    {email.attachments.map((attachment) => (
                                        <li
                                            key={attachment.uuid}
                                            className="flex items-center gap-3 rounded-lg border p-3"
                                        >
                                            <HugeiconsIcon
                                                icon={Attachment01Icon}
                                                className="size-5 shrink-0 text-muted-foreground"
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">
                                                    {attachment.name}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {attachment.size_label}
                                                </p>
                                            </div>
                                            {canManage ? (
                                                <Button
                                                    type="button"
                                                    size="icon-sm"
                                                    variant="ghost"
                                                    aria-label={`Remove ${attachment.name}`}
                                                    onClick={() =>
                                                        removeAttachment(
                                                            attachment.uuid,
                                                        )
                                                    }
                                                >
                                                    <HugeiconsIcon
                                                        icon={Delete02Icon}
                                                    />
                                                </Button>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                            {canManage && email.attachments.length < 10 ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="self-start"
                                    disabled={uploadingAttachments}
                                    onClick={() =>
                                        fileInputRef.current?.click()
                                    }
                                >
                                    {uploadingAttachments ? (
                                        <Spinner data-icon="inline-start" />
                                    ) : (
                                        <HugeiconsIcon
                                            icon={Upload01Icon}
                                            data-icon="inline-start"
                                        />
                                    )}
                                    Add attachments
                                </Button>
                            ) : null}
                            <FieldError>{form.errors.attachments}</FieldError>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={saveSection}
                        >
                            {form.processing && (
                                <Spinner data-icon="inline-start" />
                            )}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {canManage && (
                <>
                    <input
                        ref={fileInputRef}
                        type="file"
                        accept={ATTACHMENT_ACCEPT}
                        multiple
                        className="sr-only"
                        data-test="email-attachment-input"
                        onChange={(event) => {
                            if (event.target.files) {
                                uploadAttachments(event.target.files);
                            }
                        }}
                    />

                    {templateBody && (
                        <SaveEmailAsTemplateDialog
                            teamSlug={currentTeam.slug}
                            emailType="campaign"
                            emailUuid={email.uuid}
                            defaultName={form.data.name}
                            subject={templateBody.subject}
                            preheader={templateBody.preheader}
                            html={templateBody.html}
                            source={templateBody.source}
                            design={templateBody.design}
                            open
                            onOpenChange={(open) =>
                                setTemplateBody(open ? templateBody : null)
                            }
                        />
                    )}

                    <DeleteEmailModal
                        teamSlug={currentTeam.slug}
                        email={email}
                        open={deleteOpen}
                        onOpenChange={setDeleteOpen}
                    />
                </>
            )}
        </>
    );
}
