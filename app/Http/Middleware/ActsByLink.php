<?php

namespace App\Http\Middleware;

use App\Support\Access\ByLink;
use App\Support\Access\CompanyAuthority;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** بابٌ يفتحه رمزُه: `by.link:نوع` على مساره. الرمزُ الذي لا صفَّ له يمضي بلا هذه السلطة، وبابُه يردّه بجوابه */
final class ActsByLink
{
    public function handle(Request $r, Closure $next, string $kind): Response
    {
        $link = ByLink::of($kind, hub_str($r->route('token')));

        return $link === null ? $next($r) : CompanyAuthority::through($link, fn () => $next($r));
    }
}
