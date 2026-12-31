<?php

use App\Http\Controllers\AboutController;
use App\Http\Controllers\AboutDocumentController;
use App\Http\Controllers\AudienceAttributeController;
use App\Http\Controllers\AudienceController;
use App\Http\Controllers\AudienceHygieneController;
use App\Http\Controllers\AudienceSettingsController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\AwsSesWebhookController;
use App\Http\Controllers\CampaignSeriesCampaignController;
use App\Http\Controllers\CampaignSeriesController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\ContactAudienceController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactExportController;
use App\Http\Controllers\ContactImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DesignAssistantController;
use App\Http\Controllers\EditorMediaController;
use App\Http\Controllers\EmailAttachmentController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\EmailDeliveryDetailController;
use App\Http\Controllers\EmailLinkCheckController;
use App\Http\Controllers\EmailShareLinkController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\EmailTrackingController;
use App\Http\Controllers\EmailWebViewController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InstallationController;
use App\Http\Controllers\ListHygieneController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MediaSettingsController;
use App\Http\Controllers\PreheaderController;
use App\Http\Controllers\PublicSubscribeFormController;
use App\Http\Controllers\SavedSectionController;
use App\Http\Controllers\SegmentController;
use App\Http\Controllers\SubscribeFormController;
use App\Http\Controllers\SubscriberAttributeController;
use App\Http\Controllers\SubscriberController;
use App\Http\Controllers\SubscriptionConfirmationController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\TeamSenderVerificationController;
use App\Http\Controllers\TransactionalEmailController;
use App\Http\Controllers\TransactionalEmailLogController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\EnsureInstallationIsPending;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTeamUrlDefaults;
use App\Services\DiceBearAvatarGenerator;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('install', [InstallationController::class, 'show'])
    ->middleware([EnsureInstallationIsPending::class, 'signed:relative', 'throttle:30,1'])
    ->name('install.show');
Route::post('install', [InstallationController::class, 'store'])
    ->middleware([EnsureInstallationIsPending::class, 'signed:relative', 'throttle:5,1'])
    ->name('install.store');
Route::get('install/system', [InstallationController::class, 'system'])
    ->middleware([EnsureInstallationIsPending::class, 'signed:relative', 'throttle:30,1'])
    ->name('install.system.show');
Route::post('install/system', [InstallationController::class, 'testSystem'])
    ->middleware([EnsureInstallationIsPending::class, 'signed:relative', 'throttle:5,1'])
    ->name('install.system.run');

Route::get('/', HomeController::class)->middleware('auth')->name('home');

// Fortify falls back to its `home` path (/dashboard) when nothing more specific
// is intended, for example on the verification notice of a verified user. The
// real dashboard lives under the workspace slug, so send them through home.
Route::redirect('dashboard', '/');

// For responses fetched without a browser session: avatar images, and the open
// pixel and click redirect that mail clients and link scanners request with no
// cookie. Starting a session there writes a sessions row per request that
// nothing ever reads back, which is one row per open after every campaign.
$statelessMiddleware = [
    AddLinkHeadersForPreloadedAssets::class,
    AddQueuedCookiesToResponse::class,
    EncryptCookies::class,
    HandleAppearance::class,
    HandleInertiaRequests::class,
    PreventRequestForgery::class,
    SetTeamUrlDefaults::class,
    ShareErrorsFromSession::class,
    StartSession::class,
];

Route::get('avatars/{style}/{seed}.svg', AvatarController::class)
    ->whereIn('style', DiceBearAvatarGenerator::STYLES)
    ->where('seed', '[A-Za-z0-9-]{1,36}')
    ->middleware(['signed:relative', 'throttle:300,1'])
    ->withoutMiddleware($statelessMiddleware)
    ->name('avatars.show');

// "Continue with Google". Registered even when GOOGLE_CLIENT_ID is empty so
// Wayfinder can generate their helpers; the controllers answer 404 instead.
// The callback carries no guest middleware because connecting an account and
// confirming a password finish there too.
Route::get('auth/google/redirect', [GoogleAuthController::class, 'redirect'])
    ->middleware(['guest:web', 'throttle:google'])
    ->name('google.redirect');
Route::get('auth/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('throttle:google')
    ->name('google.callback');
Route::get('user/confirm-password/google', [GoogleAuthController::class, 'confirm'])
    ->middleware(['auth', 'throttle:google'])
    ->name('google.confirm');

// Maildun's Appropriate Legal Notices, which term 1 of the additional terms in
// LICENSE points at. Public, so guests and every signed-in user can read them.
Route::get('about', AboutController::class)
    ->middleware('throttle:60,1')
    ->name('about');
Route::get('about/license', [AboutDocumentController::class, 'license'])
    ->middleware('throttle:60,1')
    ->name('about.license');
Route::get('about/notices', [AboutDocumentController::class, 'notices'])
    ->middleware('throttle:60,1')
    ->name('about.notices');

// Every model the public inbox routes below bind is keyed by a uuid column,
// and PostgreSQL rejects a malformed uuid with an error rather than no match,
// so each parameter is constrained with whereUuid: a mangled link answers 404,
// not 500.
Route::get('forms/{subscribeForm}', [PublicSubscribeFormController::class, 'show'])
    ->whereUuid('subscribeForm')
    ->name('public.subscribe_forms.show');
Route::post('forms/{subscribeForm}/subscribe', [PublicSubscribeFormController::class, 'store'])
    ->middleware('throttle:public-subscribe')
    ->whereUuid('subscribeForm')
    ->name('public.subscribe_forms.store');
Route::get('confirm/{subscriber}', [SubscriptionConfirmationController::class, 'show'])
    ->middleware(['inbox-signed', 'throttle:10,1'])
    ->whereUuid('subscriber')
    ->name('public.subscribe.confirm');
// The page's Confirm button posts to the same signed URL. confirm/* is CSRF
// exempt in bootstrap/app.php, like unsubscribe/*: the signature guards it.
Route::post('confirm/{subscriber}', [SubscriptionConfirmationController::class, 'store'])
    ->middleware(['inbox-signed', 'throttle:10,1'])
    ->whereUuid('subscriber')
    ->name('public.subscribe.confirm.store');
Route::get('sender-verifications/{teamSender}', TeamSenderVerificationController::class)
    ->whereUuid('teamSender')
    ->middleware(['signed', 'throttle:10,1'])
    ->name('team-senders.verify');

Route::get('track/emails/{delivery}/open.gif', [EmailTrackingController::class, 'open'])
    ->middleware('inbox-signed')
    ->withoutMiddleware($statelessMiddleware)
    ->whereUuid('delivery')
    ->name('emails.track.open');
Route::get('track/emails/{delivery}/links/{link}', [EmailTrackingController::class, 'click'])
    ->middleware('inbox-signed')
    ->withoutMiddleware($statelessMiddleware)
    ->whereUuid(['delivery', 'link'])
    ->name('emails.track.click');
Route::get('unsubscribe/test', [UnsubscribeController::class, 'showTest'])
    ->name('public.unsubscribe.test');
Route::get('view/test', [EmailWebViewController::class, 'test'])
    ->name('public.web_view.test');
Route::get('unsubscribe/{delivery}', [UnsubscribeController::class, 'show'])
    ->middleware('inbox-signed')
    ->whereUuid('delivery')
    ->name('public.unsubscribe.show');
Route::post('unsubscribe/{delivery}', [UnsubscribeController::class, 'store'])
    ->middleware(['inbox-signed', 'throttle:public-unsubscribe'])
    ->whereUuid('delivery')
    ->name('public.unsubscribe.store');
// Automation mail has no delivery row to key an opt-out to, so it links the
// subscriber instead. Two segments, so it cannot collide with the delivery
// routes above. unsubscribe/* is already CSRF exempt in bootstrap/app.php.
Route::get('unsubscribe/s/{subscriber}', [UnsubscribeController::class, 'showForSubscriber'])
    ->middleware('inbox-signed')
    ->whereUuid('subscriber')
    ->name('public.unsubscribe.subscriber.show');
Route::post('unsubscribe/s/{subscriber}', [UnsubscribeController::class, 'storeForSubscriber'])
    ->middleware(['inbox-signed', 'throttle:public-unsubscribe'])
    ->whereUuid('subscriber')
    ->name('public.unsubscribe.subscriber.store');

// The hosted copy behind {{ web_view_url }}. Campaign deliveries take one
// segment and the other kinds two, so a uuid can never land on the wrong
// route: the same split as unsubscribe/{delivery} and unsubscribe/s/*.
Route::get('view/{delivery}', [EmailWebViewController::class, 'campaign'])
    ->middleware('inbox-signed')
    ->whereUuid('delivery')
    ->name('public.web_view.show');
Route::get('view/t/{delivery}', [EmailWebViewController::class, 'transactional'])
    ->middleware('inbox-signed')
    ->whereUuid('delivery')
    ->name('public.web_view.transactional.show');
Route::get('view/a/{delivery}', [EmailWebViewController::class, 'automation'])
    ->middleware('inbox-signed')
    ->whereUuid('delivery')
    ->name('public.web_view.automation.show');
// A campaign's revocable public share link. The token is the secret.
Route::get('view/c/{email:share_token}', [EmailWebViewController::class, 'shared'])
    ->middleware('throttle:60,1')
    ->name('public.web_view.shared');

Route::post('webhooks/aws/ses', AwsSesWebhookController::class)
    ->name('webhooks.aws.ses');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');

        Route::scopeBindings()->group(function () {
            Route::get('list-hygiene', [ListHygieneController::class, 'index'])
                ->name('list_hygiene.index');
            Route::delete('list-hygiene/unconfirmed', [ListHygieneController::class, 'destroyUnconfirmed'])
                ->name('list_hygiene.unconfirmed.destroy');
            Route::delete('list-hygiene/inactive', [ListHygieneController::class, 'destroyInactive'])
                ->name('list_hygiene.inactive.destroy');
            Route::delete('list-hygiene/undeliverable', [ListHygieneController::class, 'destroyUndeliverable'])
                ->name('list_hygiene.undeliverable.destroy');
            Route::post('list-hygiene/undeliverable/unsuppress', [ListHygieneController::class, 'unsuppress'])
                ->name('list_hygiene.undeliverable.unsuppress');

            Route::get('audiences/{audience}/exports/{format}', [ContactExportController::class, 'audience'])
                ->whereIn('format', ['csv', 'xls'])
                ->middleware('throttle:10,1')
                ->name('audiences.exports.show');
            Route::resource('audiences', AudienceController::class)
                ->only(['index', 'store', 'show', 'update', 'destroy']);

            Route::get('contacts/imports', [ContactImportController::class, 'index'])
                ->name('contacts.imports.index');
            Route::get('contacts/imports/create', [ContactImportController::class, 'create'])
                ->name('contacts.imports.create');
            Route::post('contacts/imports', [ContactImportController::class, 'store'])
                ->name('contacts.imports.store');
            Route::get('contacts/imports/{contactImport}', [ContactImportController::class, 'show'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.show');
            Route::delete('contacts/imports/{contactImport}', [ContactImportController::class, 'destroy'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.destroy');
            Route::put('contacts/imports/{contactImport}/delimiter', [ContactImportController::class, 'delimiter'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.delimiter');
            Route::post('contacts/imports/{contactImport}/start', [ContactImportController::class, 'start'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.start');
            Route::post('contacts/imports/{contactImport}/retry', [ContactImportController::class, 'retry'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.retry');
            Route::post('contacts/imports/{contactImport}/cancel', [ContactImportController::class, 'cancel'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.cancel');
            Route::get('contacts/imports/{contactImport}/report', [ContactImportController::class, 'report'])
                ->whereUuid('contactImport')
                ->name('contacts.imports.report');
            Route::get('contacts/exports/{format}', [ContactExportController::class, 'contacts'])
                ->whereIn('format', ['csv', 'xls'])
                ->middleware('throttle:10,1')
                ->name('contacts.exports.show');
            Route::get('contacts/lookup', [ContactController::class, 'lookup'])
                ->name('contacts.lookup');
            Route::patch('contacts/bulk-unsubscribe', [ContactController::class, 'bulkUnsubscribe'])
                ->name('contacts.bulk-unsubscribe');
            Route::patch('contacts/bulk-tags', [ContactController::class, 'bulkTags'])
                ->name('contacts.bulk-tags');
            Route::delete('contacts/bulk-destroy', [ContactController::class, 'bulkDestroy'])
                ->name('contacts.bulk-destroy');
            Route::resource('contacts', ContactController::class)
                ->only(['index', 'store', 'show', 'update', 'destroy']);
            Route::post('contacts/{contact}/audiences', [ContactAudienceController::class, 'store'])
                ->name('contacts.audiences.store');
            Route::delete('contacts/{contact}/audiences/{subscriber}', [ContactAudienceController::class, 'destroy'])
                ->name('contacts.audiences.destroy');
            Route::resource('companies', CompanyController::class)
                ->only(['index', 'store', 'show', 'update', 'destroy'])
                ->whereUuid('company');
            Route::get('audiences/{audience}/edit', [AudienceSettingsController::class, 'general'])
                ->name('audiences.edit');
            Route::get('audiences/{audience}/settings/sender', [AudienceSettingsController::class, 'sender'])
                ->name('audiences.settings.sender');
            Route::get('audiences/{audience}/settings/notifications', [AudienceSettingsController::class, 'notifications'])
                ->name('audiences.settings.notifications');
            Route::get('audiences/{audience}/settings/double-opt-in', [AudienceSettingsController::class, 'doubleOptIn'])
                ->name('audiences.settings.double-opt-in');
            Route::get('audiences/{audience}/settings/attributes', [AudienceSettingsController::class, 'attributes'])
                ->name('audiences.settings.attributes');
            Route::get('audiences/{audience}/settings/landing-pages', [AudienceSettingsController::class, 'landingPages'])
                ->name('audiences.settings.landing-pages');
            Route::get('audiences/{audience}/settings/hygiene', [AudienceHygieneController::class, 'index'])
                ->name('audiences.settings.hygiene');
            Route::delete('audiences/{audience}/settings/hygiene/unconfirmed', [AudienceHygieneController::class, 'destroyUnconfirmed'])
                ->name('audiences.settings.hygiene.unconfirmed.destroy');
            Route::delete('audiences/{audience}/settings/hygiene/inactive', [AudienceHygieneController::class, 'destroyInactive'])
                ->name('audiences.settings.hygiene.inactive.destroy');
            Route::get('audiences/{audience}/settings/danger', [AudienceSettingsController::class, 'danger'])
                ->name('audiences.settings.danger');

            Route::patch('audiences/{audience}/attributes/order', [AudienceAttributeController::class, 'reorder'])
                ->name('audiences.attributes.reorder');
            Route::resource('audiences.attributes', AudienceAttributeController::class)
                ->only(['store', 'update', 'destroy'])
                ->parameters(['attributes' => 'audience_attribute']);

            Route::patch('audiences/{audience}/subscribers/bulk-unsubscribe', [SubscriberController::class, 'bulkUnsubscribe'])
                ->name('audiences.subscribers.bulk-unsubscribe');
            Route::patch('audiences/{audience}/subscribers/bulk-language', [SubscriberController::class, 'bulkLanguage'])
                ->name('audiences.subscribers.bulk-language');
            Route::patch('audiences/{audience}/subscribers/bulk-tags', [SubscriberController::class, 'bulkTags'])
                ->name('audiences.subscribers.bulk-tags');
            Route::delete('audiences/{audience}/subscribers/bulk-destroy', [SubscriberController::class, 'bulkDestroy'])
                ->name('audiences.subscribers.bulk-destroy');
            Route::resource('audiences.subscribers', SubscriberController::class)
                ->only(['show', 'store', 'update', 'destroy']);
            Route::patch('audiences/{audience}/subscribers/{subscriber}/attributes', [SubscriberAttributeController::class, 'update'])
                ->name('audiences.subscribers.attributes.update');
            Route::patch('audiences/{audience}/subscribers/{subscriber}/unsubscribe', [SubscriberController::class, 'unsubscribe'])
                ->name('audiences.subscribers.unsubscribe');
            Route::patch('audiences/{audience}/subscribers/{subscriber}/resubscribe', [SubscriberController::class, 'resubscribe'])
                ->name('audiences.subscribers.resubscribe');

            Route::resource('audiences.segments', SegmentController::class)
                ->only(['store', 'show', 'update', 'destroy']);

            Route::post('audiences/{audience}/subscribe-forms', [SubscribeFormController::class, 'store'])
                ->name('audiences.subscribe_forms.store');
            Route::get('audiences/{audience}/subscribe-forms/{subscribeForm}/edit', [SubscribeFormController::class, 'edit'])
                ->name('audiences.subscribe_forms.edit');
            Route::patch('audiences/{audience}/subscribe-forms/{subscribeForm}', [SubscribeFormController::class, 'update'])
                ->name('audiences.subscribe_forms.update');
            Route::delete('audiences/{audience}/subscribe-forms/{subscribeForm}', [SubscribeFormController::class, 'destroy'])
                ->name('audiences.subscribe_forms.destroy');
            Route::patch('audiences/{audience}/subscribe-forms/{subscribeForm}/publish', [SubscribeFormController::class, 'publish'])
                ->name('audiences.subscribe_forms.publish');
            Route::patch('audiences/{audience}/subscribe-forms/{subscribeForm}/unpublish', [SubscribeFormController::class, 'unpublish'])
                ->name('audiences.subscribe_forms.unpublish');

            Route::resource('emails', EmailController::class)
                ->only(['index', 'store', 'show', 'edit', 'update', 'destroy']);
            Route::resource('campaign-series', CampaignSeriesController::class)
                ->parameters(['campaign-series' => 'campaignSeries'])
                ->names('campaign_series')
                ->only(['index', 'store', 'show', 'update', 'destroy']);
            Route::post('campaign-series/{campaignSeries}/campaigns', [CampaignSeriesCampaignController::class, 'store'])
                ->name('campaign_series.campaigns.store');
            Route::delete('campaign-series/{campaignSeries}/campaigns/{email}', [CampaignSeriesCampaignController::class, 'destroy'])
                ->name('campaign_series.campaigns.destroy');
            Route::get('emails/{email}/check-links', EmailLinkCheckController::class)
                ->middleware('throttle:10,1')
                ->name('emails.check-links');
            Route::post('emails/{email}/duplicate', [EmailController::class, 'duplicate'])
                ->name('emails.duplicate');
            Route::get('emails/{email}/compose-preview', [EmailController::class, 'composePreview'])
                ->name('emails.compose-preview');
            Route::post('emails/{email}/design-assistant', [DesignAssistantController::class, 'campaign'])
                ->middleware('throttle:20,1')
                ->name('emails.design-assistant');
            Route::post('emails/{email}/preheader', [PreheaderController::class, 'campaign'])
                ->middleware('throttle:20,1')
                ->name('emails.preheader');
            Route::get('emails/{email}/preview-and-send', [EmailController::class, 'previewAndSend'])
                ->name('emails.preview-and-send');
            Route::post('emails/{email}/share-link', [EmailShareLinkController::class, 'store'])
                ->name('emails.share-link.store');
            Route::delete('emails/{email}/share-link', [EmailShareLinkController::class, 'destroy'])
                ->name('emails.share-link.destroy');
            Route::post('emails/{email}/attachments', [EmailAttachmentController::class, 'store'])
                ->name('emails.attachments.store');
            Route::delete('emails/{email}/attachments/{attachment}', [EmailAttachmentController::class, 'destroy'])
                ->name('emails.attachments.destroy');
            Route::get('emails/{email}/recipients', [EmailController::class, 'recipients'])
                ->name('emails.recipients');
            Route::get('emails/{email}/links', [EmailController::class, 'links'])
                ->name('emails.links');
            Route::get('emails/{email}/preview', [EmailController::class, 'preview'])
                ->name('emails.preview');
            Route::post('emails/{email}/send', [EmailController::class, 'send'])
                ->name('emails.send');
            Route::post('emails/{email}/retry', [EmailController::class, 'retry'])
                ->name('emails.retry');
            Route::post('emails/{email}/queue-remaining', [EmailController::class, 'queueRemaining'])
                ->name('emails.queue-remaining');
            Route::post('emails/{email}/stop', [EmailController::class, 'stop'])
                ->name('emails.stop');
            Route::post('emails/{email}/schedule', [EmailController::class, 'schedule'])
                ->name('emails.schedule');
            Route::delete('emails/{email}/schedule', [EmailController::class, 'unschedule'])
                ->name('emails.unschedule');
            Route::post('emails/{email}/deliveries/{delivery}/retry', [EmailController::class, 'retryDelivery'])
                ->name('emails.deliveries.retry');
            Route::get('emails/{email}/deliveries/{delivery}', EmailDeliveryDetailController::class)
                ->name('emails.deliveries.show');
            Route::get('emails/{email}/recipients/exports/{format}', [ContactExportController::class, 'campaignRecipients'])
                ->middleware('throttle:10,1')
                ->name('emails.recipients.exports.show');
            Route::post('emails/{email}/test', [EmailController::class, 'sendTest'])
                ->middleware('throttle:6,1')
                ->name('emails.test');

            Route::resource('automations', AutomationController::class)
                ->only(['index', 'store', 'edit', 'update', 'destroy']);
            Route::get('automations/{automation}/activity', [AutomationController::class, 'activity'])
                ->name('automations.activity');
            Route::post('automations/{automation}/activate', [AutomationController::class, 'activate'])
                ->name('automations.activate');
            Route::post('automations/{automation}/pause', [AutomationController::class, 'pause'])
                ->name('automations.pause');
            Route::post('automations/{automation}/regenerate-token', [AutomationController::class, 'regenerateToken'])
                ->name('automations.regenerate-token');

            Route::resource('transactional-emails', TransactionalEmailController::class)
                ->parameters(['transactional-emails' => 'transactionalEmail'])
                ->names('transactional_emails')
                ->only(['index', 'store', 'edit', 'update', 'destroy']);
            Route::get('transactional-emails/{transactionalEmail}/log', TransactionalEmailLogController::class)
                ->name('transactional_emails.log');
            Route::post('transactional-emails/{transactionalEmail}/publish', [TransactionalEmailController::class, 'publish'])
                ->name('transactional_emails.publish');
            Route::post('transactional-emails/{transactionalEmail}/unpublish', [TransactionalEmailController::class, 'unpublish'])
                ->name('transactional_emails.unpublish');
            Route::post('transactional-emails/{transactionalEmail}/duplicate', [TransactionalEmailController::class, 'duplicate'])
                ->name('transactional_emails.duplicate');
            Route::post('transactional-emails/{transactionalEmail}/test', [TransactionalEmailController::class, 'sendTest'])
                ->middleware('throttle:6,1')
                ->name('transactional_emails.test');
            Route::post('transactional-emails/{transactionalEmail}/design-assistant', [DesignAssistantController::class, 'transactional'])
                ->middleware('throttle:20,1')
                ->name('transactional_emails.design-assistant');
            Route::post('transactional-emails/{transactionalEmail}/preheader', [PreheaderController::class, 'transactional'])
                ->middleware('throttle:20,1')
                ->name('transactional_emails.preheader');

            Route::get('media/settings', [MediaSettingsController::class, 'edit'])
                ->name('media.settings.edit');
            Route::patch('media/settings', [MediaSettingsController::class, 'update'])
                ->name('media.settings.update');
            Route::post('media/editor-uploads', [EditorMediaController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('media.editor_uploads.store');
            Route::get('media/editor-uploads/{media}', [EditorMediaController::class, 'show'])
                ->name('media.editor_uploads.show');
            Route::resource('media', MediaController::class)
                ->parameters(['media' => 'media'])
                ->only(['index', 'store', 'update', 'destroy']);

            Route::resource('saved-sections', SavedSectionController::class)
                ->parameters(['saved-sections' => 'savedSection'])
                ->names('saved_sections')
                ->only(['store', 'update', 'destroy']);

            Route::get('email-templates', [EmailTemplateController::class, 'index'])
                ->name('email_templates.index');
            Route::post('email-templates', [EmailTemplateController::class, 'store'])
                ->name('email_templates.store');
            Route::get('email-templates/{emailTemplate}/edit', [EmailTemplateController::class, 'edit'])
                ->name('email_templates.edit');
            Route::match(['put', 'patch'], 'email-templates/{emailTemplate}', [EmailTemplateController::class, 'update'])
                ->name('email_templates.update');
            Route::delete('email-templates/{emailTemplate}', [EmailTemplateController::class, 'destroy'])
                ->name('email_templates.destroy');
            Route::post('email-templates/{emailTemplate}/design-assistant', [DesignAssistantController::class, 'template'])
                ->middleware('throttle:20,1')
                ->name('email_templates.design-assistant');
            Route::post('email-templates/{emailTemplate}/preheader', [PreheaderController::class, 'template'])
                ->middleware('throttle:20,1')
                ->name('email_templates.preheader');
        });

        // Duplicating reaches starter templates, which belong to no team and so
        // cannot be resolved through a scoped binding.
        Route::post('email-templates/{emailTemplate}/duplicate', [EmailTemplateController::class, 'duplicate'])
            ->name('email_templates.duplicate');
    });

// Invitations are matched on the account's email address, so only a proven
// owner of that address may answer one.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';
