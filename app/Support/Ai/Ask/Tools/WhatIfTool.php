<?php

namespace App\Support\Ai\Ask\Tools;

use App\Support\Insights\Planning\Outlook;
use App\Support\Metrics\Planning\Levers;

/** **«ماذا لو تأخّر التحصيلُ شهراً؟»** — الحسابُ نفسُه بمقابضَ مغلقة، قبلُ وبعد. لا يكتب شيئاً */
final class WhatIfTool extends OutlookTool
{
    public function key(): string
    {
        return 'hub_what_if';
    }

    protected function describe(): array
    {
        $n = fn (string $d) => ['type' => 'string', 'description' => $d];

        return ['description' => 'تجربةٌ على نهاية السنة وعلى النقد: كميّةُ المبيعات، أو السعر، أو تأخّرُ التحصيل بالأيّام (شهرٌ = 30)، أو مصروفٌ جديد. تعيد الآن وبعد التجربة. **لكلِّ «ماذا لو».** وما ليس من هذه الأربعة لا يُحسب، فقل ذلك.',
            'properties' => ['sales' => $n('نسبةُ تغيّر الكميّة، مثل -10'), 'price' => $n('نسبةُ تغيّر السعر، مثل 5'), 'delay' => $n('أيّامٌ من 0 إلى ' . Levers::MAX_DELAY), 'expense' => $n('مبلغٌ بعملة الشركة، يُدفع كلَّ شهر'), 'once' => ['type' => 'string', 'enum' => ['0', '1'], 'description' => '1 = المصروفُ مرّةً واحدة'],
                'basis' => self::BASES, 'company' => self::COMPANY]];
    }

    public function check(array $args): ?string
    {
        [$x, $bad] = Outlook::levers($args);

        return $bad ?? ($x->isZero() ? 'لا مقبضَ تحرّك: أعطِ واحداً من sales · price · delay · expense' : null);
    }

    protected function read(array $o, string $company): AskToolResult
    {
        [$r, $c, $t] = [$o['reach'], $o['cash'], $o['cash_trial']];
        $if = 'تجربة: ' . implode('؛ ', $o['lever_words']);
        $to = static::link($o, array_filter($o['levers']));
        $m = $needs = [];
        $pair = function (string $label, ?string $was, ?string $then, string $means, string $from, string $until, string $asOf, string $cur) use (&$m, $to, $if) {
            if ($was === null || $then === null) return;
            $p = ['from' => $from, 'to' => $until];
            $m[] = new MeasuredValue("متوقَّع بلا تجربة: {$label}", $was, 'currency', $cur, $to, $means, $p, $asOf, true);
            $m[] = new MeasuredValue("متوقَّع بعد التجربة: {$label}", $then, 'currency', $cur, $to, "{$if}. {$means}", $p, $asOf, true);
            $m[] = new MeasuredValue("فرقُ التجربة: {$label}", (string) \Brick\Math\BigDecimal::of($then)->minus($was), 'currency', $cur, $to, 'بعد التجربة ناقص بلا تجربة', $p, $asOf, true);
        };
        if ($r['trial']) {
            $end = $r['months'][11]['month'];
            $pair($r['label'] . ' في نهاية السنة', $r['year_end']['expected'], $r['trial']['expected'], (string) $r['forecast']['basis'], $r['months'][0]['month'] . '-01', $end . '-' . \App\Support\Metrics\Planning\History::daysIn($end), (string) $r['as_of'], (string) $r['currency']);
            $needs = self::reachNeeds($o);
        }
        $words = [];
        if ($t !== null) {
            $was = $c['expected'] ?? $c['recorded'];
            $then = $t['expected'] ?? $t['recorded'];
            $why = $c['expected'] === null ? 'ممّا هو مسجَّلٌ وحدَه' : 'نقدُ الدفاتر وما هو مسجَّلٌ وما نتوقعه';
            $pair('أدنى نقطةٍ للنقد', $was['lowest']['amount'], $then['lowest']['amount'], $why, $c['weeks'][0]['from'], $c['weeks'][12]['to'], (string) $c['as_of'], (string) $c['currency']);
            $pair('النقدُ بعد 13 أسبوعاً', $was['end'], $then['end'], $why, $c['weeks'][0]['from'], $c['weeks'][12]['to'], (string) $c['as_of'], (string) $c['currency']);
            $words = ['بلا التجربة: ' . $o['cash_verdict'], 'وبعدها: ' . Outlook::cashVerdict($t)];
            $needs[] = 'cash';
        } else {
            $words[] = 'أثرُها على النقد غيرُ متاح: ' . ($c['reason'] ?? 'التوقعُ غيرُ مفعَّل');
        }
        if ($m === []) return AskToolResult::unavailable(implode('. ', $words) . '. ولا توقعَ لنهاية السنة: ' . ($r['reason'] ?? $r['forecast']['reason'] ?? 'أثرُ التجربة على هذا الرقم لا يُحسب'));

        return AskToolResult::ok([], $m, [], self::note(['الشركة: ' . $company, $if, ...$words, 'هذا حسابٌ لا قرار، ولم يتغيّر سجلّ', self::SAY]), false, ['companies' => [$o['company']], 'needs' => array_values(array_unique($needs))]);
    }
}
