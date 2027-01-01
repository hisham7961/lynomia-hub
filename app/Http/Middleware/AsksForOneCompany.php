<?php

namespace App\Http\Middleware;

use App\Support\Access\OneCompany;
use App\Support\Platform\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** من لا يجمع بين الشركات ولم يختر واحدةً يُسأل، ولا يُضيَّق له الجوابُ صمتاً. والحكمُ في `OneCompany` */
class AsksForOneCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        $why = OneCompany::refuses($request);
        if ($why === null) {
            $response = $next($request);
            if ($request->is('api/*') && ($on = OneCompany::company()) !== null) $response->headers->set('X-Lynomia-Company', $on);

            return $response;
        }
        if ($request->is('api/*')) return Api::error('COMPANY_REQUIRED', 403, $why . ' تُرسَل في الترويسة X-Lynomia-Company.');
        if ($request->expectsJson()) return response()->json(['message' => $why, 'code' => 'COMPANY_REQUIRED'], 403);

        return response()->view('access.choose', ['why' => $why, 'companies' => OneCompany::choices($request->user())], 403);
    }
}
