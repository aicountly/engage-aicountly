<?php

namespace Tests\Feature;

use App\Database\Migrations\LighterTokenRates;
use Tests\Support\LicensingTestCase;

/**
 * Migration 2026-12-12-000100: every rate ten times lighter, as production holds them — rates staff
 * activated, drafts, a provider default, and a tier table nobody may have touched.
 */
final class LighterTokenRatesTest extends LicensingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-12-000100_LighterTokenRates.php';
        $this->tiers(['low' => 10000, 'medium' => 100000, 'high' => 250000]);
    }

    public function testEachActiveRateIsRetiredAndReplaced(): void
    {
        $this->rate('TKR-900001', 'anthropic', 'claude-sonnet-5-5', 100000, 'Sonnet 5.5 at 10x');
        $this->rate('TKR-900002', 'anthropic', 'claude-opus-5-5', 250000, 'Opus 5.5');
        $this->rate('TKR-900003', 'anthropic', 'claude-fable-5-2', 250000, 'Fable 5.2');
        $this->rate('TKR-900004', 'openai', 'gpt-6-astra', 100000, 'Astra');
        $this->rate('TKR-900005', 'openai', 'gpt-6-luna', 10000, 'Luna');
        $this->rate('TKR-900006', 'openai', 'gpt-6-mini', 10000, 'Mini');
        $this->rate('TKR-900007', 'google', 'gemini-3.7-flash', 10000, 'Flash');
        $this->rate('TKR-900008', 'google', 'gemini-3-pro', 150000, 'Gemini Pro 15×');
        $this->rate('TKR-900009', 'openai', null, 120000, 'OpenAI, anything, at 12x');
        $this->rate('TKR-900010', 'mistral', 'free-one', 0, 'Free');

        $this->up();

        $this->assertSame([
            'anthropic|claude-fable-5-2'  => [100000, 'Fable 5.2'],
            'anthropic|claude-opus-5-5'   => [25000, 'Opus 5.5'],
            'anthropic|claude-sonnet-5-5' => [10000, 'Sonnet 5.5 at 1x'],
            'google|gemini-3-pro'         => [15000, 'Gemini Pro 1.5×'],
            'google|gemini-3.7-flash'     => [1000, 'Flash'],
            'mistral|free-one'            => [0, 'Free'],
            'openai|*'                    => [12000, 'OpenAI, anything, at 1.2x'],
            'openai|gpt-6-astra'          => [100000, 'Astra'],
            'openai|gpt-6-luna'           => [10000, 'Luna'],
            'openai|gpt-6-mini'           => [1000, 'Mini'],
        ], $this->live());

        // The history: what priced past calls is as it was, only retired.
        $old = $this->row('TKR-900001');
        $this->assertSame(['retired', 100000, 'Sonnet 5.5 at 10x'], [$old['status'], (int) $old['multiplier_bp'], $old['label']]);
        $new = $this->db()->query("SELECT * FROM engage_token_rates WHERE model_key = 'claude-sonnet-5-5' AND status = 'active'")->getRowArray();
        $this->assertStringContainsString('Replaces TKR-900001, 10x.', $new['notes']);
        // One already on its new figure is not replaced by itself.
        $this->assertSame('active', $this->row('TKR-900005')['status']);
        $this->assertSame('active', $this->row('TKR-900004')['status']);
    }

    public function testADraftIsChangedInPlaceSoActivatingItDoesNotBringTheOldScaleBack(): void
    {
        $this->rate('TKR-900011', 'anthropic', 'claude-opus-5-5', 250000, 'Opus at 25x', 'draft');

        $this->up();

        $r = $this->row('TKR-900011');
        $this->assertSame(['draft', 25000, 'Opus at 2.5x'], [$r['status'], (int) $r['multiplier_bp'], $r['label']]);
        $this->assertStringContainsString('Was 25x.', $r['notes']);
    }

    public function testAFutureRateKeepsItsDatesAndAClosedOneIsLeftAlone(): void
    {
        $this->rate('TKR-900012', 'google', 'gemini-3-pro', 150000, 'From next month', 'active', "NOW() + INTERVAL '30 days'", "NOW() + INTERVAL '60 days'");
        $this->rate('TKR-900013', 'google', 'gemini-2-pro', 150000, 'Ended', 'active', "NOW() - INTERVAL '60 days'", "NOW() - INTERVAL '30 days'");

        $this->up();

        $new = $this->db()->query(
            "SELECT multiplier_bp, effective_from > NOW() + INTERVAL '29 days' AS later, effective_to > NOW() + INTERVAL '59 days' AS ends
               FROM engage_token_rates WHERE model_key = 'gemini-3-pro' AND status = 'active'"
        )->getRowArray();
        $this->assertSame([15000, 't', 't'], [(int) $new['multiplier_bp'], $new['later'], $new['ends']]);
        $this->assertSame(['active', 150000], [$this->row('TKR-900013')['status'], (int) $this->row('TKR-900013')['multiplier_bp']]);
    }

    public function testTheTiersTakeTheNewFiguresAndOneStaffHadSetIsScaled(): void
    {
        $this->up();
        $this->assertSame(['low' => 1000, 'medium' => 10000, 'high' => 25000, 'ultra' => 100000], $this->savedTiers());

        $this->tiers(['low' => 10000, 'medium' => 80000, 'high' => 250000]);
        $this->up();
        $this->assertSame(['low' => 1000, 'medium' => 8000, 'high' => 25000, 'ultra' => 100000], $this->savedTiers());
    }

    private function up(): void
    {
        (new LighterTokenRates(\Config\Database::forge('tests')))->up();
    }

    private function rate(string $ref, string $provider, ?string $model, int $bp, string $label, string $status = 'active', string $from = "NOW() - INTERVAL '1 day'", string $to = 'NULL'): void
    {
        $this->db()->query(
            "INSERT INTO engage_token_rates (rate_ref, provider_code, model_key, multiplier_bp, label, status, approved_at, effective_from, effective_to)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), {$from}, {$to})",
            [$ref, $provider, $model, $bp, $label, $status]
        );
    }

    /** @return array<string, array{int, string}> */
    private function live(): array
    {
        $out = [];
        foreach ($this->db()->query("SELECT * FROM engage_token_rates WHERE status = 'active'")->getResultArray() as $r) {
            $out[$r['provider_code'] . '|' . ($r['model_key'] ?? '*')] = [(int) $r['multiplier_bp'], $r['label']];
        }
        ksort($out);

        return $out;
    }

    private function row(string $ref): array
    {
        return $this->db()->query('SELECT * FROM engage_token_rates WHERE rate_ref = ?', [$ref])->getRowArray();
    }

    private function tiers(array $bp): void
    {
        $this->db()->query("UPDATE engage_settings SET value_json = ? WHERE key = 'token_tier_fallback_bp'", [json_encode($bp)]);
    }

    private function savedTiers(): array
    {
        $tiers = json_decode($this->db()->query("SELECT value_json FROM engage_settings WHERE key = 'token_tier_fallback_bp'")->getRow()->value_json, true);

        return ['low' => $tiers['low'], 'medium' => $tiers['medium'], 'high' => $tiers['high'], 'ultra' => $tiers['ultra']];
    }
}
