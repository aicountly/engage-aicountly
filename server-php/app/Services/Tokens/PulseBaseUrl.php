<?php

declare(strict_types=1);

namespace App\Services\Tokens;

/**
 * AI Pulse's base address for Engage's calls to it (grants, gift credits, rate cards, balance alerts).
 *
 * PULSE_API_BASE_URL is the site, e.g. https://pulse.aicountly.com, and every client appends `/api` and
 * its path itself (docs/CREDITS_GO_LIVE.md). A value that already ends in `/api` would send every call to
 * `/api/api/…`, which Pulse answers 404 "Page Not Found" — so a trailing `/api` is dropped here.
 */
final class PulseBaseUrl
{
    public static function get(?string $raw = null): string
    {
        $base = rtrim(trim($raw ?? (string) env('PULSE_API_BASE_URL', '')), '/');
        if (preg_match('#/api$#i', $base) === 1) {
            $base = rtrim(substr($base, 0, -4), '/');
        }

        return $base;
    }
}
