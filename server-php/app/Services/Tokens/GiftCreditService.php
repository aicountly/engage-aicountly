<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\Services;

/**
 * Gift credits (docs/TOKEN_CONVERSIONS.md §10.5): AI credits staff give a customer, free of charge — for the
 * customer's whole workspace (every company they own) or for one of their companies.
 *
 * Credits belong to the ACCOUNT OWNER (the licence holder): AI Pulse files every credit under the holder of the
 * company a call is made in, so a gift for a company names that company's owner and the company id, and the owner's
 * staff spend it there. AI Pulse keeps gifts in their own bucket and spends them after the customer's paid credits
 * and before the free daily quota.
 *
 * Nothing is handed to Pulse from here. A gift is a row in the grant outbox (engage_token_grants, origin gift) and
 * engage:token-grants-push delivers it to Pulse's gift path (TokenGrantPusher::GIFT_PATH) — so a gift never depends
 * on Pulse being reachable at the moment staff give it, and a retry credits once (Pulse is idempotent on grant_ref).
 *
 *   create   {holder_uuid, tokens, scope: workspace|company, cmp_id (company only), reason}
 *   list     the latest gifts, newest first, ?holder_uuid= &status=
 *   requeue  a gift that stopped retrying (failed | dead) goes back in the queue
 */
final class GiftCreditService
{
    public const ORIGIN = 'gift';

    /** The most one gift may give — the same ceiling AI Pulse accepts for a grant. */
    public const MAX_TOKENS = 100_000_000_000;

    public const SCOPES = ['workspace', 'company'];

    public function __construct(private ?BaseConnection $db = null)
    {
    }

    public function db(): BaseConnection
    {
        return $this->db ??= Database::connect();
    }

    // ------------------------------------------------------------------ writes

    /**
     * Queue one gift.
     *
     * @param array<string,mixed> $in
     * @param array<string,mixed> $staff the signed-in staff user (id, email)
     * @return array{status:int, data?:array<string,mixed>, code?:string, error?:string, details?:array<string,string>}
     */
    public function create(array $in, array $staff): array
    {
        [$f, $errors] = self::validate($in);
        if ($errors !== []) {
            return self::fail(422, 'validation_failed', 'Please correct the gift.', $errors);
        }

        $db = $this->db();
        $n = (int) $db->query("SELECT nextval('engage_token_grant_ref_seq') AS n")->getRow()->n;
        $ref = 'GIFT:' . $n;
        $db->table('engage_token_grants')->insert([
            'grant_ref'   => $ref,
            'holder_uuid' => $f['holder_uuid'],
            'tokens'      => $f['tokens'],
            'reason'      => $f['reason'],
            'origin'      => self::ORIGIN,
            'origin_ref'  => null,
            'cmp_id'      => $f['cmp_id'],
            'status'      => 'pending',
            'created_by'  => (int) ($staff['id'] ?? 0) ?: null,
        ]);
        $id = (int) $db->insertID();

        $this->audit('token_gift.create', $id, [
            'grant_ref'   => $ref,
            'holder_uuid' => $f['holder_uuid'],
            'tokens'      => $f['tokens'],
            'scope'       => $f['cmp_id'] === null ? 'workspace' : 'company',
            'cmp_id'      => $f['cmp_id'],
            'reason'      => $f['reason'],
        ]);

        return ['status' => 201, 'data' => $this->find($id)];
    }

    /**
     * Put a gift that stopped retrying back in the queue — once whatever stopped it (Pulse not deployed yet, a key
     * not set) is fixed. A gift that is queued or delivered is left alone.
     *
     * @param array<string,mixed> $staff
     * @return array{status:int, data?:array<string,mixed>, code?:string, error?:string}
     */
    public function requeue(int $id, array $staff): array
    {
        $row = $this->find($id);
        if ($row === null) {
            return self::fail(404, 'not_found', 'Gift not found.');
        }
        $db = $this->db();
        $db->query(
            "UPDATE engage_token_grants
                SET status = 'pending', attempts = 0, next_attempt_at = NOW(), last_error = NULL, failing_since = NULL, updated_at = NOW()
              WHERE id = ? AND origin = ? AND status IN ('failed','dead')",
            [$id, self::ORIGIN]
        );
        if ($db->affectedRows() === 0) {
            return self::fail(409, 'not_stopped', 'Only a gift that stopped retrying can be sent again; this one is ' . $row['state'] . '.');
        }
        $this->audit('token_gift.requeue', $id, ['grant_ref' => $row['grant_ref'], 'last_error' => $row['last_error'], 'by' => $staff['email'] ?? null]);

        return ['status' => 200, 'data' => $this->find($id)];
    }

    // ------------------------------------------------------------------ reads

    /**
     * @param array<string,mixed> $q holder_uuid, status (pending|delivered|failed|dead), limit (default 100, ≤ 500)
     * @return list<array<string,mixed>>
     */
    public function list(array $q = []): array
    {
        $where = ['g.origin = ?'];
        $binds = [self::ORIGIN];
        $holder = trim((string) ($q['holder_uuid'] ?? ''));
        if ($holder !== '') {
            $where[] = 'g.holder_uuid = ?';
            $binds[] = $holder;
        }
        $status = (string) ($q['status'] ?? '');
        if (in_array($status, ['pending', 'delivered', 'failed', 'dead'], true)) {
            $where[] = 'g.status = ?';
            $binds[] = $status;
        }
        $limit = max(1, min(500, (int) ($q['limit'] ?? 100)));

        $rows = $this->db()->query(self::SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY g.id DESC LIMIT ' . $limit, $binds)->getResultArray();

        return array_map([self::class, 'view'], $rows);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db()->query(self::SELECT . ' WHERE g.id = ? AND g.origin = ?', [$id, self::ORIGIN])->getRowArray();

        return $row ? self::view($row) : null;
    }

    private const SELECT = 'SELECT g.*, h.email AS holder_email, h.name AS holder_name, u.email AS created_by_email
        FROM engage_token_grants g
        LEFT JOIN engage_holders h ON h.holder_uuid = g.holder_uuid
        LEFT JOIN engage_users u ON u.id = g.created_by';

    /**
     * queued: waiting for its first delivery · retrying: Pulse refused or was unreachable, the job tries again ·
     * delivered: in the customer's gift credits · stopped: gave up after repeated failures (Retry puts it back).
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    public static function view(array $r): array
    {
        $status = (string) $r['status'];
        $attempts = (int) $r['attempts'];
        $state = match (true) {
            $status === 'delivered'                 => 'delivered',
            in_array($status, ['failed', 'dead'], true) => 'stopped',
            $attempts > 0                           => 'retrying',
            default                                 => 'queued',
        };
        $cmp = $r['cmp_id'] !== null ? (int) $r['cmp_id'] : null;

        return [
            'id'               => (int) $r['id'],
            'grant_ref'        => (string) $r['grant_ref'],
            'holder_uuid'      => (string) $r['holder_uuid'],
            'holder_email'     => $r['holder_email'] ?? null,
            'holder_name'      => $r['holder_name'] ?? null,
            'scope'            => $cmp === null ? 'workspace' : 'company',
            'cmp_id'           => $cmp,
            'tokens'           => (int) $r['tokens'],
            'reason'           => (string) $r['reason'],
            'status'           => $status,
            'state'            => $state,
            'attempts'         => $attempts,
            'last_error'       => $r['last_error'],
            // Failed tries in the current run: when they began, when the last one was, when the next one is due.
            // Times are ISO 8601 with the offset, so the browser can show them in IST.
            'failing_since'    => in_array($state, ['retrying', 'stopped'], true) ? self::iso($r['failing_since'] ?? $r['created_at']) : null,
            'last_attempt_at'  => in_array($state, ['retrying', 'stopped'], true) ? self::iso($r['updated_at'] ?? null) : null,
            'next_attempt_at'  => in_array($state, ['queued', 'retrying'], true) ? self::iso($r['next_attempt_at']) : null,
            'delivered_at'     => self::iso($r['delivered_at']),
            'created_by_email' => $r['created_by_email'] ?? null,
            'created_at'       => $r['created_at'],
        ];
    }

    /** A database time as ISO 8601 with its offset (e.g. 2026-12-09T05:52:12+00:00); null stays null. */
    private static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable((string) $v))->format(DATE_ATOM);
        } catch (\Exception) {
            return (string) $v;
        }
    }

    // ------------------------------------------------------------------ rules

    /**
     * The same rules AI Pulse applies to a grant (App\Services\Ai\TokenGrant there), checked here so staff see the
     * problem at once rather than as a delivery that never succeeds.
     *
     * @param array<string,mixed> $in
     * @return array{0: array{holder_uuid:string, tokens:int, cmp_id:?int, reason:string}, 1: array<string,string>}
     */
    public static function validate(array $in): array
    {
        $errors = [];

        $holder = trim((string) (is_scalar($in['holder_uuid'] ?? null) ? $in['holder_uuid'] : ''));
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $holder) !== 1) {
            $errors['holder_uuid'] = 'Choose the account owner, or paste their my.aicountly uuid.';
        }

        // Staff may type 10,00,000 or 1 000 000: separators are dropped, anything else is refused.
        $rawTokens = is_scalar($in['tokens'] ?? null) ? str_replace([',', ' ', '_'], '', (string) $in['tokens']) : '';
        $tokens = preg_match('/^\d{1,12}$/', $rawTokens) === 1 ? (int) $rawTokens : 0;
        if ($tokens < 1 || $tokens > self::MAX_TOKENS) {
            $errors['tokens'] = 'A whole number of tokens from 1 to 1,00,00,00,00,000.';
        }

        $scope = (string) (is_scalar($in['scope'] ?? null) ? $in['scope'] : '');
        $rawCmp = is_scalar($in['cmp_id'] ?? null) ? trim((string) $in['cmp_id']) : '';
        $cmp = null;
        if (! in_array($scope, self::SCOPES, true)) {
            $errors['scope'] = 'Say whether the credits are for their whole workspace or for one company.';
        } elseif ($scope === 'company') {
            if (preg_match('/^[1-9]\d{0,17}$/', $rawCmp) === 1) {
                $cmp = (int) $rawCmp;
            } else {
                $errors['cmp_id'] = 'The company id, a positive whole number.';
            }
        } elseif ($rawCmp !== '') {
            $errors['cmp_id'] = 'Workspace credits are for every company of the owner: leave the company empty.';
        }

        $reason = trim((string) (is_scalar($in['reason'] ?? null) ? $in['reason'] : ''));
        if (mb_strlen($reason) < 3) {
            $errors['reason'] = 'Say why these credits are given; the customer sees it on their statement.';
        } elseif (mb_strlen($reason) > 500) {
            $errors['reason'] = 'At most 500 characters.';
        }

        return [['holder_uuid' => $holder, 'tokens' => $tokens, 'cmp_id' => $cmp, 'reason' => $reason], $errors];
    }

    /** @return array{status:int, code:string, error:string, details?:array<string,string>} */
    private static function fail(int $status, string $code, string $msg, array $details = []): array
    {
        return ['status' => $status, 'code' => $code, 'error' => $msg] + ($details ? ['details' => $details] : []);
    }

    /** @param array<string,mixed> $meta */
    private function audit(string $event, int $id, array $meta): void
    {
        Services::auditService()->log($event, ['subject_kind' => 'token_gift', 'subject_id' => $id, 'metadata' => $meta, 'fanout_console' => true]);
    }
}
