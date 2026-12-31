import type {
    Paginated,
    SubscriberLanguage,
    SubscriberLanguageOption,
    Tag,
} from './audiences';

export type CompanyOption = {
    uuid: string;
    name: string;
};

export type ContactImportStatus =
    'draft' | 'pending' | 'processing' | 'completed' | 'failed' | 'cancelled';

export type ContactImportIssue =
    | 'typo'
    | 'disposable'
    | 'undeliverable'
    | 'role_address'
    | 'duplicate_in_file'
    | 'suppressed';

export type ContactImportIssueAction = 'fix' | 'import' | 'skip';

export type ContactImportIssueOption = {
    value: ContactImportIssue;
    label: string;
    actions: ContactImportIssueAction[];
};

export type ContactImportReviewFlag = {
    row: number;
    email: string;
    issue: ContactImportIssue;
    action: 'fixed' | 'imported' | 'skipped';
    detail: string | null;
};

export type ContactImport = {
    uuid: string;
    file_name: string;
    status: ContactImportStatus;
    status_label: string;
    audience: { uuid: string; name: string } | null;
    uploaded_by: string | null;
    total_rows: number;
    processed_rows: number;
    imported_contacts: number;
    updated_contacts: number;
    imported_subscribers: number;
    duplicate_rows: number;
    skipped_unsubscribed: number;
    flagged_rows: number;
    skipped_rows: number;
    review_counts: Partial<Record<ContactImportIssue, number>>;
    review_options: Partial<
        Record<ContactImportIssue, ContactImportIssueAction>
    >;
    failed_rows: number;
    error_count: number;
    failure_message: string | null;
    merge_strategy: 'skip' | 'fill_blanks';
    tag_names: string[];
    language: SubscriberLanguage | null;
    resubscribe_unsubscribed: boolean;
    created_at: string | null;
    started_at: string | null;
    updated_at: string | null;
    completed_at: string | null;
};

export type ContactImportRowError = {
    row: number | null;
    email: string | null;
    message: string;
};

export type ContactImportMapping = {
    delimiter: string;
    delimiters: { value: string; label: string }[];
    headers: string[];
    sampleRows: string[][];
    columnMap: (string | null)[];
    fields: { value: string; label: string }[];
    tags: Tag[];
    languages: SubscriberLanguageOption[];
};

export type ContactSummary = {
    uuid: string;
    avatar: string;
    email: string;
    first_name: string | null;
    last_name: string | null;
    company_assignment_mode: 'automatic' | 'manual';
    company: CompanyOption | null;
    tags: Tag[];
    audiences_count: number;
    created_at: string | null;
};

export type ContactMembership = {
    uuid: string;
    audience: CompanyOption;
    status: 'subscribed' | 'unsubscribed';
    source: 'manual' | 'form' | 'api';
    language: SubscriberLanguage | null;
    language_name: string | null;
    can_manage: boolean;
    subscribed_at: string | null;
    pending_confirmation: boolean;
    source_form: CompanyOption | null;
    unsubscribed_at: string | null;
    consent_text: string | null;
    consented_at: string | null;
    consent_ip: string | null;
    attributes: ContactAttribute[];
    segments: CompanyOption[];
};

export type ContactAttribute = {
    uuid: string;
    name: string;
    key: string;
    type: string;
    required: boolean;
    value: string | number | null;
};

export type ContactDelivery = {
    uuid: string;
    campaign: {
        uuid: string | null;
        name: string;
    };
    audience: CompanyOption | null;
    status: string;
    opens: number;
    clicks: number;
    sent_at: string | null;
};

export type ContactActivity = {
    audiences: number;
    subscribed: number;
    received: number;
    opened: number;
    clicked: number;
};

export type ContactAutomation = {
    uuid: string;
    name: string;
    automation_uuid: string | null;
    status: string;
    started_at: string | null;
    completed_at: string | null;
    audience: CompanyOption | null;
};

export type Contact = ContactSummary & {
    company_assignment_mode: 'automatic' | 'manual';
    memberships: ContactMembership[];
    deliveries: ContactDelivery[];
};

export type ContactLookupMembership = {
    audience: CompanyOption;
    status: 'subscribed' | 'unsubscribed';
};

export type ContactLookupContact = {
    uuid: string;
    avatar: string;
    email: string;
    first_name: string | null;
    last_name: string | null;
    company: CompanyOption | null;
    tags: Tag[];
    memberships: ContactLookupMembership[];
};

export type ContactLookupResponse = {
    contact: ContactLookupContact | null;
};

export type ContactIndexFilters = {
    search: string;
    company: string;
    audience: string;
    tag: string;
    language: SubscriberLanguage | '';
    sort: 'newest' | 'oldest' | 'name';
};

export type ContactIndexProps = {
    contacts: Paginated<ContactSummary>;
    /**
     * An optional prop, undefined until the page asks for it: a workspace can
     * have thousands of companies and most visits never open the list.
     */
    companies?: CompanyOption[];
    /** The company the list is filtered by, so its chip has a name to show. */
    selectedCompany: CompanyOption | null;
    audiences: CompanyOption[];
    addableAudiences: CompanyOption[];
    canAddToAudiences: boolean;
    tags: Tag[];
    languages: SubscriberLanguageOption[];
    filters: ContactIndexFilters;
    canManage: boolean;
};
