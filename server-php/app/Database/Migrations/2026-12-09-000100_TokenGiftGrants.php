<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Gift credits (docs/TOKEN_CONVERSIONS.md §10.5). Additive.
 *
 *   engage_token_grants.origin   voucher | purchase | goodwill | gift
 *
 * A gift is AI credit staff give a customer — for their whole workspace or for one company — that AI Pulse keeps in
 * its own bucket: spent after the customer's paid credits and before the free daily quota. It travels through the
 * same outbox as every other grant (engage:token-grants-push) but to its own Pulse path, so it can never be filed as
 * paid credit by a Pulse that does not know gifts yet.
 */
class TokenGiftGrants extends Migration
{
    public function up(): void
    {
        $db = $this->db;
        $db->query('ALTER TABLE engage_token_grants DROP CONSTRAINT IF EXISTS engage_token_grants_origin_chk');
        $db->query("ALTER TABLE engage_token_grants ADD CONSTRAINT engage_token_grants_origin_chk
            CHECK (origin IN ('voucher','purchase','goodwill','gift'))");
        $db->query("CREATE INDEX IF NOT EXISTS idx_engage_token_grants_gifts ON engage_token_grants (id DESC) WHERE origin = 'gift'");
    }

    /**
     * A gift that was given stays on record: rows of origin gift become goodwill (also free credit) so the narrower
     * check can come back. Nothing is deleted.
     */
    public function down(): void
    {
        $db = $this->db;
        $db->query('DROP INDEX IF EXISTS idx_engage_token_grants_gifts');
        $db->query("UPDATE engage_token_grants SET origin = 'goodwill', updated_at = NOW() WHERE origin = 'gift'");
        $db->query('ALTER TABLE engage_token_grants DROP CONSTRAINT IF EXISTS engage_token_grants_origin_chk');
        $db->query("ALTER TABLE engage_token_grants ADD CONSTRAINT engage_token_grants_origin_chk
            CHECK (origin IN ('voucher','purchase','goodwill'))");
    }
}
