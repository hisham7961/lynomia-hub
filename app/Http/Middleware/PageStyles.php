<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * الصفحةُ تُنزِّل أنماطَ عائلتها وحدها: الرأسُ يطلب الملفَّ الجامع `ux-pages.css`، وهنا يُستبدل
 * بملفّات العائلات التي ظهرت أصنافُها في الردّ فعلاً. وإن تعذّر ذلك بقي الجامعُ — فلا صفحةَ بلا نمط.
 */
class PageStyles
{
    private static ?array $map = null;

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if (! $response instanceof Response) return $response;
        $html = $response->getContent();
        if (! is_string($html) || ! str_contains($html, 'css/ux-pages.css') || ! ($map = self::map())) return $response;

        $out = preg_replace_callback('~<link rel="stylesheet" href="([^"]*)css/ux-pages\.css([^"]*)">\n?~', fn ($m) => implode('', array_map(
            fn ($f) => "<link rel=\"stylesheet\" href=\"{$m[1]}css/pages/{$f}.css{$m[2]}\">\n", self::families($html, $map))), $html);
        if (! is_string($out)) return $response;

        $view = $response->original;
        $response->setContent($out);
        $response->original = $view;

        return $response;
    }

    /** العائلاتُ الحاضرة في الصفحة بترتيب الملفّ الجامع */
    public static function families(string $html, array $map): array
    {
        preg_match_all('~\sclass="([^"]*)"~', $html, $m);
        $seen = [];
        foreach (array_unique($m[1]) as $list) foreach (preg_split('~\s+~', $list, -1, PREG_SPLIT_NO_EMPTY) as $c) $seen[$c] = $seen[strstr($c, '-', true) . '-'] = true;

        return array_keys(array_filter($map, fn ($f) => array_intersect_key($seen, array_flip(array_merge(array_map(fn ($p) => $p . '-', $f['pre']), $f['names']))) !== []));
    }

    private static function map(): array
    {
        return self::$map ??= (array) json_decode((string) @file_get_contents(resource_path('page-styles.json')), true);
    }
}
