<?php

namespace App\Support\Ai\Ask\Tools;

/** **«كم نتوقع هذا الشهر؟ وهل نصل إلى الموازنة؟»** — من `Outlook`، وهو رقمُ الشاشة */
final class SalesForecastTool extends OutlookTool
{
    public function key(): string
    {
        return 'hub_sales_forecast';
    }

    protected function describe(): array
    {
        return ['description' => 'ما نتوقعه لهذا الشهر والشهور الباقية من السنة، ومداه وأساسُه، وهل نصل إلى الموازنة وكم بقي منها. **استعملها لكلِّ سؤالٍ عن المستقبل أو الموازنة**: كم نتوقع هذا الشهر، هل نصل، كم يلزمنا.',
            'properties' => ['basis' => self::BASES, 'company' => self::COMPANY]];
    }

    protected function read(array $o, string $company): AskToolResult
    {
        $r = $o['reach'];
        if ($r['state'] !== 'ok') return AskToolResult::unavailable((string) $r['reason']);
        $f = $r['forecast'];
        $why = (string) ($f['basis'] ?? '');
        $to = static::link($o);
        $m = [];
        $add = function (string $label, ?string $v, string $means, string $from, string $until) use (&$m, $r, $to) {
            if ($v !== null) $m[] = new MeasuredValue($label, $v, 'currency', (string) $r['currency'], $to, $means, ['from' => $from . '-01', 'to' => $until . '-' . \App\Support\Metrics\Planning\History::daysIn($until)], (string) $r['as_of'], str_starts_with($label, 'متوقَّع'));
        };
        [$first, $end] = [$r['months'][0]['month'], $r['months'][11]['month']];
        $rows = [];
        foreach ($r['months'] as $x) {
            if ($x['expected'] !== null) {
                $rows[] = ['month' => $x['month'], 'expected' => $x['expected'], 'low' => $x['low'], 'high' => $x['high'], 'budget' => $x['plan'], 'currency' => $r['currency']];
                if (count($rows) === 1) {
                    $add('متوقَّع: ' . $r['label'] . ' في الشهر الجاري كاملاً', $x['expected'], $why, $x['month'], $x['month']);
                    $add('متوقَّع: أدنى مدى الشهر', $x['low'], $why, $x['month'], $x['month']);
                    $add('متوقَّع: أعلى مدى الشهر', $x['high'], $why, $x['month'], $x['month']);
                }
            }
            if ($x['state'] === 'current') $add($r['label'] . ' هذا الشهر حتى ' . $r['as_of'], $x['actual'], (string) $r['definition'], $x['month'], $x['month']);
        }
        $y = $r['year_end'];
        foreach (['expected' => 'متوقَّع: ' . $r['label'] . ' في نهاية السنة', 'low' => 'متوقَّع: أدنى مدى نهاية السنة', 'high' => 'متوقَّع: أعلى مدى نهاية السنة'] as $k => $label) $add($label, $y[$k] ?? null, $why, $first, $end);
        $add('الموازنة للسنة', $r['plan'], 'مجموعُ النسخة النافذة في كلِّ شهر', $first, $end);
        if ($r['so_far']) {
            $add('ما حصل حتى آخر شهرٍ مكتمل', $r['so_far']['actual'], (string) $r['definition'], $r['so_far']['from'], $r['so_far']['to']);
            $add('الفرقُ عن الموازنة حتى آخر شهرٍ مكتمل', $r['so_far']['difference'], 'ما حصل ناقص الموازنة', $r['so_far']['from'], $r['so_far']['to']);
        }
        $add('المتبقّي من الموازنة', $r['left']['amount'] ?? null, 'الموازنةُ ناقص ما حصل حتى ' . $r['as_of'], $first, $end);
        if ($m === []) return AskToolResult::unavailable((string) ($f['reason'] ?? 'لا توقعَ ولا موازنة'));

        return AskToolResult::ok($rows, $m, [], self::note(['الشركة: ' . $company, $o['verdict'], (string) $r['closed'], $why, ($f['state'] ?? '') === 'ok' ? '' : 'لا توقع: ' . ($f['reason'] ?? ''), (string) $r['parts_reason'], ...$r['notes'], self::SAY]),
            false, ['companies' => [$o['company']], 'needs' => self::reachNeeds($o)]);
    }
}
