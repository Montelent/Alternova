<?php

namespace Tests\Feature;

use App\Services\DomainCheckService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DomainCheckServiceCachingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();
    }

    public function test_available_domain_checks_are_cached_for_five_minutes_then_refreshed(): void
    {
        $service = $this->fakeChecker(rdap: false);
        $service->check('short-cache-window-example.com');
        $service->check('short-cache-window-example.com');

        $this->assertSame(1, $service->rdapChecks);

        $this->travel(6)->minutes();
        $service->check('short-cache-window-example.com');

        $this->assertSame(2, $service->rdapChecks);
    }

    public function test_taken_domain_checks_are_cached_for_sixty_minutes(): void
    {
        $service = $this->fakeChecker(dns: true);
        $service->check('taken-cache-window-example.com');
        $service->check('taken-cache-window-example.com');

        $this->assertSame(1, $service->dnsChecks);

        $this->travel(61)->minutes();
        $service->check('taken-cache-window-example.com');

        $this->assertSame(2, $service->dnsChecks);
    }

    public function test_unknown_domain_checks_are_retried_after_two_minutes(): void
    {
        $service = $this->fakeChecker(rdap: null);
        $service->check('unknown-cache-window-example.com');
        $service->check('unknown-cache-window-example.com');

        $this->assertSame(1, $service->rdapChecks);

        $this->travel(3)->minutes();
        $service->check('unknown-cache-window-example.com');

        $this->assertSame(2, $service->rdapChecks);
    }

    public function test_manual_refresh_bypasses_a_valid_cached_result(): void
    {
        $service = $this->fakeChecker(rdap: false);
        $service->check('manual-refresh-example.com');
        $service->check('manual-refresh-example.com', forceRefresh: true);

        $this->assertSame(2, $service->rdapChecks);
    }

    private function fakeChecker(bool $dns = false, ?bool $rdap = false): DomainCheckService
    {
        return new class($dns, $rdap) extends DomainCheckService {
            public int $dnsChecks = 0;

            public int $rdapChecks = 0;

            public function __construct(
                private bool $hasDns,
                private ?bool $rdapResult
            ) {}

            protected function hasDnsRecords(string $domain): bool
            {
                $this->dnsChecks++;

                return $this->hasDns;
            }

            protected function checkRdap(string $domain): ?bool
            {
                $this->rdapChecks++;

                return $this->rdapResult;
            }
        };
    }
}
