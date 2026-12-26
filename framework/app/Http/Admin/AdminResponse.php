<?php

namespace App\Http\Admin;

use Illuminate\Http\Response;

final readonly class AdminResponse
{
    public static function privateText(string $text, int $status): Response
    {
        return new Response($text, $status, ['Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
