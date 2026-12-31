<?php

use App\Mail\CampaignEmail;
use App\Models\EmailDelivery;
use App\Models\Team;
use App\Models\TeamEmailIntegration;
use App\Services\SesTransportPool;
use App\Services\TeamMailer;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;

/**
 * A workspace SES transport configuration as TeamMailer hands it to the pool.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pooledSesConfiguration(array $overrides = []): array
{
    return [
        'transport' => TeamMailer::SES_TRANSPORT,
        'key' => 'AKIAIOSFODNN7EXAMPLE',
        'secret' => str_repeat('a', 40),
        'region' => 'ap-southeast-1',
        'token' => null,
        'options' => ['ConfigurationSetName' => 'workspace-a'],
        ...$overrides,
    ];
}

test('workspace ses sends reach SES through the pooled transport with each workspace configuration set', function () {
    $commands = [];
    $recordSend = function (CommandInterface $command) use (&$commands): Result {
        $commands[] = $command;

        return new Result(['MessageId' => 'ses-message-'.count($commands)]);
    };
    config()->set('services.ses.handler', new MockHandler([$recordSend, $recordSend]));
    $credentials = [
        'region' => 'ap-southeast-1',
        'access_key_id' => 'AKIAIOSFODNN7EXAMPLE',
        'secret_access_key' => str_repeat('a', 40),
        'sns_topic_arn' => 'arn:aws:sns:ap-southeast-1:123456789012:feedback',
    ];

    foreach (['workspace-a', 'workspace-b'] as $configurationSet) {
        $team = Team::factory()->create();
        TeamEmailIntegration::factory()->for($team)->ses()->create([
            'settings' => [...$credentials, 'configuration_set' => $configurationSet],
        ]);

        app(TeamMailer::class)->send(
            $team,
            'reader@example.com',
            new CampaignEmail(EmailDelivery::factory()->create(), '<p>Hello</p>'),
            $team->resolvedEmailFromAddress(),
        );
    }

    expect(collect($commands)->map(fn (CommandInterface $command): array => [
        $command->getName(),
        $command['ConfigurationSetName'],
    ])->all())->toBe([
        ['SendEmail', 'workspace-a'],
        ['SendEmail', 'workspace-b'],
    ]);
});

test('workspaces on the same account and region share one ses client but keep their own options', function () {
    $pool = new SesTransportPool;

    $first = $pool->transport(pooledSesConfiguration());
    $second = $pool->transport(pooledSesConfiguration([
        'options' => ['ConfigurationSetName' => 'workspace-b'],
    ]));

    expect($second->ses())->toBe($first->ses())
        ->and($second->getOptions())->toBe(['ConfigurationSetName' => 'workspace-b']);
});

test('a different account or region never shares an ses client', function (array $overrides) {
    $pool = new SesTransportPool;

    $first = $pool->transport(pooledSesConfiguration());
    $other = $pool->transport(pooledSesConfiguration($overrides));

    expect($other->ses())->not->toBe($first->ses());
})->with([
    'another access key' => [['key' => 'AKIAOTHERACCOUNTXXXXX']],
    'another secret' => [['secret' => str_repeat('b', 40)]],
    'another region' => [['region' => 'eu-west-1']],
]);
