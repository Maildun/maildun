<?php

namespace App\Services;

use Aws\SesV2\SesV2Client;
use Illuminate\Mail\Transport\SesV2Transport;
use Illuminate\Support\Arr;

/**
 * Builds the Amazon SES API transport for workspace sends, reusing one SES
 * client per credentials and region for the life of the worker.
 *
 * Laravel's own ses-v2 driver creates a new client for every mailer, and
 * TeamMailer purges its mailer after every send, so each email paid for a
 * fresh AWS client and a new TLS connection. Reusing the client keeps its
 * HTTP connection alive between sends.
 *
 * Only the client is shared. Each transport is new and carries its own
 * workspace options (configuration set), and the client is keyed by
 * its full configuration, credentials included, so no workspace can send on
 * another's account.
 */
class SesTransportPool
{
    /**
     * Distinct accounts and regions one worker keeps clients for. Most
     * instances need a few; the cap only bounds a long-lived worker.
     */
    private const int MAX_CLIENTS = 8;

    /** @var array<string, SesV2Client> */
    private array $clients = [];

    /**
     * Build a transport the same way Laravel's ses-v2 driver does: services.ses
     * sits underneath the mailer configuration, so explicit keys always win.
     *
     * @param  array<string, mixed>  $config
     */
    public function transport(array $config): SesV2Transport
    {
        $clientConfig = Arr::except([
            ...config('services.ses', []),
            'version' => 'latest',
            ...$config,
        ], ['transport', 'options', 'name']);

        return new SesV2Transport(
            $this->client($this->withCredentials($clientConfig)),
            $config['options'] ?? [],
        );
    }

    /** @param  array<string, mixed>  $clientConfig */
    private function client(array $clientConfig): SesV2Client
    {
        $key = hash('sha256', json_encode($clientConfig, JSON_THROW_ON_ERROR));

        if (isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        if (count($this->clients) >= self::MAX_CLIENTS) {
            array_shift($this->clients);
        }

        return $this->clients[$key] = new SesV2Client($clientConfig);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withCredentials(array $config): array
    {
        if (filled($config['key'] ?? null) && filled($config['secret'] ?? null)) {
            $config['credentials'] = Arr::only($config, ['key', 'secret']);

            if (filled($config['token'] ?? null)) {
                $config['credentials']['token'] = $config['token'];
            }
        }

        return Arr::except($config, ['token']);
    }
}
