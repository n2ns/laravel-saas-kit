<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteAccessAnalytics;
use App\Models\SiteEventDailyStat;
use App\Models\SiteVisitDailyStat;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SiteAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('User-Agent', 'Mozilla/5.0');
    }

    public function test_visits_are_counted_per_country(): void
    {
        foreach (['US', 'DE', 'DE', 'DE'] as $country) {
            $this->get('/about', ['CF-IPCountry' => $country])->assertOk();
        }

        $views = SiteVisitDailyStat::where('path', '/about')->pluck('views', 'country_code')->map(fn ($count): int => (int) $count);
        $this->assertEquals(['US' => 1, 'DE' => 3], $views->all());

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(SiteAccessAnalytics::class)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['views'] === 4);
    }

    public function test_repeated_visits_are_added_to_the_same_daily_row(): void
    {
        $this->get('/about')->assertOk();
        $this->get('/about')->assertOk();

        $this->assertSame(2, (int) SiteVisitDailyStat::where('path', '/about')->sole()->views);
    }

    public function test_redirect_to_login_is_not_a_visit(): void
    {
        $this->get('/dashboard')->assertRedirect();

        $this->assertDatabaseCount('site_visit_daily_stats', 0);
    }

    public function test_referrers_are_matched_by_domain(): void
    {
        $expected = [
            'https://www.microsoft.com/' => 'referral',
            'https://netflix.com/' => 'referral',
            'https://dropbox.com/' => 'referral',
            'https://t.co/abc' => 'social',
            'https://m.facebook.com/' => 'social',
            'https://www.google.co.uk/' => 'search',
            'https://www.bing.com/' => 'search',
        ];

        foreach ($expected as $referrer => $sourceType) {
            DB::table('site_visit_daily_stats')->delete();
            $this->get('/about', ['Referer' => $referrer])->assertOk();

            $this->assertSame($sourceType, SiteVisitDailyStat::sole()->source_type, $referrer);
        }
    }

    public function test_site_events_are_counted_and_rate_limited(): void
    {
        $event = ['event_name' => 'click', 'event_type' => 'interaction', 'path' => '/about'];

        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/site-events', $event)->assertNoContent();
        }

        $this->postJson('/site-events', $event)->assertTooManyRequests();
        $this->assertSame(120, (int) SiteEventDailyStat::sole()->events);
    }

    public function test_home_page_loads_homepage_products_once(): void
    {
        $this->seed(ReferenceDataSeeder::class);
        DB::enableQueryLog();

        $this->get('/')->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'homepage_sort_order IS NULL'));
        $this->assertCount(1, $queries);
    }

    public function test_product_listing_pages_load(): void
    {
        $this->seed(ReferenceDataSeeder::class);

        $this->get('/products')->assertOk()->assertSee('Starter Product');
        $this->get('/get-started')->assertOk()->assertSee('Starter Product');
    }
}
