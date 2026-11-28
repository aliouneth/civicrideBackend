<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Server-side address lookup. Mapbox is preferred when configured because it
 * is reliable and cheap (100k free requests/month); Nominatim remains a free
 * fallback. Named destinations that geocode only to a city are refined with
 * Mapbox Search Box, which still indexes points of interest.
 *
 * A provider outage is not evidence that an address is invalid, so it is
 * cached briefly instead of being remembered as a permanent no-match.
 */
class GeocodingService
{
    private const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';

    /** Successful geocodes are stable. */
    private const SUCCESS_TTL = 86400 * 30;

    /** A genuine "no match" is stable enough to cache briefly. */
    private const NO_MATCH_TTL = 3600;

    /** A provider outage must be retried soon, not remembered as a bad address. */
    private const UNAVAILABLE_TTL = 60;

    private const ATTEMPTS = 2;

    /** Nominatim's usage policy allows one request per second. */
    private const RETRY_DELAY_MS = 1200;

    /** Cache sentinel distinguishing outage from a genuine no-match (false). */
    private const UNAVAILABLE = '__geocode_unavailable__';

    /** Bumped when lookup logic changes so stale coordinates are not reused. */
    private const CACHE_VERSION = 'v2';

    /** @var list<string> */
    private const US_STATES = [
        'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL',
        'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME',
        'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH',
        'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI',
        'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
    ];

    /**
     * @var array<string, array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}>
     */
    private static array $memo = [];

    /**
     * Geocode an address to lat/lng.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function geocode(string $address): ?array
    {
        return $this->geocodeWithStatus($address)['result'];
    }

    /**
     * Same lookup, with the reason for a miss so the UI can tell a bad address
     * from a temporarily unreachable lookup service.
     *
     * @return array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}
     */
    public function geocodeWithStatus(string $address): array
    {
        if (! $address) {
            return $this->outcome('empty', null);
        }

        $key = mb_strtolower(trim($address));

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $cacheKey = $this->cacheKey($key);
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            $outcome = match (true) {
                $cached === self::UNAVAILABLE => $this->outcome('unavailable', null),
                $cached === false => $this->outcome('missing', null),
                default => $this->outcome('ok', $cached),
            };

            return self::$memo[$key] = $outcome;
        }

        $outcome = $this->geocodeUncached($address);

        [$value, $ttl] = match ($outcome['status']) {
            'ok' => [$outcome['result'], self::SUCCESS_TTL],
            'missing' => [false, self::NO_MATCH_TTL],
            'unavailable' => [self::UNAVAILABLE, self::UNAVAILABLE_TTL],
            default => [null, 0],
        };
        if ($outcome['cacheable'] && $ttl > 0) {
            Cache::put($cacheKey, $value, $ttl);
        }

        return self::$memo[$key] = $outcome;
    }

    /**
     * Address suggestions for the ride form's combobox. Only Mapbox supports
     * autocomplete; coarse city matches are refined with Search Box so named
     * destinations can be picked before the ride is saved.
     *
     * @return list<array{label: string, lat: float, lng: float}>
     */
    public function suggest(string $query): array
    {
        $query = $this->normalizeQuery($query);
        if (mb_strlen($query) < 3 || ! $this->mapboxConfigured()) {
            return [];
        }

        try {
            $suggestions = $this->requestMapbox($this->mapboxParams(true, 5) + ['q' => $query]);
            $precise = array_values(array_filter(
                $suggestions,
                fn (array $suggestion): bool => $suggestion['type'] === 'address',
            ));
            $result = $precise !== [] ? $precise : $this->searchBoxSuggestions($query);
            if ($result === []) {
                $result = $suggestions;
            }

            return array_map(
                fn (array $suggestion): array => [
                    'label' => $suggestion['label'],
                    'lat' => $suggestion['lat'],
                    'lng' => $suggestion['lng'],
                ],
                array_slice($result, 0, 5),
            );
        } catch (ConnectionException|RequestException $e) {
            Log::warning('Mapbox autocomplete failed', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}
     */
    private function outcome(string $status, ?array $result, bool $cacheable = true): array
    {
        return ['status' => $status, 'result' => $result, 'cacheable' => $cacheable];
    }

    /**
     * @return array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}
     */
    private function geocodeUncached(string $address): array
    {
        if ($this->mapboxConfigured()) {
            $mapboxOutcome = $this->geocodeMapbox($address);
            if ($mapboxOutcome['status'] === 'ok') {
                return $mapboxOutcome;
            }

            $nominatimOutcome = $this->geocodeNominatim($address);
            if ($nominatimOutcome['status'] === 'ok') {
                return $nominatimOutcome;
            }

            // A healthy provider's no-match is a real miss; only report an
            // outage when every provider failed to answer.
            if ($mapboxOutcome['status'] === 'missing' || $nominatimOutcome['status'] === 'missing') {
                return $this->outcome('missing', null);
            }

            return $this->outcome('unavailable', null);
        }

        return $this->geocodeNominatim($address);
    }

    private function mapboxConfigured(): bool
    {
        return config('geocoding.provider') === 'mapbox'
            && is_string(config('geocoding.mapbox.access_token'))
            && config('geocoding.mapbox.access_token') !== '';
    }

    /**
     * Keep provider caches separate so an old Nominatim failure cannot hide a
     * newly configured Mapbox provider (or vice versa).
     */
    private function cacheKey(string $key): string
    {
        return 'geocode:'.self::CACHE_VERSION.':'.($this->mapboxConfigured() ? 'mapbox' : 'nominatim').':'.md5($key);
    }

    /**
     * @return array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}
     */
    private function geocodeMapbox(string $address): array
    {
        $query = $this->normalizeQuery($address);

        try {
            $suggestions = $this->requestMapbox($this->mapboxParams(false, 5) + ['q' => $query]);
        } catch (ConnectionException|RequestException $e) {
            Log::warning('Mapbox geocoding failed', [
                'address' => $address,
                'error' => $e->getMessage(),
            ]);

            return $this->outcome('unavailable', null);
        }

        if ($suggestions === []) {
            $places = $this->searchBoxSuggestions($query);
            if ($places !== []) {
                $result = ['lat' => $places[0]['lat'], 'lng' => $places[0]['lng']];
                Log::info('Geocoded via Mapbox Search Box', [
                    'input' => $address,
                    'result' => $result,
                ]);

                return $this->outcome('ok', $result, false);
            }

            return $this->outcome('missing', null);
        }

        $precise = array_values(array_filter(
            $suggestions,
            fn (array $suggestion): bool => $suggestion['type'] === 'address',
        ));

        // A named park, venue, or building can geocode to the containing city.
        // Search Box still has POIs, so refine before accepting a city center.
        if ($precise === []) {
            $places = $this->searchBoxSuggestions($query);
            if ($places !== []) {
                $result = ['lat' => $places[0]['lat'], 'lng' => $places[0]['lng']];
                Log::info('Geocoded via Mapbox Search Box', [
                    'input' => $address,
                    'result' => $result,
                ]);

                return $this->outcome('ok', $result, false);
            }
        }

        $selected = $precise[0] ?? $suggestions[0];
        $result = ['lat' => $selected['lat'], 'lng' => $selected['lng']];
        Log::info('Geocoded via Mapbox', [
            'input' => $address,
            'result' => $result,
        ]);

        // Mapbox forbids caching temporary results. Permanent results require
        // billing, so only then may the normal 30-day cache apply.
        return $this->outcome('ok', $result, (bool) config('geocoding.mapbox.permanent', false));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{label: string, lat: float, lng: float, type: string}>
     */
    private function requestMapbox(array $params): array
    {
        $response = Http::timeout(6)
            ->withHeaders(['Accept' => 'application/json'])
            ->get((string) config('geocoding.mapbox.endpoint'), $params);

        // Rate limits, server errors, and bad credentials are all recoverable
        // by falling back to Nominatim rather than blaming the address.
        if ($response->status() === 429 || $response->clientError() || $response->serverError()) {
            $response->throw();
        }
        if (! $response->ok()) {
            return [];
        }

        $features = data_get($response->json(), 'features', []);
        if (! is_array($features)) {
            return [];
        }

        $suggestions = [];
        foreach ($features as $feature) {
            if (! is_array($feature)) {
                continue;
            }

            $lat = (float) (data_get($feature, 'properties.coordinates.latitude')
                ?? data_get($feature, 'geometry.coordinates.1', 0));
            $lng = (float) (data_get($feature, 'properties.coordinates.longitude')
                ?? data_get($feature, 'geometry.coordinates.0', 0));
            if ($lat === 0.0 && $lng === 0.0) {
                continue;
            }

            $name = trim((string) data_get($feature, 'properties.name', ''));
            $context = trim((string) data_get($feature, 'properties.place_formatted', ''));
            $fullAddress = trim((string) data_get($feature, 'properties.full_address', ''));
            $label = $fullAddress !== ''
                ? $fullAddress
                : trim($name.($context !== '' ? ', '.$context : ''));
            if ($label === '') {
                continue;
            }

            $type = (string) data_get($feature, 'properties.feature_type', 'address');
            $suggestions[] = [
                'label' => $label,
                'lat' => $lat,
                'lng' => $lng,
                'type' => $type !== '' ? $type : 'address',
            ];
        }

        return $suggestions;
    }

    /**
     * @return array<string, string|int>
     */
    private function mapboxParams(bool $autocomplete, int $limit): array
    {
        $params = [
            'access_token' => (string) config('geocoding.mapbox.access_token'),
            'autocomplete' => $autocomplete ? 'true' : 'false',
            'country' => config('geocoding.mapbox.country'),
            'language' => config('geocoding.mapbox.language'),
            'types' => config('geocoding.mapbox.types'),
            'limit' => $limit,
            'permanent' => config('geocoding.mapbox.permanent', false) ? 'true' : 'false',
            'proximity' => config('geocoding.mapbox.proximity'),
        ];

        return array_filter($params, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Mapbox limits q to 256 characters / 20 words and forbids semicolons.
     */
    private function normalizeQuery(string $query): string
    {
        $query = str_replace(';', ' ', trim($query));
        $words = preg_split('/\s+/', $query) ?: [];
        if (count($words) > 20) {
            $query = implode(' ', array_slice($words, 0, 20));
        }

        return mb_substr($query, 0, 256);
    }

    /**
     * Geocoding v6 dropped POI results. Search Box is used only for coarse
     * geocodes (a city or street with no house number) and must match the
     * query's distinctive words so an unrelated landmark is never substituted.
     *
     * @return list<array{label: string, lat: float, lng: float, type: string}>
     */
    private function searchBoxSuggestions(string $query): array
    {
        if (! config('geocoding.mapbox.searchbox.enabled', true)) {
            return [];
        }

        try {
            $response = Http::timeout(6)
                ->withHeaders(['Accept' => 'application/json'])
                ->get((string) config('geocoding.mapbox.searchbox.endpoint'), [
                    'access_token' => (string) config('geocoding.mapbox.access_token'),
                    'q' => $query,
                    'limit' => 5,
                    'country' => config('geocoding.mapbox.country'),
                    'language' => config('geocoding.mapbox.language'),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Mapbox Search Box lookup failed', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! $response->ok()) {
            return [];
        }

        $features = data_get($response->json(), 'features', []);
        if (! is_array($features)) {
            return [];
        }

        $tokens = $this->distinctiveTokens($query);
        $suggestions = [];
        foreach ($features as $feature) {
            if (! is_array($feature)) {
                continue;
            }

            $type = (string) data_get($feature, 'properties.feature_type', '');
            if (! in_array($type, ['poi', 'address'], true)) {
                continue;
            }

            $name = trim((string) data_get($feature, 'properties.name', ''));
            $context = trim((string) data_get($feature, 'properties.place_formatted', ''));
            $fullAddress = trim((string) data_get($feature, 'properties.full_address', ''));
            $label = $fullAddress !== ''
                ? $fullAddress
                : trim($name.($context !== '' ? ', '.$context : ''));
            if ($label === '' || ! $this->matchesTokens($tokens, $name.' '.$label)) {
                continue;
            }

            $lat = (float) (data_get($feature, 'properties.coordinates.latitude')
                ?? data_get($feature, 'geometry.coordinates.1', 0));
            $lng = (float) (data_get($feature, 'properties.coordinates.longitude')
                ?? data_get($feature, 'geometry.coordinates.0', 0));
            if ($lat === 0.0 && $lng === 0.0) {
                continue;
            }

            $suggestions[] = ['label' => $label, 'lat' => $lat, 'lng' => $lng, 'type' => $type];
        }

        return $suggestions;
    }

    /**
     * @return list<string>
     */
    private function distinctiveTokens(string $query): array
    {
        $stopWords = ['and', 'the', 'county', 'road', 'street', 'drive', 'highway', 'hwy'];
        $words = preg_split('/[^\pL\pN]+/u', mb_strtolower($query)) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            fn (string $word): bool => mb_strlen($word) >= 4 && ! in_array($word, $stopWords, true),
        )));
    }

    /**
     * @param  list<string>  $tokens
     */
    private function matchesTokens(array $tokens, string $label): bool
    {
        $label = mb_strtolower($label);
        $matches = 0;
        foreach ($tokens as $token) {
            if (str_contains($label, $token)) {
                $matches++;
            }
        }

        return $matches >= 2;
    }

    /**
     * Free-form query first (Nominatim handles complete US addresses well),
     * then the parsed street/city/state/postal fields as a fallback.
     *
     * @param  array{street: string|null, city: string|null, state: string|null, postalcode: string|null}  $structured
     * @return array{status: string, result: array{lat: float, lng: float}|null, cacheable: bool}
     */
    private function geocodeNominatim(string $address): array
    {
        $structured = $this->parseAddress($address);

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $result = $this->queryNominatim($address, $structured);
                if ($result !== null) {
                    Log::info('Geocoded via Nominatim', [
                        'input' => $address,
                        'structured' => $structured,
                        'result' => $result,
                    ]);

                    return $this->outcome('ok', $result);
                }

                return $this->outcome('missing', null);
            } catch (ConnectionException|RequestException $e) {
                Log::warning('Nominatim geocoding failed', [
                    'address' => $address,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($attempt < self::ATTEMPTS) {
                usleep(max(0, (int) config('geocoding.retry_delay_ms', self::RETRY_DELAY_MS)) * 1000);
            }
        }

        return $this->outcome('unavailable', null);
    }

    /**
     * @param  array{street: string|null, city: string|null, state: string|null, postalcode: string|null}  $structured
     */
    private function queryNominatim(string $address, array $structured): ?array
    {
        $base = [
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
            'countrycodes' => 'us',
        ];

        $result = $this->requestNominatim($base + ['q' => $address]);
        if ($result !== null) {
            return $result;
        }

        $fallback = $base;
        foreach (['street', 'city', 'state', 'postalcode'] as $field) {
            if ($structured[$field]) {
                $fallback[$field] = $structured[$field];
            }
        }
        if (count($fallback) === count($base)) {
            return null;
        }

        return $this->requestNominatim($fallback);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{lat: float, lng: float}|null
     */
    private function requestNominatim(array $params): ?array
    {
        $response = Http::timeout(6)
            ->withHeaders([
                'User-Agent' => 'CivicRide/1.0 ('.config('app.url').')',
                'Accept' => 'application/json',
            ])
            ->get(self::NOMINATIM_URL, $params);

        // Rate limiting / server errors are transient — throw so the caller
        // retries instead of recording the address as unfindable.
        if ($response->status() === 429 || $response->serverError()) {
            $response->throw();
        }
        if (! $response->ok()) {
            Log::warning('Nominatim returned an unexpected status', [
                'status' => $response->status(),
                'params' => $params,
            ]);

            return null;
        }

        $data = $response->json();
        if (! is_array($data) || count($data) === 0) {
            return null;
        }

        $first = $data[0];

        return [
            'lat' => (float) ($first['lat'] ?? 0),
            'lng' => (float) ($first['lon'] ?? 0),
        ];
    }

    /**
     * Parse address into street, city, state, postalcode components.
     * The state must be matched BEFORE it is stripped from the string — the
     * previous implementation removed it first, so `city` was always null and
     * the street ended up containing the city with a trailing comma.
     *
     * @return array{street: string|null, city: string|null, state: string|null, postalcode: string|null}
     */
    private function parseAddress(string $address): array
    {
        $result = [
            'street' => null,
            'city' => null,
            'state' => null,
            'postalcode' => null,
        ];

        // Extract ZIP code
        if (preg_match('/\b(\d{5}(?:-\d{4})?)\b/', $address, $m)) {
            $result['postalcode'] = $m[1];
            $address = str_replace($m[0], '', $address);
        }
        $address = preg_replace('/\s+/', ' ', trim($address)) ?? $address;

        // Extract a real US state abbreviation (case-insensitive, with or
        // without a trailing comma), remembering where it appeared.
        if (preg_match('/\b([A-Za-z]{2})\b/i', $address, $m, PREG_OFFSET_CAPTURE)
            && in_array(strtoupper($m[1][0]), self::US_STATES, true)) {
            $result['state'] = strtoupper($m[1][0]);
            $beforeState = substr($address, 0, $m[0][1]);
            $address = trim(substr($address, $m[0][1] + strlen($m[0][0])));

            $parts = array_values(array_filter(
                array_map('trim', explode(',', $beforeState)),
                fn (string $part): bool => $part !== '',
            ));
            if (count($parts) >= 2) {
                $result['city'] = array_pop($parts);
                $result['street'] = implode(', ', $parts);
            } elseif (count($parts) === 1) {
                $result['city'] = $parts[0];
            }
        }

        if ($result['street'] === null) {
            $street = trim($address, " \t\n\r\0\x0B,");
            $result['street'] = $street !== '' ? $street : null;
        }

        return $result;
    }
}
