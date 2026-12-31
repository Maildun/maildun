<?php

namespace App\Actions\Emails;

use App\Services\DbIpDatabasePath;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class LookupEmailTrackingLocation
{
    public function __construct(private ReadMaxMindDatabase $readDatabase) {}

    /**
     * Cloudflare's visitor location wins when it names a region or city. When
     * it only names the country, the local database may add the rest, provided
     * both agree on that country. Networks always come from the local database.
     *
     * @param  array{
     *     country_code?: string,
     *     subdivision_code?: string|null,
     *     subdivision_name?: string|null,
     *     city_name?: string|null,
     *     latitude?: string|null,
     *     longitude?: string|null,
     * }  $cloudflareLocation
     * @return array{
     *     country_code: string|null,
     *     subdivision_code: string|null,
     *     subdivision_name: string|null,
     *     city_name: string|null,
     *     latitude: float|null,
     *     longitude: float|null,
     *     network_asn: int|null,
     *     network_name: string|null,
     *     geolocation_source: string,
     *     geolocated_at: CarbonInterface,
     * }|array{}
     */
    public function handle(?string $ipAddress, array $cloudflareLocation = []): array
    {
        if (
            ! (bool) config('tracking.geolocation.enabled')
            || $ipAddress === null
            || filter_var($ipAddress, FILTER_VALIDATE_IP) === false
        ) {
            return [];
        }

        $location = $this->location($ipAddress, $cloudflareLocation);
        $asn = $this->readDatabase->handle(
            $this->configuredPath('tracking.geolocation.asn_database'),
            $ipAddress,
        );

        if ($location === null && $asn === null) {
            return [];
        }

        return [
            'country_code' => $location['country_code'] ?? null,
            'subdivision_code' => $this->limitedString($location['subdivision_code'] ?? null, 16),
            'subdivision_name' => $this->limitedString($location['subdivision_name'] ?? null, 128),
            'city_name' => $this->limitedString($location['city_name'] ?? null, 128),
            'latitude' => $this->coordinate($location['latitude'] ?? null, -90, 90),
            'longitude' => $this->coordinate($location['longitude'] ?? null, -180, 180),
            'network_asn' => $this->asn(Arr::get($asn, 'autonomous_system_number')),
            'network_name' => $this->limitedString(Arr::get($asn, 'autonomous_system_organization'), 255),
            'geolocation_source' => $location['source'] ?? (string) config('tracking.geolocation.source'),
            'geolocated_at' => now(),
        ];
    }

    /**
     * @param  array<string, string|null>  $cloudflareLocation
     * @return array{
     *     country_code: string|null,
     *     subdivision_code: mixed,
     *     subdivision_name: mixed,
     *     city_name: mixed,
     *     latitude: mixed,
     *     longitude: mixed,
     *     source: string,
     * }|null
     */
    private function location(string $ipAddress, array $cloudflareLocation): ?array
    {
        $cloudflareCountry = $this->countryCode($cloudflareLocation['country_code'] ?? null);
        $cloudflare = $cloudflareCountry === null ? null : [
            'country_code' => $cloudflareCountry,
            'subdivision_code' => $cloudflareLocation['subdivision_code'] ?? null,
            'subdivision_name' => $cloudflareLocation['subdivision_name'] ?? null,
            'city_name' => $cloudflareLocation['city_name'] ?? null,
            'latitude' => $cloudflareLocation['latitude'] ?? null,
            'longitude' => $cloudflareLocation['longitude'] ?? null,
            'source' => 'cloudflare',
        ];

        if (
            $cloudflare !== null
            && ($cloudflare['subdivision_name'] !== null || $cloudflare['city_name'] !== null)
        ) {
            return $cloudflare;
        }

        $record = $this->readDatabase->handle(
            $this->configuredPath('tracking.geolocation.city_database'),
            $ipAddress,
        );

        if ($record === null) {
            return $cloudflare;
        }

        $databaseCountry = $this->countryCode(Arr::get($record, 'country.iso_code'));

        if ($cloudflare !== null && $databaseCountry !== $cloudflareCountry) {
            return $cloudflare;
        }

        return [
            'country_code' => $databaseCountry,
            'subdivision_code' => Arr::get($record, 'subdivisions.0.iso_code'),
            'subdivision_name' => Arr::get($record, 'subdivisions.0.names.en'),
            'city_name' => Arr::get($record, 'city.names.en'),
            'latitude' => Arr::get($record, 'location.latitude'),
            'longitude' => Arr::get($record, 'location.longitude'),
            'source' => (string) config('tracking.geolocation.source'),
        ];
    }

    private function configuredPath(string $key): ?string
    {
        return DbIpDatabasePath::resolve(config($key));
    }

    private function countryCode(mixed $value): ?string
    {
        if (! is_string($value) || mb_strlen($value) !== 2) {
            return null;
        }

        return Str::upper($value);
    }

    private function limitedString(mixed $value, int $length): ?string
    {
        return is_string($value) && $value !== ''
            ? Str::limit($value, $length, '')
            : null;
    }

    private function coordinate(mixed $value, int $minimum, int $maximum): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $coordinate = (float) $value;

        return $coordinate >= $minimum && $coordinate <= $maximum
            ? $coordinate
            : null;
    }

    private function asn(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }

        $asn = (int) $value;

        return $asn > 0 ? $asn : null;
    }
}
