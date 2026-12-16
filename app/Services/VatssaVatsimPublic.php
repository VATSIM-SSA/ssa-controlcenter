<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * VATSSA: one member's public VATSIM record, for Query user. The same data anyone can read
 * at api.vatsim.net/v2/members/{cid}. Each answer is kept 10 minutes, and nothing is asked
 * while VATSIM has told CC to wait: the limit (about 10 calls a minute) is shared by the
 * whole server.
 */
class VatssaVatsimPublic
{
    private const API = 'https://api.vatsim.net/v2';

    private const USER_AGENT = 'VATSSA-ControlCenter/1.0 (+https://vatssa.com)';

    public const CACHE_SECONDS = 600;

    public const PILOT_RATINGS = [0 => 'P0', 1 => 'PPL', 3 => 'IR', 7 => 'CMEL', 15 => 'ATPL', 31 => 'FI', 63 => 'FE'];

    public const MILITARY_RATINGS = [0 => 'M0', 1 => 'M1', 3 => 'M2', 7 => 'M3', 15 => 'M4'];

    public function __construct(private VatssaVatsimFacts $facts) {}

    /**
     * @return array{status: 'found'|'missing'|'wait'|'error', member?: array<string, mixed>, fetched_at?: string}
     */
    public function lookup(int $cid): array
    {
        $key = "vatssa:vatsim-public:{$cid}";
        if ($cached = Cache::get($key)) {
            return $cached;
        }
        if ($this->facts->held()) {
            return ['status' => 'wait'];
        }

        try {
            $response = Http::withUserAgent(self::USER_AGENT)->acceptJson()->timeout(10)->get(self::API . "/members/{$cid}");
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'error'];
        }
        $this->facts->noteWait($response);
        if ($response->status() === 429) {
            return ['status' => 'wait'];
        }

        if ($response->status() === 404 && is_string($detail = $response->json('detail')) && rtrim($detail, '.') === 'Not Found') {
            $result = ['status' => 'missing', 'fetched_at' => now()->toIso8601String()];
        } else {
            $body = $response->successful() ? $response->json() : null;
            if (! is_array($body) || (int) ($body['id'] ?? 0) !== $cid) {
                return ['status' => 'error'];
            }
            $result = ['status' => 'found', 'member' => self::shape($body), 'fetched_at' => now()->toIso8601String()];
        }
        Cache::put($key, $result, self::CACHE_SECONDS);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function shape(array $body): array
    {
        $rating = is_numeric($body['rating'] ?? null) ? VatsimRating::tryFrom((int) $body['rating']) : null;

        return [
            'cid' => (int) $body['id'],
            'region' => $body['region_id'] ?? null,
            'division' => $body['division_id'] ?? null,
            'subdivision' => $body['subdivision_id'] ?? null,
            'rating' => $rating?->name ?? (isset($body['rating']) ? (string) $body['rating'] : null),
            'pilot_rating' => self::PILOT_RATINGS[(int) ($body['pilotrating'] ?? -1)] ?? (isset($body['pilotrating']) ? (string) $body['pilotrating'] : null),
            'military_rating' => self::MILITARY_RATINGS[(int) ($body['militaryrating'] ?? -1)] ?? (isset($body['militaryrating']) ? (string) $body['militaryrating'] : null),
            'suspended_until' => $body['susp_date'] ?? null,
            'registered' => $body['reg_date'] ?? null,
            'last_rating_change' => $body['lastratingchange'] ?? null,
        ];
    }
}
