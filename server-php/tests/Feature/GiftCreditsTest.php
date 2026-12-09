<?php

namespace Tests\Feature;

use App\Libraries\AicS2s\AicS2sSignature;
use App\Services\Tokens\GiftCreditService;
use App\Services\Tokens\TokenGrantPusher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\LicensingTestCase;

/**
 * Gift credits (docs/TOKEN_CONVERSIONS.md §10.5): staff give a customer AI credits for their workspace or one company;
 * the grant waits in the outbox and engage:token-grants-push delivers it to AI Pulse's own gift path, signed for that
 * path. A Pulse that does not know gifts (404) or an answer that is not Pulse's gift answer leaves it queued, so a gift
 * is never filed as paid credit.
 *
 * @internal
 */
final class GiftCreditsTest extends LicensingTestCase
{
    private const SECRET = 'pppppppppppppppppppppppppppppppppppppppp';
    private const CMP = 4242;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnv('PULSE_API_BASE_URL', 'https://pulse.example.test');
        $this->setEnv('ENGAGE_OUTBOUND_PULSE_KEY_ID', 'engage-grants-2026-11');
        $this->setEnv('ENGAGE_OUTBOUND_PULSE_SECRET', self::SECRET);
        $this->setEnv('ENGAGE_S2S_ENVIRONMENT', 'local');
    }

    private function giver(): string
    {
        return $this->staff(['super_admin'], 'gift-giver@aicountly.org');
    }

    /** @return array<string,mixed> the queued gift */
    private function give(array $over = []): array
    {
        $r = $this->asStaff($this->giver(), 'post', 'v1/gift-credits', $over + [
            'holder_uuid' => 'holder-gift-1',
            'tokens'      => 1000000,
            'scope'       => 'workspace',
            'reason'      => 'Until online payment is live',
        ]);
        $this->assertSame(201, $this->code($r), (string) $r->response()->getBody());

        return $this->json($r)['data'];
    }

    /**
     * @param list<Response> $answers
     * @param list<array{request: RequestInterface}> $history
     * @return array{sent:int, failed:int, dead:int, pending:int, configured:bool}
     */
    private function drain(array $answers, array &$history): array
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($history));

        return (new TokenGrantPusher($this->db(), new Client(['handler' => $stack])))->drain();
    }

    private static function giftAnswer(string $bucket = 'workspace', int $left = 1000000): Response
    {
        return new Response(200, [], (string) json_encode(['success' => true, 'data' => [
            'kind' => 'gift', 'credited' => true, 'duplicate' => false, 'bucket' => $bucket, 'bucket_tokens' => $left,
        ]]));
    }

    /** The request was signed for exactly $path with Engage's Pulse key. */
    private function assertSignedFor(string $path, RequestInterface $req): void
    {
        $canonical = AicS2sSignature::canonical('POST', $path, '', $req->getHeaderLine('X-AIC-Timestamp'), $req->getHeaderLine('X-AIC-Nonce'), (string) $req->getBody());
        $this->assertTrue(AicS2sSignature::verify(self::SECRET, $canonical, $req->getHeaderLine('X-AIC-Signature')), "signed for {$path}");
        $this->assertSame('engage', $req->getHeaderLine('X-AIC-Client'));
    }

    private function gift(int $id): array
    {
        return (new GiftCreditService($this->db()))->find($id);
    }

    public function testAWorkspaceGiftIsQueuedThenDeliveredToTheGiftPathWithoutACompany(): void
    {
        $g = $this->give(['tokens' => '10,00,000']);
        $this->assertStringStartsWith('GIFT:', $g['grant_ref']);
        $this->assertSame(['workspace', null, 1000000, 'queued', 'gift-giver@aicountly.org'], [$g['scope'], $g['cmp_id'], $g['tokens'], $g['state'], $g['created_by_email']]);

        $history = [];
        $r = $this->drain([self::giftAnswer()], $history);
        $this->assertSame(1, $r['sent']);
        $this->assertCount(1, $history, 'a gift sends the customer nothing yet: one request, to Pulse');

        $req = $history[0]['request'];
        $this->assertSame('https://pulse.example.test/api/v1/inbound/engage/gift-grants', (string) $req->getUri());
        $this->assertSignedFor(TokenGrantPusher::GIFT_PATH, $req);
        $this->assertSame(
            ['holder_uuid' => 'holder-gift-1', 'tokens' => 1000000, 'grant_ref' => $g['grant_ref'], 'reason' => 'Until online payment is live'],
            json_decode((string) $req->getBody(), true),
            'workspace credits carry no company'
        );
        $this->assertSame('delivered', $this->gift($g['id'])['state']);

        $audit = $this->db()->table('engage_audit_logs')->where('event', 'token_gift.create')->get()->getRowArray();
        $this->assertSame((string) $g['id'], (string) ($audit['subject_id'] ?? ''));
    }

    public function testACompanyGiftCarriesItsCompany(): void
    {
        $g = $this->give(['scope' => 'company', 'cmp_id' => (string) self::CMP]);
        $this->assertSame(['company', self::CMP], [$g['scope'], $g['cmp_id']]);

        $history = [];
        $this->drain([self::giftAnswer('company')], $history);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame([self::CMP, 'holder-gift-1'], [$body['cmp_id'] ?? null, $body['holder_uuid']]);
        $this->assertSame('delivered', $this->gift($g['id'])['status']);
    }

    public function testAnOlderPulseThatAnswers404KeepsTheGiftQueuedWithBackOff(): void
    {
        $g = $this->give();
        $history = [];
        $r = $this->drain([new Response(404, [], (string) json_encode(['status' => 404, 'message' => 'Can\'t find a route for \'POST: api/v1/inbound/engage/gift-grants\'.']))], $history);
        $this->assertSame([0, 1], [$r['sent'], $r['failed']]);

        $row = $this->db()->table('engage_token_grants')->where('id', $g['id'])->get()->getRowArray();
        $this->assertSame(['pending', 1], [$row['status'], (int) $row['attempts']]);
        $this->assertStringContainsString('HTTP 404', (string) $row['last_error']);
        $this->assertTrue(strtotime((string) $row['next_attempt_at']) > time(), 'retried later, not at once');
        $this->assertSame('retrying', $this->gift($g['id'])['state']);
        $this->assertNotNull($row['failing_since'], 'the first failed try starts the run');

        // The list says when the failing began, when the last try was and when the next one is due (ISO, with offset).
        $view = $this->gift($g['id']);
        $this->assertSame(1, $view['attempts']);
        foreach (['failing_since', 'last_attempt_at', 'next_attempt_at'] as $k) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string) $view[$k], $k);
        }
        $this->assertGreaterThan(strtotime($view['last_attempt_at']), strtotime($view['next_attempt_at']));

        // A second failure keeps when the run began; a delivery ends it.
        $since = $row['failing_since'];
        $this->db()->query('UPDATE engage_token_grants SET next_attempt_at = NOW() WHERE id = ?', [$g['id']]);
        $this->drain([new Response(503, [], 'busy')], $history);
        $row = $this->db()->table('engage_token_grants')->where('id', $g['id'])->get()->getRowArray();
        $this->assertSame([2, $since], [(int) $row['attempts'], $row['failing_since']]);

        $this->db()->query('UPDATE engage_token_grants SET next_attempt_at = NOW() WHERE id = ?', [$g['id']]);
        $this->drain([self::giftAnswer()], $history);
        $row = $this->db()->table('engage_token_grants')->where('id', $g['id'])->get()->getRowArray();
        $this->assertSame(['delivered', null], [$row['status'], $row['failing_since']]);
        $view = $this->gift($g['id']);
        $this->assertSame([null, null, null], [$view['failing_since'], $view['last_attempt_at'], $view['next_attempt_at']]);
    }

    public function testASuccessThatIsNotPulsesGiftAnswerIsNotADelivery(): void
    {
        $g = $this->give();
        $history = [];
        $this->drain([new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>Pulse</title>')], $history);
        $row = $this->db()->table('engage_token_grants')->where('id', $g['id'])->get()->getRowArray();
        $this->assertSame('pending', $row['status']);
        $this->assertStringContainsString('did not confirm a gift', (string) $row['last_error']);

        // A token-grants style answer without kind: gift is not proof either.
        $this->db()->query('UPDATE engage_token_grants SET next_attempt_at = NOW() WHERE id = ?', [$g['id']]);
        $this->drain([new Response(200, [], (string) json_encode(['data' => ['credited' => true, 'bucket' => 'workspace']]))], $history);
        $this->assertSame('pending', $this->gift($g['id'])['status']);
    }

    public function testOtherGrantsStillGoToTheTokenGrantsPath(): void
    {
        $this->db()->table('engage_token_grants')->insert([
            'grant_ref' => 'TKV:TEST:1', 'holder_uuid' => 'holder-voucher-1', 'tokens' => 500, 'reason' => 'Voucher',
            'origin' => 'goodwill', 'status' => 'pending',
        ]);
        $this->give();

        $history = [];
        $r = $this->drain([
            new Response(200, [], (string) json_encode(['data' => ['credited' => true, 'bucket' => 'workspace']])),
            self::giftAnswer(),
        ], $history);
        $this->assertSame(2, $r['sent']);
        $this->assertStringEndsWith('/api/v1/inbound/engage/token-grants', (string) $history[0]['request']->getUri());
        $this->assertSignedFor(TokenGrantPusher::PATH, $history[0]['request']);
        $this->assertStringEndsWith('/api/v1/inbound/engage/gift-grants', (string) $history[1]['request']->getUri());
    }

    public function testAGiftIsCheckedBeforeItIsQueued(): void
    {
        $token = $this->giver();
        $cases = [
            'holder_uuid' => ['holder_uuid' => 'not a uuid!'],
            'tokens'      => ['tokens' => 0],
            'reason'      => ['reason' => ''],
            'scope'       => ['scope' => 'everyone'],
            'cmp_id'      => ['scope' => 'company'],
        ];
        foreach ($cases as $field => $over) {
            $r = $this->asStaff($token, 'post', 'v1/gift-credits', $over + [
                'holder_uuid' => 'holder-gift-1', 'tokens' => 1000, 'scope' => 'workspace', 'reason' => 'Goodwill',
            ]);
            $this->assertSame(422, $this->code($r), $field);
            $this->assertArrayHasKey($field, $this->json($r)['details'] ?? [], $field);
        }
        $r = $this->asStaff($token, 'post', 'v1/gift-credits', [
            'holder_uuid' => 'holder-gift-1', 'tokens' => 1000, 'scope' => 'workspace', 'cmp_id' => '7', 'reason' => 'Goodwill',
        ]);
        $this->assertSame(422, $this->code($r), 'workspace credits name no company');
        $this->assertSame(0, (int) $this->db()->query("SELECT COUNT(*) AS n FROM engage_token_grants WHERE origin = 'gift'")->getRow()->n);

        [, $errors] = GiftCreditService::validate(['holder_uuid' => 'h', 'tokens' => '1,00,00,00,00,001', 'scope' => 'workspace', 'reason' => 'Too much']);
        $this->assertArrayHasKey('tokens', $errors, 'more than Pulse accepts in one grant');
    }

    public function testAGiftThatStoppedRetryingCanBeSentAgain(): void
    {
        $g = $this->give();
        $token = $this->giver();

        $r = $this->asStaff($token, 'post', "v1/gift-credits/{$g['id']}/requeue");
        $this->assertSame(409, $this->code($r), 'a queued gift is not sent twice');

        $this->db()->query("UPDATE engage_token_grants SET status = 'dead', attempts = 12, last_error = 'HTTP 404', failing_since = NOW() - INTERVAL '1 day' WHERE id = ?", [$g['id']]);
        $stopped = $this->gift($g['id']);
        $this->assertSame('stopped', $stopped['state']);
        $this->assertNotNull($stopped['failing_since']);
        $this->assertNull($stopped['next_attempt_at'], 'a stopped gift has no next try');

        $r = $this->asStaff($token, 'post', "v1/gift-credits/{$g['id']}/requeue");
        $this->assertSame(200, $this->code($r), (string) $r->response()->getBody());
        $row = $this->db()->table('engage_token_grants')->where('id', $g['id'])->get()->getRowArray();
        $this->assertSame(['pending', 0, null, null], [$row['status'], (int) $row['attempts'], $row['last_error'], $row['failing_since']]);

        $this->assertSame(404, $this->code($this->asStaff($token, 'post', 'v1/gift-credits/999999/requeue')));
    }

    public function testTheListShowsGiftsOnlyWithWhoTheyAreFor(): void
    {
        $this->db()->table('engage_holders')->insert(['holder_uuid' => 'holder-gift-1', 'email' => 'owner@acme.example', 'name' => 'Asha Owner']);
        $this->db()->table('engage_token_grants')->insert([
            'grant_ref' => 'TKO:1', 'holder_uuid' => 'holder-gift-1', 'tokens' => 500, 'reason' => 'Bought',
            'origin' => 'purchase', 'status' => 'delivered',
        ]);
        $this->give();
        $this->give(['holder_uuid' => 'someone-else', 'tokens' => 5]);

        $items = $this->json($this->asStaff($this->giver(), 'get', 'v1/gift-credits', ['holder_uuid' => 'holder-gift-1']))['data']['items'];
        $this->assertCount(1, $items, 'gifts only, of that holder');
        $this->assertSame(['owner@acme.example', 'Asha Owner'], [$items[0]['holder_email'], $items[0]['holder_name']]);
    }

    public function testAReadOnlyRoleCanSeeGiftsButNotGiveThem(): void
    {
        $g = $this->give();
        $viewer = $this->staff(['seller_manager'], 'gift-viewer@aicountly.org');

        $this->asStaff($viewer, 'get', 'v1/gift-credits')->assertStatus(200);
        $this->asStaff($viewer, 'post', 'v1/gift-credits', [
            'holder_uuid' => 'holder-gift-1', 'tokens' => 1000, 'scope' => 'workspace', 'reason' => 'Nope',
        ])->assertStatus(403);
        $this->asStaff($viewer, 'post', "v1/gift-credits/{$g['id']}/requeue")->assertStatus(403);

        $sales = $this->staff(['sales_manager'], 'gift-sales@aicountly.org');
        $this->asStaff($sales, 'post', 'v1/gift-credits', [
            'holder_uuid' => 'holder-gift-2', 'tokens' => 1000, 'scope' => 'workspace', 'reason' => 'Pilot customer',
        ])->assertStatus(201);
    }
}
