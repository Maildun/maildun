<?php

namespace App\Actions\Emails;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReadCloudflareLocation
{
    /**
     * Cloudflare sends XX when it cannot place an address and T1 for Tor.
     *
     * @var list<string>
     */
    private const array UNPLACED_COUNTRY_CODES = ['XX', 'T1'];

    /**
     * Read the headers added by Cloudflare's "Add visitor location headers"
     * managed transform. Anyone can send these headers, so they only count
     * when the request arrived through a trusted proxy.
     *
     * @return array{
     *     country_code: string,
     *     subdivision_code: string|null,
     *     subdivision_name: string|null,
     *     city_name: string|null,
     *     latitude: string|null,
     *     longitude: string|null,
     * }|array{}
     */
    public function handle(Request $request): array
    {
        if (
            ! (bool) config('tracking.geolocation.cloudflare.enabled')
            || ! $request->isFromTrustedProxy()
        ) {
            return [];
        }

        $countryCode = Str::upper((string) $this->header($request, 'CF-IPCountry'));

        if (
            preg_match('/^[A-Z][A-Z0-9]$/', $countryCode) !== 1
            || in_array($countryCode, self::UNPLACED_COUNTRY_CODES, true)
        ) {
            return [];
        }

        return [
            'country_code' => $countryCode,
            'subdivision_code' => $this->header($request, 'CF-Region-Code'),
            'subdivision_name' => $this->header($request, 'CF-Region'),
            'city_name' => $this->header($request, 'CF-IPCity'),
            'latitude' => $this->header($request, 'CF-IPLatitude'),
            'longitude' => $this->header($request, 'CF-IPLongitude'),
        ];
    }

    /**
     * Invalid UTF-8 is dropped because PostgreSQL would reject the whole event.
     */
    private function header(Request $request, string $name): ?string
    {
        $value = trim((string) $request->headers->get($name));

        return $value !== '' && mb_check_encoding($value, 'UTF-8') ? $value : null;
    }
}
