<?php

namespace App\Support\Insights\Planning;

use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Platform\Counted;
use App\Support\Sources\MirrorScope;

/**
 * **نقدٌ يُتوقع أن ينزل عن حدِّ المالك في 13 أسبوعاً** — تنبيهٌ واحدٌ للشركة. بلا حدٍّ مكتوب يُقاس على الصفر.
 *
 * يُحكم من الخطّ الكامل وحدَه: ما هو مسجَّلٌ بلا مبيعاتٍ قادمةٍ ينزل دائماً، فلا يُنبَّه عليه. ودفترٌ لم يكتمل أو توقعٌ لم يتوفّر
 * أو التزامٌ لا يُعرف مبلغُه: لا يُغلق ما كان مفتوحاً. ولا مبلغَ في النصّ.
 */
final class CashWatch extends CaseWatch
{
    public const CASE = 'floor';

    /** ما حُسب في هذا الفحص، فتكتب منه المتابعةُ اقتراحَها @var array<string, array<string, mixed>|null> */
    private array $known = [];

    public function feature(): string
    {
        return Outlook::FORECAST;
    }

    public function domain(): string
    {
        return 'cash_ahead';
    }

    public function kind(): string
    {
        return 'cash_followup';
    }

    public function module(): string
    {
        return 'banks';
    }

    protected function followUp(): CaseFollowUp
    {
        return new CashFollowUp($this->known);
    }

    protected function linked(string $companyId): bool
    {
        return MirrorScope::areaForCompany(Books::AREA, $companyId)->isNotEmpty();
    }

    protected function cases(string $companyId): ?array
    {
        $c = CashAhead::forCompany($companyId);
        $r = $c->isWhole() ? $c->run() : null;
        $this->known = [$companyId => $r];
        if (($r['expected'] ?? null) === null) return null;
        $below = $r['expected']['below'];
        if ($below === null) {
            if ($r['gaps'] !== []) return null;   // خارجٌ لا يُعرف مبلغُه: لا يُقال إن النقدَ يكفي
            $hold = $r['expected']['may_below'] !== null ? [self::CASE] : [];   // ما زال في مدى التوقع نزول: يبقى ولا يُرفع

            return ['raise' => [], 'hold' => $hold, 'still' => $hold];
        }
        $limit = $r['floor'] === null ? 'الصفر' : 'الحدِّ الذي كتبه المالك';
        $name = CashFollowUp::named($companyId);

        return ['raise' => [self::CASE => ['title' => "يُتوقع أن ينزل نقدُ {$name} عن {$limit} في الأسبوع {$below['week']}", 'subject' => $name, 'fields' => ['balance'],
            'body' => "بحسب نقد الدفاتر في {$r['as_of']} وما هو مسجَّلٌ وما نتوقعه، ينزل النقدُ عن {$limit} أوّلَ مرّةٍ يومَ {$below['day']}، أي بعد " . Counted::of(\App\Support\Metrics\Planning\Settling::days($r['as_of'], $below['day']), 'day') . '. '
                . ($r['expected']['below_even_at_best'] ? 'وينزل حتى لو جاء التحصيلُ والمبيعاتُ في أحسن مداهما.' : 'وقد لا ينزل إن جاء التحصيلُ والمبيعاتُ في أحسن مداهما.'),
            'link' => route('companyoutlook.index', ['company' => $companyId, 'part' => 'cash'], false)]], 'hold' => [self::CASE], 'still' => [self::CASE]];
    }
}
