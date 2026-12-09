<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tokens\PulseBaseUrl;
use PHPUnit\Framework\TestCase;

/** A PULSE_API_BASE_URL with or without `/api` reaches the same Pulse address (the clients append `/api`). */
final class PulseBaseUrlTest extends TestCase
{
    public function testTheSiteIsKeptAndATrailingApiIsDropped(): void
    {
        foreach ([
            'https://pulse.aicountly.com'       => 'https://pulse.aicountly.com',
            'https://pulse.aicountly.com/'      => 'https://pulse.aicountly.com',
            'https://pulse.aicountly.com/api'   => 'https://pulse.aicountly.com',
            'https://pulse.aicountly.com/api/'  => 'https://pulse.aicountly.com',
            ' https://pulse.aicountly.com/API ' => 'https://pulse.aicountly.com',
            'http://127.0.0.1:8080/apis'        => 'http://127.0.0.1:8080/apis',
            ''                                  => '',
        ] as $raw => $want) {
            $this->assertSame($want, PulseBaseUrl::get($raw), var_export($raw, true));
        }
    }
}
