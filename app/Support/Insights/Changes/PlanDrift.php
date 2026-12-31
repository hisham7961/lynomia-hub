<?php

namespace App\Support\Insights\Changes;

use App\Models\User;
use App\Support\Insights\Planning\BudgetWatch;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use App\Support\Insights\Strategy\PlanWatch;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\Track;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;

/**
 * **الخطةُ والموازنةُ حين تبتعدان عن أرقامهما** — قراءةٌ لا تنبيه.
 *
 * التنبيهُ عنهما يرفعه راصداهما (`PlanWatch` و`BudgetWatch`)، فلو رفعناه هنا لقيل السببُ الواحدُ مرّتين. ولذلك يحمل كلُّ
 * سطرٍ مفتاحَ تنبيههما نفسَه: به يعرف `OneCause` أنهما شيءٌ واحد. والأرقامُ منهما كما يقولانها، بحقِّ من يقرأ.
 */
final class PlanDrift
{
    /** @return list<array{key: string, title: string, body: string, facts: list<array{label: string, type: string, value: ?string, currency?: ?string}>, source: string, open: string, open_label: string, needs: list<string>}> */
    public static function for(User $u, string $companyId): array
    {
        return [...self::plans($u, $companyId), ...self::budgets($u, $companyId)];
    }

    /** أبقي للقارئ كلُّ حقٍّ قُرئت به سطورٌ قيلت له من قبل؟ @param list<string> $needs ما في `needs` */
    public static function still(User $u, string $companyId, array $needs): bool
    {
        foreach ($needs as $n) {
            $ok = match ($n) {
                'plan' => PlanAccess::companyIds($u, [$companyId]) !== [],
                'budget' => CompanyFeatures::on(Outlook::BUDGETS, $companyId) && BudgetPlan::denied($u) === null,
                'books', 'sales' => PlanView::area($u, $n, $companyId),
                default => false,
            };
            if (! $ok) return false;
        }

        return true;
    }

    /** سطرٌ لكلِّ خطةٍ نافذةٍ تأخّر فيها مؤشّرٌ ماليٌّ يقرؤه @return list<array<string, mixed>> */
    private static function plans(User $u, string $companyId): array
    {
        $out = [];
        foreach (PlanPage::plans($u, $companyId) as $p) {
            if ($p->state !== 'in_force') continue;
            $late = array_values(array_filter(PlanPage::now($u, $p)['lines'], fn (array $l) => $l['kind'] === 'measure' && in_array($l['state'], PlanStanding::LATE, true)));
            if ($late === []) continue;
            $facts = $says = [];
            foreach ($late as $l) {
                $on = $l['period'] === null ? '' : " بين {$l['period']['from']} و{$l['period']['to']}";
                $says[] = "«{$l['name']}» بلغ {$l['pct']}% من هدفه{$on}" . ($l['expected'] === null ? '' : "، والمنتظرُ {$l['expected']}%") . '.';
                if (CurrencyCode::iso((string) $l['unit']) !== null) $facts[] = ['label' => (string) $l['name'], 'type' => 'money', 'value' => $l['value'], 'currency' => (string) $l['unit']];
            }
            $out[] = ['key' => PlanWatch::DOMAIN . ":{$companyId}:{$p->id}", 'title' => "خطة «{$p->name}»: " . Counted::of(count($late), 'measure') . ' دون المنتظر', 'body' => implode(' ', $says), 'facts' => $facts,
                'source' => 'الخطةُ النافذة وأرقامُ مؤشّراتها', 'open' => route('strategy.show', $p->id, false), 'open_label' => 'الخطة', 'needs' => ['plan', ...array_values(array_unique(array_column($late, 'area')))]];
        }

        return $out;
    }

    /** سطرٌ لكلِّ موازنةٍ أسوأَ ممّا كُتب فيها حتى آخر شهرٍ مكتمل @return list<array<string, mixed>> */
    private static function budgets(User $u, string $companyId): array
    {
        if (! CompanyFeatures::on(Outlook::BUDGETS, $companyId) || BudgetPlan::denied($u) !== null) return [];
        $out = [];
        foreach (Outlook::bases($u, $companyId) as $basis => $label) {
            $r = Outlook::reach($u, Track::for($u, $companyId, $basis), false);
            $so = $r['so_far'];
            if ($so === null || $so['standing'] !== 'worse') continue;
            $money = fn (string $l, string $v) => ['label' => $l, 'type' => 'money', 'value' => $v, 'currency' => $r['currency']];
            // وللمصروف وحدَه راصدٌ يُنبّه، ومفتاحُه يتبع حالَ الموازنة
            $case = $basis === Basis::EXPENSE ? ($r['closed'] === null ? BudgetWatch::CASE : BudgetWatch::CLOSED) : $basis;
            $out[] = ['key' => (new BudgetWatch())->key($companyId, $case), 'title' => $label . ($basis === Basis::EXPENSE ? ' فوق الموازنة' : ' دون الموازنة'),
                'body' => ($so['pct'] === null ? '' : 'الفرقُ ' . ltrim($so['pct'], '-') . '% من الموازنة، ') . "في الشهور المكتملة من {$so['from']} إلى {$so['to']}.",
                'facts' => [$money('ما حصل', $so['actual']), $money('الموازنة', $so['plan']), $money('الفرق', $so['difference'])], 'source' => "موازنةُ {$r['year']} والرقمُ نفسُه في «إلى أين نتجه»",
                'open' => route('companyoutlook.index', ['company' => $companyId, 'basis' => $basis, 'part' => 'budget'], false), 'open_label' => 'إلى أين نتجه', 'needs' => ['budget', $basis === Basis::SALES ? 'sales' : 'books']];
        }

        return $out;
    }
}
