<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;

/**
 * **دفعةٌ من عميلٍ بلغت الحدَّ الذي كتبه المالكُ لهذه الشركة** — من «التحصيل» نفسِه: ما قُبض، لا تحويلٌ بين حسابات الشركة.
 *
 * ما كان بعملةٍ أخرى يُقاس بسعر يومه، وما لا سعرَ له يُعدّ ويُقال. والصادرُ لا يُقاس هنا: فيه رواتبُ بأسماء أصحابها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Notifications/Detectors/LargePaymentDetector.php
 */
final class LargePayment
{
    public const DAYS = 30;

    public static function rule(): string
    {
        return 'كلُّ دفعةٍ وصلت من عميلٍ في آخر ' . Counted::of(self::DAYS, 'day') . ' وبلغت الحدَّ الذي كتبه المالكُ لهذه الشركة. ولا يُنظر في الدفعات الصادرة.';
    }

    public static function read(ChangeScope $s): ChangeAnswer
    {
        $limit = PaymentLimit::of($s->companyId);
        if ($limit === null) return ChangeAnswer::idle('لم يكتب المالكُ حدّاً للدفعة الكبيرة في هذه الشركة');
        $b = $s->books();
        $last = ChangeScope::today()->subDay();
        $range = DateRange::of($last->subDays(self::DAYS - 1)->toDateString(), $last->toDateString(), 'days');
        $w = $b->during('payments', $range);
        if ($w->stop !== null) return ChangeAnswer::unavailable($w->stop, $w->detail, $range);
        if ($limit['currency'] !== $b->currency) return ChangeAnswer::unknown('الحدُّ مكتوبٌ بعملةٍ غير عملة الدفتر (' . CurrencyCode::label($b->currency) . ')، فيُعاد كتابتُه', $range);

        $base = $limit['amount'];
        $big = fn () => Receipts::lines($b, $range)?->addSelect('p.odoo_id');
        $found = [];
        foreach ($big()?->where('p.currency_code', $b->currency)->where('p.amount', '>=', (string) $base)->get() ?? [] as $r) $found[] = [$r, null];
        $unpriced = 0;
        $rates = new CurrencyConverter(new HubExchangeRates());
        foreach ($big()?->where('p.currency_code', '!=', $b->currency)->get() ?? [] as $r) {
            try {
                $worth = $rates->convert(Money::of((string) $r->amount, (string) $r->currency_code), $b->currency, substr((string) $r->paid_day, 0, 10));
            } catch (MissingExchangeRateException) {
                $unpriced++;
                continue;
            }
            if ($worth->amount->isGreaterThanOrEqualTo($base)) $found[] = [$r, $worth];
        }
        $notes = $w->notes;
        if ($unpriced > 0) $notes[] = "دفعاتٌ بعملةٍ أخرى لا سعرَ ليومها، فلم تُقَس. عددُها {$unpriced}.";

        $told = Receipts::told($b, collect(array_column($found, 0)));
        $out = [];
        foreach ($found as $i => [$r, $worth]) $out[] = self::one($s, $b, $r, $told[$i], $worth, $base, $w->range);

        return ChangeAnswer::found($out, $w->range, null, $notes, $w->whole && $w->held === 0 && $unpriced === 0);
    }

    /** @param array<string, mixed> $p كما يقولها التحصيل */
    private static function one(ChangeScope $s, Books $b, \stdClass $r, array $p, ?Money $worth, BigDecimal $base, DateRange $range): Change
    {
        $facts = [['label' => 'المبلغ', 'type' => 'money', 'value' => $p['amount'], 'currency' => $p['currency']]];
        $facts[] = ['label' => 'الحدُّ الذي كتبه المالك', 'type' => 'money', 'value' => $b->text($base), 'currency' => $b->currency];
        if ($worth !== null) $facts[] = ['label' => 'المبلغ بسعر يومه', 'type' => 'money', 'value' => $worth->toString(), 'currency' => $b->currency];
        if ($p['party'] !== null) $facts[] = ['label' => 'من', 'type' => 'text', 'value' => $p['party']];
        if ($p['journal'] !== null) $facts[] = ['label' => 'إلى دفتر', 'type' => 'text', 'value' => $p['journal']];

        return new Change('large_payment', $r->connection_id . ':' . (int) $r->odoo_id, "دفعةٌ كبيرةٌ وصلت إلى {$s->name()} يوم {$p['day']}",
            "الدفعة {$p['name']} بلغت الحدَّ الذي كتبه المالكُ لهذه الشركة." . ($p['unclassified'] ? ' ولا يُعرف أهي تحويلٌ بين حسابات الشركة أم لا.' : '') . ' ليست في كشف البنك بالضرورة: هذا ما سُجّل في أودو.',
            'medium', $worth === null ? BigDecimal::of((string) $r->amount) : $worth->amount, $facts, Books::NAMES['receipts'][0] . ' من مدفوعات أودو المستوردة', DateRange::of($p['day'], $p['day'], 'days'), null,
            route('companybooks.receipts', ['company' => $s->companyId, 'period' => 'custom', 'from' => $p['day'], 'to' => $p['day']], false), 'دفعات ذلك اليوم');
    }
}
