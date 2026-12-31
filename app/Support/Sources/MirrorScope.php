<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Collection;

/**
 * **البابُ الوحيد إلى مرآة أودو** — كلُّ شاشةٍ ومؤشّرٍ وأداةِ ذكاءٍ وتنبيهٍ يأخذ شركاتِه من هنا.
 *
 * شركةُ المصدر تُقرأ متى اجتمع:
 *  ١) رؤيةُ المستندات الماليّة (`fin`) وحقلِ الإجماليّ فيها — سياسةُ Hub القائمة، بلا صلاحيّةٍ موازية؛
 *  ٢) حسابٌ غيرُ مقيَّدٍ بعملاءَ أو مشاريع: المرآةُ على مستوى الشركة فلا تُجزَّأ له؛
 *  ٣) ربطُها بشركةِ Hub مسموحةٍ له (`hub_company_ids`)؛
 *  ٤) تفعيلُ القدرة لتلك الشركة.
 * وغيرُ المربوط لا يراه في الأرقام أحد، والمالكُ يربطه من شاشة المصادر.
 */
final class MirrorScope
{
    public const FEATURE = 'sources.odoo_mirror';

    /** @var array<string, list<string>>|null */
    private static ?array $held = null;

    /**
     * ما فوق المبيعات: لكلِّ مجالٍ قدرتُه لكلِّ شركة، ووحداتُ Hub التي يلزم رؤيتُها فوق شرط المبيعات.
     * الدفترُ يقول كلَّ شيءٍ عن الشركة، فلا يكفيه إذنُ المستندات الماليّة.
     */
    public const AREAS = [
        'books' => ['feature' => 'sources.odoo_books', 'modules' => ['entries', 'accounts2'], 'no' => 'لا تملك رؤيةَ القيود ودليل الحسابات'],
        'stock' => ['feature' => 'sources.odoo_supply', 'modules' => ['stock'], 'no' => 'لا تملك رؤيةَ المخزون', 'field' => ['stock', 'qty', 'الكميّاتُ محجوبةٌ عن دورك']],
        'purchases' => ['feature' => 'sources.odoo_supply', 'modules' => ['purchases'], 'no' => 'لا تملك رؤيةَ المشتريات'],
    ];

    /** لماذا لا يقرأ هذا الحسابُ أرقامَ المبيعات المستوردة؟ null = يقرأ (في شركاته) */
    public static function denied(?User $u): ?string
    {
        if ($u === null || hub_is_client($u)) return 'هذه الأرقامُ لفريق المنشأة';
        if (! hub_can($u, 'fin', 'v')) return 'لا تملك رؤيةَ المستندات الماليّة';
        if (hub_field_mode($u, 'fin', 'total') === 'hide' || hub_field_mode($u, 'fin', 'amount') === 'hide') return 'المبالغُ محجوبةٌ عن دورك';
        if (hub_client_ids($u) !== null || hub_scoped($u)) return 'حسابُك محدودٌ بعملاءَ أو مشاريع، وهذه الأرقامُ على مستوى الشركة';

        return null;
    }

    /** لماذا لا يقرأ هذا الحسابُ هذا المجال؟ null = يقرؤه (في شركاته) */
    public static function deniedArea(string $area, ?User $u): ?string
    {
        $a = self::AREAS[$area] ?? throw new \InvalidArgumentException("مجالٌ غيرُ معروف: {$area}");
        if (($no = self::denied($u)) !== null) return $no;
        foreach ($a['modules'] as $m) if (! hub_can($u, $m, 'v')) return $a['no'];
        if (isset($a['field']) && hub_field_mode($u, $a['field'][0], $a['field'][1]) === 'hide') return $a['field'][2];

        return null;
    }

    /** شركاتُ Hub التي يُقرأ فيها هذا المجالُ الآن @param list<string>|null $only @return list<string> */
    public static function areaCompanies(string $area, ?User $u, ?array $only = null): array
    {
        if (self::deniedArea($area, $u) !== null) return [];

        return CompanyFeatures::onlyEnabled(self::AREAS[$area]['feature'], self::hubCompanies($u, $only));
    }

    /** @param list<string>|null $only @return Collection<int, OdooCompany> */
    public static function areaSources(string $area, ?User $u, ?array $only = null): Collection
    {
        $ids = self::areaCompanies($area, $u, $only);

        return $ids === [] ? new Collection() : self::linkedTo($ids);
    }

    /** للعمل المجدول بلا مستخدم، كما في `forCompany` @return Collection<int, OdooCompany> */
    public static function areaForCompany(string $area, string $companyId): Collection
    {
        return CompanyFeatures::on(self::AREAS[$area]['feature'], $companyId) ? self::forCompany($companyId) : new Collection();
    }

    /** أسماءُ العملاء بُعدٌ أضيق: يلزمه فوق ما سبق رؤيةُ وحدة العملاء واسمِ العميل فيها واسمِ الطرف في المستند */
    public static function seesCustomers(?User $u): bool
    {
        return self::denied($u) === null && hub_can($u, 'clients', 'v') && hub_field_mode($u, 'clients', 'name') !== 'hide' && hub_field_mode($u, 'fin', 'partner') !== 'hide';
    }

    /** اسمُ المورّد في المشتريات: يتبع وحدةَ الموردين واسمَهم فيها وحقلَ المورّد في المشتريات، لا حقَّ أسماء العملاء */
    public static function seesVendors(?User $u): bool
    {
        return self::deniedArea('purchases', $u) === null && hub_can($u, 'suppliers', 'v') && hub_field_mode($u, 'suppliers', 'name') !== 'hide' && hub_field_mode($u, 'purchases', 'supplierId') !== 'hide';
    }

    /**
     * شركاتُ Hub التي تُقرأ أرقامُها الآن.
     *
     * @param  list<string>|null  $only  تضييقٌ (الشركةُ المختارة) — لا يوسّع أبداً
     * @return list<string>
     */
    public static function hubCompanies(?User $u, ?array $only = null): array
    {
        if (self::$held !== null) return self::$held[($u->id ?? '-') . '|' . json_encode($only)] ??= self::companiesOf($u, $only);

        return self::companiesOf($u, $only);
    }

    /**
     * سؤالٌ واحدٌ يتكرّر في حلقةِ قراءةٍ واحدة: يُجاب مرّةً ما دامت، ثمّ يُنسى. لا يُلفّ به ما يكتب أو يبدّل صلاحية.
     *
     * @template T
     *
     * @param  callable(): T  $loop
     * @return T
     */
    public static function during(callable $loop): mixed
    {
        if (self::$held !== null) return $loop();
        self::$held = [];
        try {
            return $loop();
        } finally {
            self::$held = null;
        }
    }

    /** @param list<string>|null $only @return list<string> */
    private static function companiesOf(?User $u, ?array $only): array
    {
        if (self::denied($u) !== null) return [];
        $allowed = hub_company_ids($u);
        if ($only !== null) $allowed = $allowed === null ? array_values($only) : array_values(array_intersect($allowed, $only));

        return CompanyFeatures::onlyEnabled(self::FEATURE, $allowed);
    }

    /** شركاتُ المصدر المربوطةُ بها @param list<string>|null $only @return Collection<int, OdooCompany> */
    public static function sources(?User $u, ?array $only = null): Collection
    {
        $ids = self::hubCompanies($u, $only);

        return $ids === [] ? new Collection() : self::linkedTo($ids);
    }

    /**
     * للعمل المجدول بلا مستخدم: شركاتُ المصدر لشركةٍ واحدةٍ مفعَّلة. والناتجُ لا يُعرض على أحدٍ
     * إلا بعد `denied`/`hubCompanies` على قارئه.
     *
     * @return Collection<int, OdooCompany>
     */
    public static function forCompany(string $companyId): Collection
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) ? self::linkedTo([$companyId]) : new Collection();
    }

    /** معرّفاتُ شركات أودو المربوطة بهذه الشركة الآن، أيّاً كانت القدراتُ المفعَّلة: يُقابَل بها ما حُسب ثم تغيّر الربط @return list<string> */
    public static function linkedIds(string $companyId): array
    {
        return self::linkedTo([$companyId])->pluck('id')->map('strval')->sort()->values()->all();
    }

    /** @param list<string> $companyIds @return Collection<int, OdooCompany> */
    private static function linkedTo(array $companyIds): Collection
    {
        return OdooCompany::query()->whereIn('company_id', $companyIds)->whereNull('removed_at')
            ->whereIn('connection_id', \App\Models\OdooConnection::query()->select('id'))
            ->orderBy('company_id')->orderBy('connection_id')->orderBy('odoo_id')->get();
    }
}
