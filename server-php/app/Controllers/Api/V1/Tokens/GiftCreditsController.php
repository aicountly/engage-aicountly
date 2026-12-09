<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Tokens;

use App\Controllers\BaseApiController;
use App\Services\Tokens\GiftCreditService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Staff: gift credits (docs/TOKEN_CONVERSIONS.md §10.5) — AI credits given free to a customer's workspace or to one of
 * their companies, delivered to AI Pulse by engage:token-grants-push.
 *
 * View: super_admin | sales_manager | seller_manager. Give / send again: super_admin | sales_manager — the same split
 * as token rates and coupons, because a gift is value handed to a customer just as directly.
 *
 *   GET  v1/gift-credits ?holder_uuid= &status= &limit=
 *   POST v1/gift-credits {holder_uuid, tokens, scope: workspace|company, cmp_id, reason}   → queued
 *   POST v1/gift-credits/{id}/requeue                                                     a gift that stopped retrying
 */
class GiftCreditsController extends BaseApiController
{
    private function result(array $r): ResponseInterface
    {
        $status = (int) ($r['status'] ?? 500);
        if ($status >= 200 && $status < 300) {
            return $this->ok($r['data'] ?? [], $status);
        }
        $body = ['ok' => false, 'error' => (string) ($r['error'] ?? 'Request failed.')];
        foreach (['code', 'details'] as $k) {
            if (isset($r[$k])) {
                $body[$k] = $r[$k];
            }
        }

        return $this->response->setStatusCode($status)->setJSON($body);
    }

    public function index()
    {
        $q = $this->request->getGet();

        return $this->ok(['items' => (new GiftCreditService())->list(is_array($q) ? $q : [])]);
    }

    public function create()
    {
        return $this->result((new GiftCreditService())->create($this->input(), $this->user() ?? []));
    }

    public function requeue($id = null)
    {
        return $this->result((new GiftCreditService())->requeue((int) $id, $this->user() ?? []));
    }
}
