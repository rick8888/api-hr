<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Services\Currency\BccRatesException;
use App\Application\Services\Currency\BccRatesParser;
use App\Domain\Currency\Models\ExchangeRate;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 1.7 : taux officiels BCC récupérés automatiquement chaque jour.
 * La page de test est un extrait de la vraie page « Cours de change » (16/12/2026).
 */
class BccExchangeRateImportTest extends TestCase
{
    use RefreshDatabase;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->page = (string) file_get_contents(base_path('tests/Fixtures/bcc-cours-de-change.html'));
        config(['services.bcc.rates_url' => 'https://bcc.test/cours-de-change', 'services.bcc.currencies' => 'USD,EUR']);
    }

    private function officialRate(string $currency, string $date): ?ExchangeRate
    {
        return ExchangeRate::query()
            ->whereNull('company_id')
            ->where('base_currency', $currency)
            ->where('quote_currency', 'CDF')
            ->whereDate('rate_date', $date)
            ->first();
    }

    public function test_parser_reads_date_and_mid_buy_sell_rates(): void
    {
        $parsed = app(BccRatesParser::class)->parse($this->page);

        $this->assertSame('2026-12-16', $parsed['date']);
        $this->assertCount(21, $parsed['rates']);
        $this->assertSame(['mid' => 2256.54, 'buy' => 2205.65, 'sell' => 2307.43], $parsed['rates']['USD']);
        $this->assertSame(2420.57, $parsed['rates']['EUR']['mid']);
    }

    public function test_parser_refuses_a_page_without_rates_or_date(): void
    {
        $this->expectException(BccRatesException::class);
        app(BccRatesParser::class)->parse('<html><body><p>Maintenance</p></body></html>');
    }

    public function test_command_stores_official_rates_once_per_day(): void
    {
        Http::fake(['bcc.test/*' => Http::response($this->page)]);

        $this->artisan('hr:fetch-bcc-rates')->assertSuccessful();
        $this->artisan('hr:fetch-bcc-rates')->assertSuccessful();

        $usd = $this->officialRate('USD', '2026-12-16');
        $this->assertNotNull($usd);
        $this->assertEqualsWithDelta(2256.54, (float) $usd->rate, 0.0001);
        $this->assertSame('BCC', $usd->source);
        $this->assertNotNull($this->officialRate('EUR', '2026-12-16'));
        $this->assertSame(2, ExchangeRate::query()->whereNull('company_id')->where('source', 'BCC')->whereDate('rate_date', '2026-12-16')->count());
    }

    public function test_dry_run_saves_nothing_and_unreachable_page_fails(): void
    {
        Http::fake(['bcc.test/*' => Http::sequence()->push($this->page)->push('Erreur', 503)->push('Erreur', 503)->push('Erreur', 503)]);

        $this->artisan('hr:fetch-bcc-rates --dry-run')->assertSuccessful();
        $this->assertNull($this->officialRate('USD', '2026-12-16'));

        $this->artisan('hr:fetch-bcc-rates')->assertFailed();
    }

    public function test_rate_far_from_the_previous_one_is_not_stored(): void
    {
        ExchangeRate::query()->create([
            'company_id' => null,
            'base_currency' => 'USD',
            'quote_currency' => 'CDF',
            'rate' => 1500,
            'rate_date' => '2026-12-15',
            'source' => 'BCC',
        ]);
        Http::fake(['bcc.test/*' => Http::response($this->page)]);

        $this->artisan('hr:fetch-bcc-rates --currencies=USD')->assertFailed();
        $this->assertNull($this->officialRate('USD', '2026-12-16'));
    }

    public function test_only_super_admin_can_trigger_the_import_from_the_api(): void
    {
        Http::fake(['bcc.test/*' => Http::response($this->page)]);

        $admin = User::query()->where('email', 'admin@bravorh.com')->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/exchange-rates/fetch-bcc')
            ->assertForbidden();

        $super = User::query()->where('role', 'super_admin')->firstOrFail();
        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/exchange-rates/fetch-bcc')
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-16')
            ->assertJsonPath('data.saved.0.currency', 'USD');

        $this->assertNotNull($this->officialRate('USD', '2026-12-16'));
    }
}
