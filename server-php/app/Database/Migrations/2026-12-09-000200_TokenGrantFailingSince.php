<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * engage_token_grants.failing_since — when the current run of failed deliveries began. Additive.
 *
 * Set on the first failed try (kept on later ones), cleared when the grant is delivered or sent again with Retry.
 * Gift credits shows it beside the number of failed tries, the last try and the next one, so staff can see at a glance
 * how long a gift has been stuck and when it will be tried next.
 */
class TokenGrantFailingSince extends Migration
{
    public function up(): void
    {
        $db = $this->db;
        $db->query('ALTER TABLE engage_token_grants ADD COLUMN IF NOT EXISTS failing_since TIMESTAMPTZ NULL');
        // Grants already failing: their first try came within a minute of being queued.
        $db->query("UPDATE engage_token_grants SET failing_since = created_at
                     WHERE failing_since IS NULL AND attempts > 0 AND status IN ('pending','failed','dead')");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE engage_token_grants DROP COLUMN IF EXISTS failing_since');
    }
}
