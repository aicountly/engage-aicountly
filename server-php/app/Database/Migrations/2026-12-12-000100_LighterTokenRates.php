<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Credits per token, ten times lighter, and an Ultra tier (owner's decision, 12 Dec 2026).
 *
 *   tier     models (examples)        was       is
 *   low      GPT mini, Gemini Flash   1x        0.1x
 *   medium   Luna, Sonnet             10x       1x
 *   high     Opus                     25x       2.5x
 *   ultra    Fable, GPT Astra         —         10x
 *
 * For calls made from now on. Nothing already charged is touched: every ledger entry in AI Pulse
 * keeps the rate it was charged at, balances are not converted, and the price of a credit stays.
 *
 * A rate staff have set beats a tier, so changing the tiers alone would leave every priced model
 * on the old scale. Each ACTIVE rate is therefore replaced the way staff would do it — the old one
 * retired, a new one opened with a note naming it — because a rate that has priced usage is never
 * edited (engage_token_rates_guard). A draft, which has priced nothing, is changed in place: left
 * alone, activating it later would bring the old scale back. The new figure is the one above for
 * the model families the owner named, whatever it was before, and a tenth of the old one for
 * anything else (a provider default at 12x becomes 1.2x). 0x stays free.
 *
 * AI Pulse gets the new card from the next engage:token-rates-push (hourly, at :11).
 */
class LighterTokenRates extends Migration
{
    private const OLD_TIERS = ['low' => 10000, 'medium' => 100000, 'high' => 250000];
    private const NEW_TIERS = ['low' => 1000, 'medium' => 10000, 'high' => 25000, 'ultra' => 100000];

    private const NOTE = 'Credit rates made ten times lighter, 12 Dec 2026 (owner\'s decision).';

    public function up(): void
    {
        $db = $this->db;
        $db->transException(true)->transStart();

        $db->query(
            'UPDATE engage_settings SET value_json = ?, description = ?, updated_at = CURRENT_TIMESTAMP WHERE key = ?',
            [
                json_encode(self::newTiers($this->savedTiers())),
                'Multiplier in basis points of 1x used when a model has no rate of its own, by the tier Console gives it: low 0.1x, medium 1x, high 2.5x, ultra 10x.',
                'token_tier_fallback_bp',
            ]
        );

        foreach ($db->query("SELECT * FROM engage_token_rates WHERE status = 'draft' ORDER BY id FOR UPDATE")->getResultArray() as $r) {
            $bp = self::newRate($r['model_key'], (int) $r['multiplier_bp']);
            $db->query(
                'UPDATE engage_token_rates SET multiplier_bp = ?, label = ?, notes = ?, version = version + 1, updated_at = NOW() WHERE id = ?',
                [$bp, self::label($r, $bp), self::note($r, 'Was ' . self::x((int) $r['multiplier_bp']) . '.'), $r['id']]
            );
        }

        // An active rate whose window has closed prices nothing: it has no successor and stays as it is.
        $live = $db->query(
            "SELECT * FROM engage_token_rates
              WHERE status = 'active' AND (effective_to IS NULL OR effective_to > NOW()) ORDER BY id FOR UPDATE"
        )->getResultArray();
        foreach ($live as $r) {
            $old = (int) $r['multiplier_bp'];
            $bp = self::newRate($r['model_key'], $old);
            if ($bp === $old) {
                continue;
            }
            $db->query(
                "UPDATE engage_token_rates
                    SET status = 'retired', retired_at = NOW(), version = version + 1, updated_at = NOW(),
                        effective_to = GREATEST(NOW(), COALESCE(effective_from, NOW()) + INTERVAL '1 microsecond')
                  WHERE id = ?",
                [$r['id']]
            );
            $ref = 'TKR-' . str_pad((string) $db->query("SELECT nextval('engage_token_rate_ref_seq') AS n")->getRow()->n, 6, '0', STR_PAD_LEFT);
            // The old window, so a rate set to start or to end on a date still does. No staff member is named
            // as its author or approver: nobody approved this figure on the screen, the note says where it came from.
            $db->query(
                "INSERT INTO engage_token_rates
                    (rate_ref, provider_code, model_key, multiplier_bp, label, notes, effective_from, effective_to,
                     status, approved_at)
                 VALUES (?, ?, ?, ?, ?, ?, GREATEST(NOW(), ?::timestamptz), ?::timestamptz, 'active', NOW())",
                [
                    $ref, $r['provider_code'], $r['model_key'], $bp, self::label($r, $bp),
                    self::note($r, "Replaces {$r['rate_ref']}, " . self::x($old) . '.'),
                    $r['effective_from'], $r['effective_to'],
                ]
            );
        }

        $db->transComplete();
    }

    /**
     * The tiers go back; the rates do not. What replaced them has priced real usage, and which to
     * bring back is a decision for the Token conversions screen, where the retired ones are listed.
     */
    public function down(): void
    {
        $this->db->query('UPDATE engage_settings SET value_json = ?, updated_at = CURRENT_TIMESTAMP WHERE key = ?',
            [json_encode(self::OLD_TIERS), 'token_tier_fallback_bp']);
    }

    /** @return array<string,int> */
    private function savedTiers(): array
    {
        $row = $this->db->query("SELECT value_json FROM engage_settings WHERE key = 'token_tier_fallback_bp'")->getRowArray();
        $saved = json_decode((string) ($row['value_json'] ?? ''), true);

        return array_map('intval', is_array($saved) ? $saved : []) + self::OLD_TIERS;
    }

    /**
     * A tier nobody changed takes the new figure; one staff had set keeps its place on the lighter scale.
     *
     * @param array<string,int> $saved
     * @return array<string,int>
     */
    private static function newTiers(array $saved): array
    {
        $out = [];
        foreach (self::NEW_TIERS as $tier => $bp) {
            $was = $saved[$tier] ?? null;
            $out[$tier] = $was === null || $was <= 0 || $was === (self::OLD_TIERS[$tier] ?? null) ? $bp : self::tenth($was);
        }

        return $out;
    }

    /** The owner's figure for a family they named, else a tenth of the old rate. The same families as Console migration 095. */
    private static function newRate(?string $model, int $old): int
    {
        if ($old === 0) {
            return 0;
        }
        $tier = match (1) {
            preg_match('/fable|astra/i', (string) $model)                           => 'ultra',
            preg_match('/(^|[^a-z])mini([^a-z]|$)|gemini.*flash/i', (string) $model) => 'low',
            preg_match('/sonnet|luna/i', (string) $model)                           => 'medium',
            preg_match('/opus/i', (string) $model)                                  => 'high',
            default                                                                 => null,
        };

        return $tier !== null ? self::NEW_TIERS[$tier] : self::tenth($old);
    }

    private static function tenth(int $bp): int
    {
        return max(1, intdiv($bp + 5, 10));
    }

    /** "Sonnet 5 at 10x" would be wrong beside 1x, so a label that spells the old rate gets the new one. */
    private static function label(array $r, int $bp): string
    {
        $old = preg_quote(rtrim(self::x((int) $r['multiplier_bp']), 'x'), '/');

        return mb_substr((string) preg_replace('/(?<![\d.])' . $old . '(\s?)([x×])(?!\w)/iu', self::num($bp) . '$1$2', (string) $r['label']), 0, 120);
    }

    private static function note(array $r, string $what): string
    {
        return trim(trim((string) ($r['notes'] ?? '')) . "\n" . self::NOTE . ' ' . $what);
    }

    private static function num(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 10000, 4, '.', ''), '0'), '.');
    }

    private static function x(int $bp): string
    {
        return self::num($bp) . 'x';
    }
}
