<?php

test('the contact dialog uses an email first create or reuse flow', function () {
    $dialog = file_get_contents(dirname(__DIR__, 2).'/resources/js/components/contact-dialog.tsx');

    expect($dialog)
        ->toContain('useHttp')
        ->toContain('lookup.url')
        ->toContain('Existing contacts keep their shared profile')
        ->toContain('Shared name, company, and tags will')
        ->toContain('Use another email')
        ->toContain('audience_uuids')
        ->toContain('Marketing consent confirmed');
});

test('contact and audience pages share the unified add contact dialog', function () {
    $root = dirname(__DIR__, 2).'/resources/js/pages';
    $contacts = file_get_contents($root.'/contacts/index.tsx');
    $audience = file_get_contents($root.'/audiences/show.tsx');

    expect($contacts)
        ->toContain('<ContactDialog')
        ->toContain('audiences={addableAudiences}')
        ->and($audience)
        ->toContain('<ContactDialog')
        ->toContain('defaultAudience={{')
        ->toContain('<SubscriberDialog');
});

test('the contact list fetches its company options once the filter menu or a contact dialog opens', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    $page = file_get_contents($root.'/pages/contacts/index.tsx');
    $menu = file_get_contents($root.'/components/filter-menu.tsx');
    $dialog = file_get_contents($root.'/components/contact-dialog.tsx');

    expect($page)
        ->toContain("const LIST_PROPS = ['contacts', 'filters', 'selectedCompany'];")
        ->toContain("only: ['companies'],")
        ->toContain('async: true,')
        ->toContain('loadCompanies();')
        ->toContain('loading: companies === undefined,')
        ->toContain('selectedCompany?.name ??')
        ->and($menu)
        ->toContain('<DropdownMenu onOpenChange={onOpenChange}>')
        ->toContain('{field.loading ? (')
        ->toContain('<Skeleton className="h-3.5 w-36 bg-foreground/10" />')
        ->and($dialog)
        ->toContain("router.reload({ only: ['companies'], async: true });");
});

test('the contact list previews contacts with profile and edit actions', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    $page = file_get_contents($root.'/pages/contacts/index.tsx');
    $hoverCard = file_get_contents($root.'/components/contact-hover-card.tsx');

    expect($page)->toBeString()
        ->toContain('ContactHoverCard')
        ->toContain('data-test="contact-row"')
        ->toContain('show.url([teamSlug, contact.uuid])')
        ->toContain('contact={contact}')
        ->toContain('onEdit={canManage ? openEdit : undefined}')
        ->toContain('className="table-fixed"')
        ->toContain('className="w-80"')
        ->toContain('className="max-w-80"');

    expect($hoverCard)->toBeString()
        ->toContain('data-test="contact-hover-trigger"')
        ->toContain('data-test="contact-hover-card"')
        ->toContain('data-test="contact-hover-profile"')
        ->toContain('data-test="contact-hover-edit"')
        ->toContain('render={<Link href={href} prefetch />}')
        ->toContain('>Company</dt>')
        ->toContain('>Audiences</dt>')
        ->toContain('>Created</dt>')
        ->not->toContain('Edit03Icon');
});

test('contact and audience lists link to the dedicated import pages', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    $contacts = file_get_contents($root.'/pages/contacts/index.tsx');
    $audience = file_get_contents($root.'/pages/audiences/show.tsx');
    $menu = file_get_contents($root.'/components/contact-import-menu.tsx');

    expect($contacts)
        ->toContain('ContactImportMenu')
        ->toContain('showContactExport.url')
        ->and($audience)
        ->toContain('ContactImportMenu')
        ->toContain('audienceUuid={audience.uuid}')
        ->toContain('showAudienceExport.url')
        ->and($menu)
        ->toContain('<DropdownMenuLabel>Import</DropdownMenuLabel>')
        ->toContain('<DropdownMenuLabel>Export</DropdownMenuLabel>')
        ->toContain('MoreHorizontalIcon')
        ->toContain('Xls01Icon')
        ->toContain('aria-label="Import or export contacts"')
        ->toContain('createContactImport(teamSlug')
        ->toContain('Import history');
});

test('managers can open a custom attributes editor from a contact membership', function () {
    $root = dirname(__DIR__, 2).'/resources/js';
    $page = file_get_contents($root.'/pages/contacts/show.tsx');
    $dialog = file_get_contents($root.'/components/subscriber-attributes-dialog.tsx');

    expect($page)
        ->toContain('data-test="edit-membership-attributes"')
        ->toContain('<SubscriberAttributesDialog')
        ->toContain('membership.can_manage && membership.attributes.length > 0');
    expect($dialog)
        ->toContain('updateSubscriberAttributes.url(routeArgs)')
        ->toContain('placeholder={');
});
