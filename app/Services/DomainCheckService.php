<?php

namespace App\Services;

use App\Support\PublicHttpUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DomainCheckService
{
    /**
     * Check domain availability using DNS and RDAP with short, confidence-based
     * cache windows. An explicit refresh bypasses the cache.
     *
     * @return array{domain: string, available: bool|null, status: string, checked_at: string}
     */
    public function check(string $domain, bool $forceRefresh = false): array
    {
        $domain = strtolower(trim($domain));

        if (! $this->isValidPublicDomain($domain)) {
            return [
                'domain' => substr($domain, 0, 253),
                'available' => null,
                'status' => 'invalid',
                'checked_at' => now()->toIso8601String(),
            ];
        }

        $cacheKey = 'domain_check:v4:'.$domain;

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        } else {
            $cached = Cache::get($cacheKey);

            if (is_array($cached) && isset($cached['status'], $cached['checked_at'])) {
                return $cached;
            }
        }

        if ($this->hasDnsRecords($domain)) {
            $result = [
                'domain' => $domain,
                'available' => false,
                'status' => 'taken',
                'checked_at' => now()->toIso8601String(),
            ];
        } else {
            // A short RDAP request avoids blocking shared-hosting PHP workers.
            $rdap = $this->checkRdap($domain);

            $result = match ($rdap) {
                true => [
                    'domain' => $domain,
                    'available' => false,
                    'status' => 'taken',
                    'checked_at' => now()->toIso8601String(),
                ],
                false => [
                    'domain' => $domain,
                    'available' => true,
                    'status' => 'available',
                    'checked_at' => now()->toIso8601String(),
                ],
                default => [
                    'domain' => $domain,
                    'available' => null,
                    'status' => 'unknown',
                    'checked_at' => now()->toIso8601String(),
                ],
            };
        }

        // Available results change quickly; unknown results should be retried
        // soon. Registered domains are less volatile, but are still rechecked.
        $cacheMinutes = match ($result['status']) {
            'available' => 5,
            'taken' => 60,
            default => 2,
        };

        Cache::put($cacheKey, $result, now()->addMinutes($cacheMinutes));

        return $result;
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, array{domain: string, available: bool|null, status: string, checked_at: string}>
     */
    public function checkMany(array $domains): array
    {
        $out = [];
        foreach (array_slice($domains, 0, 10) as $domain) {
            try {
                $out[$domain] = $this->check($domain);
            } catch (\Throwable $e) {
                Log::debug('Domain check error '.$domain.': '.$e->getMessage());
                $out[$domain] = [
                    'domain' => $domain,
                    'available' => null,
                    'status' => 'unknown',
                    'checked_at' => now()->toIso8601String(),
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public function affiliateLinks(string $domain): array
    {
        $domain = strtolower(trim($domain));

        return [
            'namecheap' => url('/go/namecheap?domain='.rawurlencode($domain)),
            'porkbun' => url('/go/porkbun?domain='.rawurlencode($domain)),
            'godaddy' => url('/go/godaddy?domain='.rawurlencode($domain)),
        ];
    }

    protected function isValidPublicDomain(string $domain): bool
    {
        if (strlen($domain) > 253
            || ! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $domain)
        ) {
            return false;
        }

        $reservedTlds = ['local', 'internal', 'localhost', 'test', 'example', 'invalid', 'onion', 'home', 'lan'];
        $tld = strtolower(substr(strrchr($domain, '.') ?: '', 1));

        return $tld !== '' && ! in_array($tld, $reservedTlds, true);
    }

    protected function hasDnsRecords(string $domain): bool
    {
        try {
            $ip = @gethostbyname($domain);
            if ($ip && $ip !== $domain && filter_var($ip, FILTER_VALIDATE_IP)) {
                return true;
            }

            // Only A/NS — skip slow multi-type scans
            if (function_exists('dns_get_record')) {
                $a = @dns_get_record($domain, DNS_A | DNS_AAAA);
                if (! empty($a)) {
                    return true;
                }
                $ns = @dns_get_record($domain, DNS_NS);
                if (! empty($ns)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::debug('DNS check error for '.$domain.': '.$e->getMessage());
        }

        return false;
    }

    /**
     * @return bool|null true = registered, false = not found, null = unknown
     */
    protected function checkRdap(string $domain): ?bool
    {
        $tld = $this->extractTld($domain);
        $endpoints = $this->rdapEndpoints($tld);

        // One endpoint only, very short timeout for shared hosting
        $base = $endpoints[0] ?? null;
        if (! $base) {
            return null;
        }

        try {
            $url = rtrim($base, '/').'/domain/'.rawurlencode($domain);
            $response = Http::timeout(1.8)
                ->connectTimeout(1.2)
                ->withOptions(array_merge(
                    // RDAP endpoints are fixed, trusted providers. Do not follow
                    // redirects: each hop would need its own DNS validation and
                    // CURLOPT_RESOLVE pin before any connection is attempted.
                    ['allow_redirects' => false, 'stream' => true],
                    PublicHttpUrl::safeRequestOptions($url)
                ))
                ->withHeaders(['Accept' => 'application/rdap+json, application/json'])
                ->get($url);

            $stream = $response->toPsrResponse()->getBody();
            if ($response->status() === 404) {
                $stream->close();

                return false;
            }

            if ($response->successful()) {
                $body = json_decode($stream->read(65536), true);
                $stream->close();
                if (is_array($body) && (
                    isset($body['objectClassName'])
                    || isset($body['ldhName'])
                    || isset($body['handle'])
                )) {
                    return true;
                }
            } else {
                $stream->close();
            }
        } catch (\Throwable $e) {
            Log::debug('RDAP check failed for '.$domain.': '.$e->getMessage());
        }

        return null;
    }

    protected function extractTld(string $domain): string
    {
        $parts = explode('.', $domain);

        return strtolower(end($parts) ?: '');
    }

    /** @return list<string> */
    protected function rdapEndpoints(string $tld): array
    {
        $map = [
            'com' => ['https://rdap.verisign.com/com/v1'],
            'net' => ['https://rdap.verisign.com/net/v1'],
            'org' => ['https://rdap.publicinterestregistry.org/rdap'],
            'io' => ['https://rdap.nic.io'],
            'dev' => ['https://rdap.nic.google'],
            'app' => ['https://rdap.nic.google'],
            'co' => ['https://rdap.nic.co'],
            'ai' => ['https://rdap.nic.ai'],
        ];

        return $map[$tld] ?? ['https://rdap.org'];
    }
}
