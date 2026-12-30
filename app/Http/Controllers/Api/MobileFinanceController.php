<?php

namespace App\Http\Controllers\Api;

use App\Support\Platform\Api;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceMonths;
use App\Support\Sources\SourceQuality;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ما أُضيف للماليّة على الجوال: قارئُ شاشة الويب وبابُها نفسُهما */
class MobileFinanceController extends MobileWorkflowController
{
    /** `GET ops/sources` — ما اكتمل من أودو وما ينقص وهل يطابقه، لشركةٍ واحدة */
    public function sources(Request $r): Response
    {
        return $this->source($r, fn (string $id) => ['parts' => array_map(fn (array $p) => ['through' => self::iso($p['through']), 'check' => array_map(fn (array $c) => ['at' => self::iso($c['at'])] + $c, $p['check'] ?? []), 'open' => $p['open'] ?? null] + $p,
            SourceQuality::rows($r->user(), $id))]);
    }

    /** `GET ops/sources/months` — رقمٌ واحدٌ شهراً شهراً: ما في أودو وما عندنا والفرق */
    public function sourceMonths(Request $r): Response
    {
        return $this->source($r, function (string $id) use ($r) {
            $figures = SourceMonths::figures($r->user(), $id);
            $figure = is_string($f = $r->query('figure')) && $f !== '' ? $f : (string) array_key_first($figures);
            $m = SourceMonths::of($r->user(), $id, $figure);

            return $m === null ? null : ['figures' => self::keyed($figures), 'figure' => $figure, 'label' => $m['label'], 'now' => $m['now'], 'money' => $m['money'], 'off' => $m['off'],
                'rows' => array_map(fn (array $x) => ['records' => ['source' => $x['records'][0], 'mirror' => $x['records'][1]], 'at' => self::iso($x['at'])] + $x, $m['rows'])];
        });
    }

    /** @param callable(string): ?array<string, mixed> $answer null = ليس لهذا القارئ */
    private function source(Request $r, callable $answer): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        if (MirrorScope::denied($r->user()) !== null || ($all = SourceQuality::companies($r->user())) === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $pick = is_string($c = $r->query('company')) && $c !== '' ? $c : (string) array_key_first($all);
        $data = isset($all[$pick]) ? $answer($pick) : null;

        return $data === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات') : $this->ok($data + ['company' => $pick, 'companies' => self::keyed($all)]);
    }

    /** @param array<string, string> $of @return list<array{key: string, label: string}> */
    private static function keyed(array $of): array
    {
        return array_map(fn ($k, string $n) => ['key' => (string) $k, 'label' => $n], array_keys($of), array_values($of));
    }
}
