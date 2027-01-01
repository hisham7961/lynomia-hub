<?php

namespace App\Support\Insights\Books\Audit;

use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;

/**
 * **ما يضيع في البيع** (E-038): أمرٌ بيع بأقلَّ من تكلفته، وأمرٌ لا تُعرف تكلفتُه كلُّها.
 *
 * الحسابُ حسابُ «هامش أوامر البيع» لا غيرُه. والزائدُ هنا أن يُقال في كلِّ أمرٍ قرارٌ بسببه، فلا يعود ما دام كما هو.
 * والمجهولُ ليس خسارة: أمرٌ نقصته تكلفةُ بندٍ يُذكر وحدَه ولا يُحسب في الخاسر. وما نقصته تكلفةُ خدمةٍ وحدَها لا يُذكر: كلُّ أمرٍ
 * فيه خدمةٌ كان يصير ملاحظة. وردُّ البضاعة ليس بيعاً، فلا يُسأل عن ربحه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Assurance/{WhatIsMissing,LeakKinds}.php (كُتبت من جديدٍ على سجلّ تدقيق الدفاتر)
 */
final class OrderChecks
{
    public static function belowCost(AuditScope $a): AuditAnswer
    {
        return self::read($a, OrderMargins::losing(...), function (object $o) {
            [$sold, $cost] = [SalesFacts::exact($o->sold_for), SalesFacts::exact($o->sold_cost)];

            return ['below_cost', $cost->minus($sold), [AuditScope::money('المبيعُ قبل الضريبة', $sold, $o->currency), AuditScope::money('التكلفةُ يومَ البيع', $cost, $o->currency)], "{$sold}|{$cost}"];
        });
    }

    public static function unwritten(AuditScope $a): AuditAnswer
    {
        return self::read($a, fn (Builder $q) => $q->where('o.stock_missing', '>', 0), fn (object $o) => ['cost_unwritten', $unknown = SalesFacts::exact($o->unknown_revenue),
            [AuditScope::fact('بنودٌ بلا تكلفة', (int) $o->missing), AuditScope::fact('بنودُ الأمر كلُّها', (int) $o->line_count), AuditScope::money('مبيعُ الأمر كلُّه قبل الضريبة', SalesFacts::exact($o->revenue), $o->currency)], ((int) $o->missing) . "|{$unknown}"]);
    }

    /**
     * @param  \Closure(Builder): Builder  $which
     * @param  \Closure(object): array{0: string, 1: BigDecimal, 2: list<array<string, mixed>>, 3: string}  $say
     */
    private static function read(AuditScope $a, \Closure $which, \Closure $say): AuditAnswer
    {
        if (! hub_has_col('odoo_sales_order_lines', 'unit_cost')) return AuditAnswer::skipped('no_costs', 'لم تُشغَّل هجرةُ تكلفة البنود بعد');
        $orders = OrderMargins::behind($a->b->sources, DateRange::of($a->from, $a->to));
        $all = (clone $orders)->selectRaw('count(*) as n, max(o.said) as said')->first();
        // بلا تكلفةٍ على أيِّ بندٍ لا تنقص الأوامرَ تكلفةٌ واحداً واحداً: المصدرُ كلُّه لا يكتبها
        if ((int) ($all->n ?? 0) > 0 && (int) ($all->said ?? 0) === 0) return AuditAnswer::skipped('no_costs', 'لا تكلفةَ على أيِّ بندٍ في هذه السنة: تطبيقُ «هامش المبيعات» غيرُ مثبّتٍ في أودو، أو لم يُعَد استيرادُ البنود منذ فُعّلت القراءة');
        $rows = [];
        foreach ($which($orders)->orderByDesc('o.day')->orderByDesc('o.odoo_id')->orderBy('o.id')->limit(AuditAnswer::MOST)->get() as $o) {
            $s = $a->b->sources->firstWhere('id', $o->odoo_company_id);
            if ($s === null) continue;
            [$condition, $amount, $facts, $state] = $say($o);
            $rows[] = AuditScope::row($condition, $s, 'order', (int) $o->odoo_id, $o->name, $o->day, $amount, $o->currency, $facts, ['partner' => $o->partner_odoo_id, 'state' => "{$o->currency}|{$state}"]);
        }

        return AuditAnswer::of((int) ($all->n ?? 0), $rows);
    }
}
