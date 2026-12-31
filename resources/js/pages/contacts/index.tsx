import {
    ArrowDown01Icon,
    Building06Icon,
    Delete02Icon,
    Tag01Icon,
    TranslateIcon,
    UserGroupIcon,
    UserIcon,
} from '@hugeicons/core-free-icons';
import { HugeiconsIcon } from '@hugeicons/react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ActiveFilters } from '@/components/active-filters';
import { BulkSubscriberTagsDialog } from '@/components/bulk-subscriber-tags-dialog';
import { ContactDialog } from '@/components/contact-dialog';
import { ContactHoverCard } from '@/components/contact-hover-card';
import { ContactImportMenu } from '@/components/contact-import-menu';
import { FilterMenu } from '@/components/filter-menu';
import { ListSearch } from '@/components/list-search';
import { Paginator } from '@/components/paginator';
import { SelectionActionBar } from '@/components/selection-action-bar';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { useListFilters } from '@/hooks/use-list-filters';
import { formatRelativeTime } from '@/lib/format';
import { tagBadgeVariant } from '@/lib/tags';
import { show as showCompany } from '@/routes/companies';
import {
    bulkDestroy,
    bulkTags,
    bulkUnsubscribe,
    index,
    show,
} from '@/routes/contacts';
import { show as showContactExport } from '@/routes/contacts/exports';
import type { ContactIndexProps, ContactSummary } from '@/types/contacts';

/**
 * What a search, filter, sort or page change can alter. Those visits ask for
 * these props alone, so the server skips the company, audience and tag lists.
 */
const LIST_PROPS = ['contacts', 'filters', 'selectedCompany'];

/** The company filter choices that are not a single company. */
const COMPANY_FILTER_OPTIONS = [
    { value: 'assigned', label: 'Assigned to a company' },
    { value: 'unassigned', label: 'No company' },
];

const SORT_LABELS = {
    newest: 'Newest',
    oldest: 'Oldest',
    name: 'Name',
} as const;

export default function ContactsIndex({
    contacts,
    companies,
    selectedCompany,
    audiences,
    addableAudiences,
    canAddToAudiences,
    tags,
    languages,
    filters,
    canManage,
}: ContactIndexProps) {
    const { currentTeam } = usePage().props;
    const companiesRequested = useRef(false);
    const [createOpen, setCreateOpen] = useState(false);
    const [selected, setSelected] = useState<Set<string>>(new Set());
    const [confirmDeleteOpen, setConfirmDeleteOpen] = useState(false);
    const [bulkTagsOpen, setBulkTagsOpen] = useState(false);

    // A search, filter or sort change (from any control, Esc or history)
    // drops the selection, so a bulk action never reaches hidden contacts.
    const filterKey = JSON.stringify(filters);
    const [selectionFilterKey, setSelectionFilterKey] = useState(filterKey);

    if (selectionFilterKey !== filterKey) {
        setSelectionFilterKey(filterKey);
        setSelected(new Set());
    }

    const { visit, clear, clearAll, hasActiveFilters, searchKey } =
        useListFilters({
            url: currentTeam ? index.url(currentTeam.slug) : '',
            filters,
            empty: {
                search: '',
                company: '',
                audience: '',
                tag: '',
                language: '',
            },
            searchField: 'search',
            only: LIST_PROPS,
        });

    if (!currentTeam) {
        return null;
    }

    const pageIds = contacts.data.map((contact) => contact.uuid);
    const allSelected =
        pageIds.length > 0 && pageIds.every((id) => selected.has(id));
    const someSelected = pageIds.some((id) => selected.has(id));

    /**
     * A bulk action fails validation when a selected contact was deleted
     * meanwhile. Drop those ids so the next try acts on the rest.
     */
    const dropMissingSelection = (
        ids: string[],
        errors: Record<string, string>,
    ): void => {
        const missing = new Set(
            Object.keys(errors)
                .filter((key) => key.startsWith('ids.'))
                .map((key) => ids[Number(key.slice(4))]),
        );

        setSelected(new Set(ids.filter((id) => !missing.has(id))));
        toast.add({
            type: 'error',
            title: 'Nothing was changed.',
            description:
                missing.size > 0
                    ? 'Some selected contacts no longer exist and were removed from the selection. Try again.'
                    : Object.values(errors)[0],
        });
    };

    const toggleSelected = (ids: string[], checked: boolean): void => {
        const next = new Set(selected);

        ids.forEach((id) => (checked ? next.add(id) : next.delete(id)));
        setSelected(next);
    };

    /**
     * Fetches the company list the first time the filter menu opens. The
     * request is async so it cannot cancel a search or filter visit that is
     * still on its way, and that visit cannot cancel it.
     */
    const loadCompanies = (): void => {
        if (companies !== undefined || companiesRequested.current) {
            return;
        }

        companiesRequested.current = true;
        router.reload({
            only: ['companies'],
            async: true,
            onFinish: () => {
                companiesRequested.current = false;
            },
        });
    };

    // Until the list arrives, the menu still offers the company in use.
    const listedCompanies =
        companies ?? (selectedCompany ? [selectedCompany] : []);
    const companyOptions = [
        ...COMPANY_FILTER_OPTIONS,
        ...listedCompanies.map((company) => ({
            value: company.uuid,
            label: company.name,
        })),
    ];

    return (
        <>
            <Head title="Contacts" />
            <div className="flex flex-1 flex-col gap-6">
                <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
                    <div className="flex flex-col gap-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Contacts
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            People are shared across audiences, tags, and
                            companies.
                        </p>
                    </div>
                    {canManage ? (
                        <div className="flex flex-wrap items-center gap-2">
                            <ContactImportMenu
                                teamSlug={currentTeam.slug}
                                exportCsvUrl={showContactExport.url(
                                    [currentTeam.slug, 'csv'],
                                    { query: filters },
                                )}
                                exportXlsUrl={showContactExport.url(
                                    [currentTeam.slug, 'xls'],
                                    { query: filters },
                                )}
                            />
                            <ContactDialog
                                teamSlug={currentTeam.slug}
                                companies={companies}
                                tags={tags}
                                audiences={addableAudiences}
                                lacksAudienceAccess={!canAddToAudiences}
                                open={createOpen}
                                onOpenChange={setCreateOpen}
                            />
                        </div>
                    ) : null}
                </div>

                <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <FilterMenu
                        onOpenChange={(open) => {
                            if (open) {
                                loadCompanies();
                            }
                        }}
                        fields={[
                            {
                                key: 'company',
                                icon: Building06Icon,
                                label: 'Company',
                                value: filters.company,
                                allLabel: 'All companies',
                                options: companyOptions,
                                loading: companies === undefined,
                                onValueChange: (company) => visit({ company }),
                            },
                            {
                                key: 'audience',
                                icon: UserGroupIcon,
                                label: 'Audience',
                                value: filters.audience,
                                allLabel: 'All audiences',
                                options: audiences.map((audience) => ({
                                    value: audience.uuid,
                                    label: audience.name,
                                })),
                                onValueChange: (audience) =>
                                    visit({ audience }),
                            },
                            {
                                key: 'tag',
                                icon: Tag01Icon,
                                label: 'Tag',
                                value: filters.tag,
                                allLabel: 'All tags',
                                options: tags.map((tag) => ({
                                    value: tag.uuid,
                                    label: tag.name,
                                })),
                                onValueChange: (tag) => visit({ tag }),
                            },
                            {
                                key: 'language',
                                icon: TranslateIcon,
                                label: 'Language',
                                value: filters.language,
                                allLabel: 'All languages',
                                options: languages,
                                onValueChange: (language) =>
                                    visit({
                                        language:
                                            language as ContactIndexProps['filters']['language'],
                                    }),
                            },
                        ]}
                    />
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <ListSearch
                            key={searchKey}
                            value={filters.search}
                            onSearch={(search) => visit({ search })}
                            placeholder="Search contacts"
                            className="sm:min-w-64"
                        />
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                render={<Button variant="outline" />}
                            >
                                <HugeiconsIcon
                                    icon={ArrowDown01Icon}
                                    data-icon="inline-start"
                                />
                                {SORT_LABELS[filters.sort]}
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuRadioGroup
                                    value={filters.sort}
                                    onValueChange={(sort) =>
                                        visit({
                                            sort: sort as keyof typeof SORT_LABELS,
                                        })
                                    }
                                >
                                    <DropdownMenuLabel>
                                        Sort by
                                    </DropdownMenuLabel>
                                    {Object.entries(SORT_LABELS).map(
                                        ([value, label]) => (
                                            <DropdownMenuRadioItem
                                                key={value}
                                                value={value}
                                            >
                                                {label}
                                            </DropdownMenuRadioItem>
                                        ),
                                    )}
                                </DropdownMenuRadioGroup>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                </div>

                <ActiveFilters
                    filters={[
                        ...(filters.search
                            ? [
                                  {
                                      key: 'search',
                                      field: 'Search',
                                      value: filters.search,
                                      onClear: () => clear({ search: '' }),
                                  },
                              ]
                            : []),
                        ...(filters.company
                            ? [
                                  {
                                      key: 'company',
                                      field: 'Company',
                                      value:
                                          COMPANY_FILTER_OPTIONS.find(
                                              (option) =>
                                                  option.value ===
                                                  filters.company,
                                          )?.label ??
                                          selectedCompany?.name ??
                                          filters.company,
                                      onClear: () => clear({ company: '' }),
                                  },
                              ]
                            : []),
                        ...(filters.audience
                            ? [
                                  {
                                      key: 'audience',
                                      field: 'Audience',
                                      value:
                                          audiences.find(
                                              (audience) =>
                                                  audience.uuid ===
                                                  filters.audience,
                                          )?.name ?? filters.audience,
                                      onClear: () => clear({ audience: '' }),
                                  },
                              ]
                            : []),
                        ...(filters.tag
                            ? [
                                  {
                                      key: 'tag',
                                      field: 'Tag',
                                      value:
                                          tags.find(
                                              (tag) => tag.uuid === filters.tag,
                                          )?.name ?? filters.tag,
                                      onClear: () => clear({ tag: '' }),
                                  },
                              ]
                            : []),
                        ...(filters.language
                            ? [
                                  {
                                      key: 'language',
                                      field: 'Language',
                                      value:
                                          languages.find(
                                              (language) =>
                                                  language.value ===
                                                  filters.language,
                                          )?.label ?? filters.language,
                                      onClear: () => clear({ language: '' }),
                                  },
                              ]
                            : []),
                    ]}
                    onClearAll={clearAll}
                />

                {contacts.data.length === 0 ? (
                    <Empty>
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <HugeiconsIcon icon={UserIcon} />
                            </EmptyMedia>
                            <EmptyTitle>
                                {hasActiveFilters
                                    ? 'No matching contacts'
                                    : 'No contacts yet'}
                            </EmptyTitle>
                            <EmptyDescription>
                                {hasActiveFilters
                                    ? 'Try another search or filter.'
                                    : 'Add a person directly, or they will be created when they join an audience.'}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <>
                        <Table
                            className="table-fixed"
                            footer={
                                <Paginator
                                    paginator={contacts}
                                    showSummary
                                    only={LIST_PROPS}
                                />
                            }
                        >
                            <TableHeader>
                                <TableRow>
                                    {canManage && (
                                        <TableHead className="w-10">
                                            <Checkbox
                                                aria-label="Select all"
                                                data-test="contact-select-all"
                                                checked={allSelected}
                                                indeterminate={
                                                    someSelected && !allSelected
                                                }
                                                onCheckedChange={(checked) =>
                                                    toggleSelected(
                                                        pageIds,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                        </TableHead>
                                    )}
                                    <TableHead className="w-80">
                                        Contact
                                    </TableHead>
                                    <TableHead>Company</TableHead>
                                    <TableHead>Tags</TableHead>
                                    <TableHead className="w-28">
                                        Audiences
                                    </TableHead>
                                    <TableHead className="w-28">
                                        Created
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {contacts.data.map((contact) => (
                                    <ContactRow
                                        key={contact.uuid}
                                        contact={contact}
                                        teamSlug={currentTeam.slug}
                                        companies={companies}
                                        tags={tags}
                                        canManage={canManage}
                                        isSelected={selected.has(contact.uuid)}
                                        onSelectedChange={(checked) =>
                                            toggleSelected(
                                                [contact.uuid],
                                                checked,
                                            )
                                        }
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </>
                )}
                {canManage && (
                    <>
                        <SelectionActionBar
                            count={selected.size}
                            noun={['contact', 'contacts']}
                            onClear={() => setSelected(new Set())}
                        >
                            {canAddToAudiences ? (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        const ids = [...selected];

                                        router.patch(
                                            bulkUnsubscribe.url(
                                                currentTeam.slug,
                                            ),
                                            { ids },
                                            {
                                                preserveScroll: true,
                                                onSuccess: () =>
                                                    setSelected(new Set()),
                                                onError: (errors) =>
                                                    dropMissingSelection(
                                                        ids,
                                                        errors,
                                                    ),
                                            },
                                        );
                                    }}
                                >
                                    Unsubscribe
                                </Button>
                            ) : null}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setBulkTagsOpen(true)}
                                data-test="contact-bulk-tags"
                            >
                                Tags
                            </Button>
                            <Button
                                variant="destructive"
                                size="sm"
                                onClick={() => setConfirmDeleteOpen(true)}
                            >
                                <HugeiconsIcon
                                    icon={Delete02Icon}
                                    data-icon="inline-start"
                                />
                                Delete
                            </Button>
                        </SelectionActionBar>
                        <BulkSubscriberTagsDialog
                            url={bulkTags.url(currentTeam.slug)}
                            ids={[...selected]}
                            noun={['contact', 'contacts']}
                            tags={tags}
                            open={bulkTagsOpen}
                            onOpenChange={setBulkTagsOpen}
                            onSuccess={() => setSelected(new Set())}
                        />
                        <AlertDialog
                            open={confirmDeleteOpen}
                            onOpenChange={setConfirmDeleteOpen}
                        >
                            <AlertDialogContent>
                                <AlertDialogHeader>
                                    <AlertDialogTitle>
                                        Delete {selected.size}{' '}
                                        {selected.size === 1
                                            ? 'contact'
                                            : 'contacts'}
                                        ?
                                    </AlertDialogTitle>
                                    <AlertDialogDescription>
                                        They are removed from every audience
                                        they belong to. This cannot be undone.
                                        Anyone who unsubscribed stays
                                        unsubscribed if added back.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <AlertDialogFooter>
                                    <AlertDialogCancel>
                                        Cancel
                                    </AlertDialogCancel>
                                    <AlertDialogAction
                                        variant="destructive"
                                        onClick={() => {
                                            const ids = [...selected];

                                            router.delete(
                                                bulkDestroy.url(
                                                    currentTeam.slug,
                                                ),
                                                {
                                                    data: { ids },
                                                    preserveScroll: true,
                                                    onSuccess: () =>
                                                        setSelected(new Set()),
                                                    onError: (errors) =>
                                                        dropMissingSelection(
                                                            ids,
                                                            errors,
                                                        ),
                                                    onFinish: () =>
                                                        setConfirmDeleteOpen(
                                                            false,
                                                        ),
                                                },
                                            );
                                        }}
                                    >
                                        Delete
                                    </AlertDialogAction>
                                </AlertDialogFooter>
                            </AlertDialogContent>
                        </AlertDialog>
                    </>
                )}
            </div>
        </>
    );
}

function ContactRow({
    contact,
    teamSlug,
    companies,
    tags,
    canManage,
    isSelected,
    onSelectedChange,
}: {
    contact: ContactSummary;
    teamSlug: string;
    companies: ContactIndexProps['companies'];
    tags: ContactIndexProps['tags'];
    canManage: boolean;
    isSelected: boolean;
    onSelectedChange: (checked: boolean) => void;
}) {
    const [hoverOpen, setHoverOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [editGeneration, setEditGeneration] = useState(0);
    const href = show.url([teamSlug, contact.uuid]);

    const openEdit = (): void => {
        setHoverOpen(false);
        setTimeout(() => {
            setEditGeneration((count) => count + 1);
            setEditOpen(true);
        }, 0);
    };

    return (
        <TableRow data-test="contact-row">
            {canManage && (
                <TableCell>
                    <Checkbox
                        aria-label={`Select ${contact.email}`}
                        data-test="contact-row-select"
                        checked={isSelected}
                        onCheckedChange={(checked) =>
                            onSelectedChange(checked === true)
                        }
                    />
                </TableCell>
            )}
            <TableCell className="max-w-80">
                <ContactHoverCard
                    contact={contact}
                    href={href}
                    canManage={canManage}
                    onEdit={canManage ? openEdit : undefined}
                    open={hoverOpen}
                    onOpenChange={(next) => {
                        if (editOpen) {
                            setHoverOpen(false);

                            return;
                        }

                        setHoverOpen(next);
                    }}
                />
                {canManage && (
                    <ContactDialog
                        key={editGeneration}
                        teamSlug={teamSlug}
                        companies={companies}
                        tags={tags}
                        contact={contact}
                        open={editOpen}
                        onOpenChange={setEditOpen}
                    />
                )}
            </TableCell>
            <TableCell>
                {contact.company ? (
                    <Link
                        href={showCompany.url([teamSlug, contact.company.uuid])}
                        className="underline-offset-4 hover:underline"
                    >
                        {contact.company.name}
                    </Link>
                ) : (
                    <span className="text-muted-foreground">—</span>
                )}
            </TableCell>
            <TableCell>
                <div className="flex flex-wrap gap-1">
                    {contact.tags.slice(0, 3).map((tag) => (
                        <Badge
                            key={tag.uuid}
                            variant={tagBadgeVariant(tag.color)}
                        >
                            {tag.name}
                        </Badge>
                    ))}
                    {contact.tags.length > 3 ? (
                        <Badge variant="outline">
                            +{contact.tags.length - 3}
                        </Badge>
                    ) : null}
                </div>
            </TableCell>
            <TableCell>{contact.audiences_count}</TableCell>
            <TableCell className="text-muted-foreground">
                {contact.created_at
                    ? formatRelativeTime(contact.created_at)
                    : '—'}
            </TableCell>
        </TableRow>
    );
}
