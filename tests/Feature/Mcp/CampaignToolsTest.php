<?php

use App\Enums\EmailEditor;
use App\Enums\EmailStatus;
use App\Mcp\Servers\MaildunServer;
use App\Mcp\Tools\Campaigns\CreateCampaignTool;
use App\Mcp\Tools\Campaigns\DeleteCampaignTool;
use App\Mcp\Tools\Campaigns\GetCampaignTool;
use App\Mcp\Tools\Campaigns\ListCampaignsTool;
use App\Mcp\Tools\Campaigns\UpdateCampaignTool;
use App\Models\Audience;
use App\Models\Email;
use App\Models\EmailTemplate;
use App\Models\Segment;
use App\Models\Team;
use Illuminate\Testing\Fluent\AssertableJson;

test('manages a campaign through its MCP lifecycle', function () {
    $team = Team::factory()->create(['slug' => 'marketing']);
    $audience = Audience::factory()->for($team)->create();
    $segment = Segment::factory()->for($audience)->create();

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'September Launch',
        'subject' => 'Our September launch',
        'html' => '<p>Hello world</p>',
        'audience_uuid' => $audience->uuid,
        'segment_uuid' => $segment->uuid,
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.name', 'September Launch')
        ->where('campaign.status', 'draft')
        ->where('campaign.audience.uuid', $audience->uuid)
        ->where('campaign.segment.uuid', $segment->uuid)
        ->etc());

    $campaign = Email::query()->whereBelongsTo($team)->where('name', 'September Launch')->firstOrFail();

    MaildunServer::tool(GetCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.uuid', $campaign->uuid)
        ->where('campaign.html', '<p>Hello world</p>')
        ->etc());

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'subject' => 'Updated launch subject',
        'segment_uuid' => null,
    ])->assertOk();

    expect($campaign->refresh())
        ->subject->toBe('Updated launch subject')
        ->segment_id->toBeNull();

    MaildunServer::tool(ListCampaignsTool::class, [
        'workspace' => $team->slug,
        'status' => 'draft',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('count', 1)
        ->where('campaigns.0.uuid', $campaign->uuid)
        ->etc());

    $campaign->update(['status' => EmailStatus::Sent]);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'subject' => 'Too late',
    ])->assertHasErrors(['Only draft campaigns']);

    MaildunServer::tool(DeleteCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'confirm_name' => $campaign->name,
    ])->assertOk();

    expect($campaign->refresh()->trashed())->toBeTrue();
});

test('rejects a campaign segment from another audience', function () {
    $team = Team::factory()->create(['slug' => 'segments']);
    $audience = Audience::factory()->for($team)->create();
    $otherAudience = Audience::factory()->for($team)->create();
    $segment = Segment::factory()->for($otherAudience)->create();

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Invalid selection',
        'audience_uuid' => $audience->uuid,
        'segment_uuid' => $segment->uuid,
    ])->assertHasErrors(['not part of that audience']);
});

test('keeps plain text source when campaigns are managed through MCP', function () {
    $team = Team::factory()->create([
        'slug' => 'plain-campaigns',
        'email_editor' => EmailEditor::PlainText,
    ]);

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Plain update',
        'source' => "Hello there\nSecond line",
        'html' => '<div>Hello there<br>Second line</div>',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.editor', EmailEditor::PlainText->value)
        ->where('campaign.source', "Hello there\nSecond line")
        ->where('campaign.plain_text', "Hello there\nSecond line")
        ->etc());
});

test('keeps a campaign block document when another editor updates it through MCP', function () {
    $team = Team::factory()->create(['slug' => 'html-campaigns', 'email_editor' => EmailEditor::Html]);
    $campaign = Email::factory()->for($team)->builder()->create();
    $design = $campaign->design;

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'html' => '<p>Hand written</p>',
        'design' => null,
    ])->assertOk();

    expect($campaign->refresh())
        ->html->toBe('<p>Hand written</p>')
        ->design->toEqual($design);
});

test('drafts a source-based campaign through MCP before its body is written', function () {
    $team = Team::factory()->create([
        'slug' => 'plain-drafts',
        'email_editor' => EmailEditor::PlainText,
    ]);

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Empty draft',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.editor', EmailEditor::PlainText->value)
        ->where('campaign.status', 'draft')
        ->where('campaign.source', '')
        ->where('campaign.plain_text', null)
        ->etc());

    $campaign = Email::query()->whereBelongsTo($team)->where('name', 'Empty draft')->firstOrFail();

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'source' => 'Hello there',
        'html' => '<div>Hello there</div>',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.source', 'Hello there')
        ->where('campaign.plain_text', 'Hello there')
        ->etc());

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'subject' => 'Renamed while empty',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.subject', 'Renamed while empty')
        ->where('campaign.source', 'Hello there')
        ->etc());

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'source' => '',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.source', null)
        ->where('campaign.plain_text', null)
        ->etc());
});

test('creates a block campaign that has no blocks yet', function () {
    $team = Team::factory()->create(['slug' => 'blank-canvas', 'email_editor' => EmailEditor::Builder]);

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Blank canvas',
        'design' => EmailTemplate::builderDesign([]),
    ])->assertOk();

    expect(Email::query()->whereBelongsTo($team)->where('name', 'Blank canvas')->firstOrFail()->design)
        ->toHaveKey('root', []);
});

test('stores the whole block document when a campaign is created and updated through MCP', function () {
    $team = Team::factory()->create(['slug' => 'block-documents', 'email_editor' => EmailEditor::Builder]);
    $design = EmailTemplate::builderDesign([
        'block-1' => ['type' => 'text', 'props' => ['markdown' => 'First draft']],
    ]);

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Block document',
        'html' => '<p>First draft</p>',
        'design' => $design,
    ])->assertOk();

    $campaign = Email::query()->whereBelongsTo($team)->where('name', 'Block document')->firstOrFail();

    expect($campaign->design)->toBe($design);

    $revised = EmailTemplate::builderDesign([
        'block-1' => ['type' => 'text', 'props' => ['markdown' => 'Second draft']],
    ]);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'html' => '<p>Second draft</p>',
        'design' => $revised,
    ])->assertOk();

    expect($campaign->refresh()->design)->toBe($revised);
});

test('keeps a block campaign in the block editor after the workspace switches editors', function () {
    $team = Team::factory()->create(['slug' => 'switched-editor', 'email_editor' => EmailEditor::Html]);
    $campaign = Email::factory()->for($team)->builder()->create();
    $design = $campaign->design;

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'subject' => 'Renamed after the switch',
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('campaign.editor', EmailEditor::Builder->value)
        ->etc());

    expect($campaign->refresh())
        ->subject->toBe('Renamed after the switch')
        ->editor->toBe(EmailEditor::Builder)
        ->design->toBe($design);
});

test('refuses to delete a campaign that is still sending', function () {
    $team = Team::factory()->create(['slug' => 'sending-workspace']);
    $campaign = Email::factory()->for($team)->create(['status' => EmailStatus::Sending]);

    MaildunServer::tool(DeleteCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'confirm_name' => $campaign->name,
    ])->assertHasErrors(['Wait until this campaign finishes sending']);

    $this->assertNotSoftDeleted($campaign);
});

test('rejects a block design that the editor cannot open', function () {
    $team = Team::factory()->create(['slug' => 'partial-design', 'email_editor' => EmailEditor::Builder]);
    $campaign = Email::factory()->builder()->for($team)->create();
    $design = $campaign->design;
    $partial = ['root' => ['block-1'], 'blocks' => ['block-1' => ['type' => 'text', 'props' => ['markdown' => 'Hi']]]];

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Partial design',
        'design' => $partial,
    ])->assertHasErrors(['theme: Required.']);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'design' => $partial,
    ])->assertHasErrors(['theme: Required.']);

    expect(Email::query()->whereBelongsTo($team)->where('name', 'Partial design')->exists())->toBeFalse()
        ->and($campaign->refresh()->design)->toBe($design);
});

test('stores delivery HTML rendered from a supplied block design', function () {
    $team = Team::factory()->create(['slug' => 'rendered-design', 'email_editor' => EmailEditor::Builder]);
    $design = EmailTemplate::builderDesign([
        'block-1' => ['type' => 'text', 'props' => ['markdown' => 'Rendered from the design.']],
    ]);

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Rendered design',
        'html' => '<p>Stale markup</p>',
        'design' => $design,
    ])->assertOk();

    $campaign = Email::query()->whereBelongsTo($team)->where('name', 'Rendered design')->firstOrFail();

    expect($campaign->html)->toContain('Rendered from the design.')->not->toContain('Stale markup')
        ->and($campaign->plain_text)->toContain('Rendered from the design.');

    $design['blocks']['block-1']['props']['markdown'] = 'Updated through MCP.';

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $campaign->uuid,
        'design' => $design,
    ])->assertOk();

    expect($campaign->refresh()->html)->toContain('Updated through MCP.')
        ->and($campaign->design['blocks']['block-1']['props']['markdown'])->toBe('Updated through MCP.');
});

test('refuses raw HTML without a design for a block editor email', function () {
    $team = Team::factory()->create(['slug' => 'raw-html-blocks', 'email_editor' => EmailEditor::Builder]);
    $email = Email::factory()->builder()->for($team)->create();
    $html = $email->html;

    MaildunServer::tool(CreateCampaignTool::class, [
        'workspace' => $team->slug,
        'name' => 'Raw markup',
        'html' => '<p>Raw markup</p>',
    ])->assertHasErrors(['renders html from design']);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $email->uuid,
        'html' => '<p>Raw markup</p>',
    ])->assertHasErrors(['renders html from design']);

    expect(Email::query()->whereBelongsTo($team)->where('name', 'Raw markup')->exists())->toBeFalse()
        ->and($email->refresh()->html)->toBe($html);
});

test('updates follow the editor the email was composed in, not the workspace setting', function () {
    $team = Team::factory()->create(['slug' => 'raw-html-blocks-switched', 'email_editor' => EmailEditor::Builder]);
    $block = Email::factory()->builder()->for($team)->create();
    $html = Email::factory()->for($team)->create(['editor' => EmailEditor::Html]);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $html->uuid,
        'html' => '<p>Hand written</p>',
    ])->assertOk();

    $team->update(['email_editor' => EmailEditor::Html]);

    MaildunServer::tool(UpdateCampaignTool::class, [
        'workspace' => $team->slug,
        'uuid' => $block->uuid,
        'design' => EmailTemplate::builderDesign([
            'block-1' => ['type' => 'text', 'props' => ['markdown' => 'Rendered from the design.']],
        ]),
    ])->assertOk();

    expect($html->refresh()->html)->toBe('<p>Hand written</p>')
        ->and($block->refresh()->html)->toContain('Rendered from the design.');
});
