<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;

/** **«هل يكفي النقد؟»** — 13 أسبوعاً من نقد الدفاتر، بحقِّ من يرى كلَّ مكوّناتها */
final class CashAheadTool extends OutlookTool
{
    public function key(): string
    {
        return 'hub_cash_ahead';
    }

    public function modules(): array
    {
        return ['fin', 'entries', 'accounts2', 'banks'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        $ids = array_map('strval', array_keys(static::companies($u)));

        return $ids === [] || ! $this->stillVisible($u, ['companies' => [$ids[0]], 'needs' => ['cash']]) ? null : $this->describe();
    }

    protected function describe(): array
    {
        return ['description' => 'هل يكفي النقدُ في 13 أسبوعاً قادمة؟ يبدأ من نقد الدفاتر، ومعه تحصيلُ ما على العملاء بعادة سدادهم، وما علينا، والرواتبُ والاشتراكات، وأوّلُ أسبوعٍ ينزل فيه عن حدِّ المالك. **استعملها لكلِّ سؤالٍ عن كفاية النقد أو موعد ضيقه.** ولـ«ماذا لو» أداتُها `hub_what_if`.',
            'properties' => ['company' => self::COMPANY]];
    }

    protected function read(array $o, string $company): AskToolResult
    {
        $c = $o['cash'];
        if ($c === null || $c['state'] !== 'ok') return AskToolResult::unavailable((string) ($c['reason'] ?? 'توقعُ النقد غيرُ مفعَّل'));
        $line = $c['expected'] ?? $c['recorded'];
        $means = $c['expected'] === null ? 'ممّا هو مسجَّلٌ وحدَه، بلا مبيعاتٍ قادمة' : 'نقدُ الدفاتر وما هو مسجَّلٌ وما نتوقعه من بيعٍ وتكلفةٍ ومصروف';
        $to = route('companyoutlook.index', ['company' => $o['company'], 'part' => 'cash'], false);
        $all = ['from' => $c['weeks'][0]['from'], 'to' => $c['weeks'][12]['to']];
        $v = fn (string $label, ?string $x, string $why, ?array $p) => $x === null ? null : new MeasuredValue($label, $x, 'currency', (string) $c['currency'], $to, $why, $p, (string) $c['as_of'], str_starts_with($label, 'متوقَّع'));
        $m = array_filter([$v('نقدُ الدفاتر', $c['opening'], 'رصيدُ حسابات النقد في الدفتر، وليس كشفَ البنك', ['from' => $c['as_of'], 'to' => $c['as_of']]), $v('الحدُّ الذي كتبه المالك', $c['floor'], 'لا يريد أن ينزل النقدُ عنه', null),
            $v('متوقَّع: أدنى نقطةٍ للنقد', $line['lowest']['amount'], $means, ['from' => $line['lowest']['day'], 'to' => $line['lowest']['day']]), $v('متوقَّع: النقدُ بعد 13 أسبوعاً', $line['end'], $means, $all), $v('متوقَّع: ما ينقص عن الحدّ عند أدنى نقطة', $line['short'], 'الحدُّ ناقص أدنى نقطة', $all)]);
        $rows = array_map(fn (array $w) => ['week' => $w['week'], 'to' => $w['to'], 'expected' => $w['expected'] ?? $w['recorded'], 'low' => $w['expected'] === null ? $w['recorded_low'] : $w['low'], 'high' => $w['expected'] === null ? $w['recorded_high'] : $w['high'], 'currency' => $c['currency']], $c['weeks']);

        return AskToolResult::ok($rows, array_values($m), [], self::note(['الشركة: ' . $company, $o['cash_verdict'], $c['expected_reason'] === null ? '' : 'لم يُحسب ما سيُباع: ' . $c['expected_reason'], ...$c['gaps'], ...$c['notes'], 'سمِّه «نقد الدفاتر» لا «رصيد البنك»', self::SAY]),
            false, ['companies' => [$o['company']], 'needs' => ['cash']]);
    }

    protected static function companies(User $u): array
    {
        return array_intersect_key(parent::companies($u), array_flip(\App\Support\Sources\MirrorScope::areaCompanies(\App\Support\Metrics\Books\Books::AREA, $u)));
    }
}
