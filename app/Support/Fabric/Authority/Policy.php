<?php

namespace App\Support\Fabric\Authority;

use App\Models\FinDocument;
use App\Support\Fabric\Identity\Sides;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;

/**
 * المرجعُ المعلن لكلِّ نوعٍ من الحقائق في شركة، وما يُفعل حين يختلف عنه غيرُه: تُعرض القيمتان، ولا تُكتب واحدةٌ فوق الأخرى.
 * ما يحسبه أودو مرجعُه أودو، وما كتبه الناسُ في Hub مرجعُه Hub. وطلباتُ المتاجر ومدفوعاتُها يقرّر مرجعَها المالكُ (`Authorities`).
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Authority/Facts.php
 */
final class Policy
{
    public const ODOO = 'أودو';

    public const HUB = 'Hub';

    /** @return list<array{what: string, from: string, differ: string}> */
    public static function of(string $company): array
    {
        $hasOdoo = MirrorScope::forCompany($company)->isNotEmpty();
        $hasBooks = MirrorScope::areaForCompany('books', $company)->isNotEmpty();
        $asOdoo = 'لا يُجمع معه ما كُتب في مستندات Hub، ويُعرض كل منهما باسمه';

        return [
            ['what' => 'المبيعات المفوترة والمؤكدة', 'from' => $hasOdoo ? self::ODOO : self::HUB, 'differ' => $hasOdoo ? $asOdoo : 'لا مصدر غيره في هذه الشركة'],
            ['what' => 'الدفاتر: الربح والمصروف والأرصدة المحاسبية', 'from' => $hasBooks ? self::ODOO : self::HUB, 'differ' => $hasBooks ? $asOdoo : 'لا مصدر غيره في هذه الشركة'],
            ['what' => 'طلبات المتاجر وما دُفع عنها', 'from' => 'من تعتمده في الأسفل', 'differ' => 'قبل الاعتماد يُعرض كل مصدر وحده، والفرق بين الطلب وأمره أو دفعته حالة في «ما لا يتفق» بالقيمتين'],
            ['what' => 'ما كتبه الناس في Hub: العملاء والعقود والمهام والملاحظات', 'from' => self::HUB, 'differ' => 'لا يكتب مصدر خارجي فوقه'],
            ['what' => 'مصدر قال شيئين للحظة واحدة', 'from' => 'ما قرأناه أخيراً', 'differ' => 'تبقى الحالتان في تاريخ السجل'],
        ];
    }

    /**
     * مفوترُ الشهر الماضي كما يقوله كلٌّ منهما. null حيث لا يكتب المبيعاتِ إلا واحد: لا اختلافَ يُعرض.
     *
     * @return ?array{from: string, to: string, odoo: ?string, why: ?string, hub: string, count: int}
     */
    public static function invoiced(string $company): ?array
    {
        if (MirrorScope::forCompany($company)->isEmpty()) return null;
        $last = CarbonImmutable::today()->startOfMonth()->subDay();
        [$from, $to] = [$last->startOfMonth()->toDateString(), $last->toDateString()];
        $papers = hub_fin_not_dead(FinDocument::query()->where('company_id', $company)->where('kind', 'فاتورة مبيعات')->where('date', '>=', $from)->where('date', '<=', $to));
        $count = (clone $papers)->count();
        if ($count === 0) return null;
        $by = (clone $papers)->toBase()->groupBy('currency')->orderBy('currency')->selectRaw('currency, sum(total) as its')->get();
        $odoo = PlanStanding::reading(MetricRegistry::INVOICED, $company, DateRange::of($from, $to, 'month'));

        return ['from' => $from, 'to' => $to, 'odoo' => $odoo['value'] === null ? null : Sides::money($odoo['value'], $odoo['currency']), 'why' => $odoo['why'], 'count' => $count,
            'hub' => $by->map(static fn (object $row): string => (string) Sides::money($row->its, $row->currency))->implode('، ')];
    }
}
