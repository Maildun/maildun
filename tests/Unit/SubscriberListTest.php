<?php

use Illuminate\Support\Str;

test('subscriber list supports selecting every row', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');

    expect($source)->toBeString()
        ->toContain('aria-label="Select all"')
        ->toContain('data-test="subscriber-select-all"')
        ->toContain('data-test="subscriber-row-select"')
        ->toContain('data-test="subscriber-row"')
        ->toContain('SubscriberStatsChart')
        ->toContain("testId: 'subscriber-status-filter'")
        ->toContain('icon: StatusIcon')
        ->not->toContain('SubscriberStatusTabs')
        ->toContain('SubscriberHoverCard')
        ->toContain('href={showSubscriber.url([...routeArgs, subscriber.uuid])}')
        ->toContain('onEdit={canManage ? openEdit : undefined}')
        ->toContain('View profile')
        ->toContain('className="table-fixed"')
        ->toContain('<TableHead className="min-w-0 lg:w-64">Contact</TableHead>')
        ->toContain('<TableHead className="hidden w-28 lg:table-cell">')
        ->toContain('className="max-w-0"')
        ->toContain('hidden min-w-0 lg:table-cell')
        ->toContain('hidden max-w-0 lg:table-cell')
        ->toContain('hidden w-28 sm:table-cell')
        ->toContain('hidden sm:table-cell')
        ->not->toContain('<CardTitle>Subscribers</CardTitle>')
        ->not->toContain('<CardTitle>Segments</CardTitle>')
        ->not->toContain('<CardTitle>Subscribe forms</CardTitle>')
        ->toContain('data-test="segment-row"')
        ->toContain('data-test="subscribe-form-row"')
        ->toContain('data-test="segment-name-link"')
        ->toContain('data-test="subscribe-form-name-link"')
        ->toContain('Edit Rule')
        ->toContain('onDelete={setSegmentToDelete}')
        ->toContain('setLifecycleOpen(false)')
        ->toContain('setConsentConfirmed(false)')
        ->toMatch('/footer=\{\s*<Paginator\s+paginator=\{pagination\}\s+showSummary\s+only=\{SUBSCRIBER_LIST_PROPS\}\s*\/>\s*\}/');
});

test('bulk deleting subscribers asks for confirmation first', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');
    $selectionBar = Str::between($source, '<SelectionActionBar', '</SelectionActionBar>');
    $confirmDialog = Str::between($source, 'open={confirmBulkDeleteOpen}', '</AlertDialog>');

    expect($selectionBar)
        ->toContain('setConfirmBulkDeleteOpen(true)')
        ->not->toContain('bulkDestroy.url(');
    expect($confirmDialog)
        ->toContain('<AlertDialogAction')
        ->toContain('bulkDestroy.url(routeArgs)')
        ->toContain('cannot be undone.');
});

test('the subscriber selection only keeps rows that are still on screen', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');

    expect($source)
        ->toContain('if (selectionRows !== subscribers.data) {')
        ->toContain('new Set([...current].filter((id) => visibleIds.has(id)))');
});

test('bulk language offers no language to clear it', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');

    expect($source)
        ->toContain('data-test="bulk-language-clear"')
        ->toContain('setBulkLanguage(null)');
});

test('failed bulk subscriber actions tell the manager why', function () {
    $page = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');
    $tagsDialog = file_get_contents(dirname(__DIR__, 2).'/resources/js/components/bulk-subscriber-tags-dialog.tsx');

    expect($page)
        ->toContain("'Subscribers not unsubscribed.'")
        ->toContain("'Language not changed.'")
        ->toContain("'Subscribers not deleted.'");
    expect($tagsDialog)->toContain('data-test="bulk-tags-ids-error"');
});

test('subscriber stats chart uses the primary color', function () {
    $source = file_get_contents(
        dirname(__DIR__, 2).'/resources/js/components/subscriber-stats-chart.tsx',
    );

    expect($source)->toBeString()
        ->toContain("color: 'var(--primary)'")
        ->toContain("color: 'var(--muted-foreground)'")
        ->toContain("label: 'Previous'")
        ->not->toContain('Previous period')
        ->not->toContain('var(--chart-1)')
        ->not->toContain('var(--chart-2)');
});

test('subscriber stats chart active metric uses the same border as the divider', function () {
    $source = file_get_contents(
        dirname(__DIR__, 2).'/resources/js/components/subscriber-stats-chart.tsx',
    );

    expect($source)->toBeString()
        ->toContain('SlidingUnderlineList')
        ->toContain('slidingUnderlineInactiveClassName')
        ->not->toContain('after:h-0.5')
        ->not->toContain('CardHeader className="flex flex-col items-stretch border-b');
});

test('subscriber hover card previews the contact and offers profile and edit actions', function () {
    $source = file_get_contents(
        dirname(__DIR__, 2).'/resources/js/components/subscriber-hover-card.tsx',
    );

    expect($source)->toBeString()
        ->toContain('HoverCard')
        ->toContain('HoverCardTrigger')
        ->toContain('HoverCardContent')
        ->toContain('data-test="subscriber-hover-trigger"')
        ->toContain('data-test="subscriber-hover-card"')
        ->toContain('data-test="subscriber-hover-profile"')
        ->toContain('data-test="subscriber-hover-edit"')
        ->toContain('render={<Link href={href} prefetch />}')
        ->toContain('className="flex gap-2"')
        ->toContain('Profile')
        ->toContain('subscriber.avatar')
        ->not->toContain('Edit03Icon')
        ->toContain('truncate text-muted-foreground')
        ->toContain('flex max-w-full min-w-0')
        ->toContain('onEdit')
        ->toContain('href')
        ->toContain('>Status</dt>')
        ->toContain('>Source</dt>');
});

test('segment names link to the segment page', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');

    expect($source)->toBeString()
        ->toContain('data-test="segment-name-link"')
        ->toContain('href={showSegment([')
        ->toContain('className="font-medium underline-offset-4 hover:underline"');
});

test('subscribe form names link to the editor', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/audiences/show.tsx');

    expect($source)->toBeString()
        ->toContain('data-test="subscribe-form-name-link"')
        ->toContain('href={editSubscribeForm([')
        ->toContain('className="font-medium underline-offset-4 hover:underline"');
});

test('segment matching subscribers use the same hover card', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/pages/segments/show.tsx');

    expect($source)->toBeString()
        ->toContain('SubscriberHoverCard')
        ->toContain('showSubscriber.url')
        ->toContain('data-test="subscriber-row"')
        ->toContain('className="max-w-0"');
});
