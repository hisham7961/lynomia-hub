<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Metrics\Commerce\PerRequest;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/LegalEntityContext.php
 *
 * **البابُ الوحيد إلى الكيانات وحقائقها** في الويب والجوال و«اسأل Hub» والتنبيه والتصدير. يصل إلى الكيان: المالك، ومن يحمل
 * إذنَ القراءة وفي شركاته شركةٌ مربوطةٌ به تحقُّقاً وقدرتُها مفعَّلة، ومن له منحةٌ باسمه قائمةٌ اليوم. واقتراحُ الربط لا يفتح شيئاً.
 *
 * والخاصُّ (الملاك والمستفيد والمديرون والحساب والمستشار) والكتابةُ لا يحملهما إلا إذنُ الدور؛ والمنحةُ لا تزيد على ما كُتب فيها.
 */
final class EntityScope
{
    public const FEATURE = 'law.entities';

    /** مفاتيحُ الأدوار على وحدة `companies` (config/hub_permissions.php) */
    public const READ = 'lawView';

    public const WRITE = 'lawEdit';

    public const PRIVATE = 'lawPrivate';

    public const GRANT = 'lawGrant';

    /** ما يُقال عمّا لا يصله: لا يُفرَّق بين غيابه ومنعه */
    public const GONE = 'السجل غير موجود أو خارج نطاقك';

    /** ما بدأ من صفحة الشركة يتبع حجبَ حقله فيها: عمودُ الكيان ⇒ حقلُ `companies` */
    private const LIKE = ['name_ar' => 'nameAr', 'name_en' => 'nameEn', 'country' => 'country', 'form' => 'type', 'registration_no' => 'regNo', 'tax_no' => 'taxNo', 'currency' => 'currency', 'formed_on' => 'founded'];

    /** لماذا لا يفتح هذا الحسابُ ملفَّ كيان؟ null = يفتح ما يصله */
    public static function denied(?User $u): ?string
    {
        if ($u === null || hub_is_client($u)) return 'ملفُّ الكيانات القانونية لفريق المنشأة';

        // روابطُ الصفحة تسأل عنه مراراً، والجوابُ للطلب الواحد
        $why = fn () => match (true) {
            ! self::isOn() => 'ملفُّ الكيانات القانونية غيرُ مفعَّلٍ لأيِّ شركة',
            hub_is_owner($u), self::companyIds($u) !== [], $u->exists && LegalEntityGrant::standing()->where('user_id', $u->id)->exists() => null,
            self::byCompany($u) => 'ملفُّ الكيانات القانونية غيرُ مفعَّلٍ لشركاتك',
            hub_can($u, 'companies', self::READ) => 'حسابُك محدودٌ بعملاءَ أو مشاريع، والملفُّ على مستوى الشركة',
            default => 'لا تملك قراءةَ الملفِّ القانونيّ',
        };

        return ! $u->exists ? $why() : PerRequest::once('law.denied.' . $u->id . ':' . md5((string) json_encode([$u->role, $u->companies, $u->clients])), $why);
    }

    public static function isOn(): bool
    {
        return ModuleGate::on(self::FEATURE) !== [];
    }

    /** أيصل من طريق الشركات؟ الإذنُ على مستوى الشركة، فلا يحمله من قُيِّد بمشاريع أو عملاء */
    public static function byCompany(?User $u): bool
    {
        return $u !== null && hub_can($u, 'companies', 'v') && hub_can($u, 'companies', self::READ) && ModuleGate::isWhole($u);
    }

    /** شركاتُ Hub المفعَّلةُ التي يقرأ هذا الحسابُ ملفَّها القانونيّ @param list<string>|null $only تضييقٌ لا يوسّع @return list<string> */
    public static function companyIds(?User $u, ?array $only = null): array
    {
        if (! self::byCompany($u)) return [];
        $mine = hub_company_ids($u);
        if ($only !== null) $mine = $mine === null ? array_values($only) : array_values(array_intersect($mine, $only));

        return Company::whereIn('id', CompanyFeatures::onlyEnabled(self::FEATURE, $mine))->orderBy('id')->pluck('id')->map('strval')->all();
    }

    /** ما يقرأ الخاصَّ من ملفِّه منها @param list<string>|null $only @return list<string> */
    public static function privateCompanyIds(?User $u, ?array $only = null): array
    {
        return $u !== null && hub_can($u, 'companies', self::PRIVATE) ? self::companyIds($u, $only) : [];
    }

    /** الكياناتُ التي يصلها، شرطاً في الاستعلام */
    public static function query(?User $u)
    {
        $on = $u === null || hub_is_client($u) ? [] : CompanyFeatures::onlyEnabled(self::FEATURE);
        if ($on === []) return LegalEntity::whereRaw('1 = 0');
        // المربوطُ تحقُّقاً يُفتح ما دامت القدرةُ مفعَّلةً لإحدى شركاته، ولو للمالك
        $q = LegalEntity::where(fn ($w) => $w->whereHas('verified', fn ($l) => $l->whereIn('company_id', $on))->orWhereDoesntHave('verified'));
        if (hub_is_owner($u)) return $q;
        $mine = self::companyIds($u);

        return $q->where(fn ($w) => $w->whereHas('verified', fn ($l) => $l->whereIn('company_id', $mine))
            // المنحةُ لصاحبها، لا لموظفٍ رقميٍّ يعمل بحقّه في شركةٍ واحدة (`Acting::identity`)
            ->when($u->exists, fn ($x) => $x->orWhereHas('grants', fn ($g) => $g->standing()->where('user_id', $u->id))));
    }

    /** @return list<string> */
    public static function ids(?User $u): array
    {
        return self::query($u)->orderBy('id')->pluck('id')->map('strval')->all();
    }

    public static function reaches(?User $u, string $entityId): bool
    {
        return self::query($u)->whereKey($entityId)->exists();
    }

    /** الكيانُ لمن يصله، أو ٤٠٤ بلا فرقٍ بين غيابه ومنعه */
    public static function find(?User $u, string $entityId): LegalEntity
    {
        return self::query($u)->findOr($entityId, fn () => abort(404, self::GONE));
    }

    /**
     * الشركاتُ المربوطةُ بالكيان تحقُّقاً: ما يقرؤه هذا الحسابُ بأسمائه، وما سواه عددٌ.
     *
     * @return array{rows: \Illuminate\Support\Collection<int, Company>, hidden: int}
     */
    public static function companies(?User $u, LegalEntity $e): array
    {
        $all = Company::whereIn('id', $e->verified()->select('company_id'));
        $rows = $u !== null && ! hub_is_client($u) && hub_can($u, 'companies', 'v') ? hub_scope(clone $all, 'companies', $u)->orderBy('name_ar')->orderBy('id')->get()->toBase() : collect();

        return ['rows' => $rows, 'hidden' => $all->count() - $rows->count()];
    }

    /** الكيانُ المتحقَّقُ لهذه الشركة، لمن يصله */
    public static function forCompany(?User $u, string $companyId): ?LegalEntity
    {
        if (! CompanyFeatures::on(self::FEATURE, $companyId)) return null;

        return self::query($u)->whereHas('verified', fn ($l) => $l->where('company_id', $companyId))->orderBy('id')->get()->get(0);
    }

    /** أيرى الخاصَّ في هذا الكيان؟ إذنُ الدور، ومعه وصولٌ من شركةٍ أو منحةٌ كُتب فيها الخاصّ */
    public static function seesPrivate(?User $u, LegalEntity $e): bool
    {
        return self::within($u, self::PRIVATE, 'private')->whereKey($e->id)->exists();
    }

    /** @return list<string> الكياناتُ التي يرى الخاصَّ فيها */
    public static function privateIds(?User $u): array
    {
        return self::within($u, self::PRIVATE, 'private')->orderBy('id')->pluck('id')->map('strval')->all();
    }

    /**
     * ومن يرى خاصَّ ما قُدّم للجهة، ولو أُطفئ الملفُّ القانونيُّ لشركته: إطفاؤه يوقف الملفَّ، ولا يغلق إيصالاً على من كان يفتحه. للتقديمات
     * وأوراقها وحدَها، وشركتُها تُسأل معها.
     *
     * @return list<string>
     */
    public static function privateOfFiled(?User $u): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'companies', self::PRIVATE)) return [];
        $q = LegalEntity::query();
        if (! hub_is_owner($u)) {
            [$whole, $mine] = [self::byCompany($u), hub_company_ids($u)];
            $q->where(fn ($w) => $w->when($whole, fn ($x) => $x->whereHas('verified', fn ($l) => $l->when($mine !== null, fn ($c) => $c->whereIn('company_id', $mine))))
                ->when($u->exists, fn ($x) => $x->orWhereHas('grants', fn ($g) => $g->standing()->where('user_id', $u->id)->whereJsonContains('areas', 'private')))
                ->when(! $whole && ! $u->exists, fn ($x) => $x->whereRaw('1 = 0')));
        }

        return $q->orderBy('id')->pluck('id')->map('strval')->all();
    }

    public static function mayWrite(?User $u, LegalEntity $e): bool
    {
        return ! self::isQueued($u) && self::within($u, self::WRITE, 'write')->whereKey($e->id)->exists();
    }

    /** @return list<string> الكياناتُ التي يكتب فيها */
    public static function writableIds(?User $u): array
    {
        return self::isQueued($u) ? [] : self::within($u, self::WRITE, 'write')->orderBy('id')->pluck('id')->map('strval')->all();
    }

    /** من تمرُّ تعديلاتُه على الشركات بالموافقات لا يكتب الملفَّ: لا طابورَ له، فلا يُلتفّ به على القاعدة */
    public static function isQueued(?User $u): bool
    {
        return hub_needs_approval($u, 'companies', 'e');
    }

    /** يمنح الوصولَ من يحمل إذنَه ويصل إلى الكيان. وحدودُ ما يمنحه في `GrantDesk` */
    public static function mayGrant(?User $u, LegalEntity $e): bool
    {
        return $u !== null && ! hub_is_client($u) && hub_can($u, 'companies', self::GRANT) && self::reaches($u, (string) $e->id);
    }

    /** ما فوق القراءة: إذنُ الدور، ومعه وصولٌ من شركةٍ أو منحةٌ كُتب فيها هذا المجال @param key-of<LegalEntityGrant::AREAS> $area */
    private static function within(?User $u, string $key, string $area)
    {
        $q = self::query($u);
        if ($u === null || ! hub_can($u, 'companies', $key)) return $q->whereRaw('1 = 0');
        if (hub_is_owner($u)) return $q;
        $mine = self::companyIds($u);

        return $q->where(fn ($w) => $w->whereHas('verified', fn ($l) => $l->whereIn('company_id', $mine))
            ->orWhereHas('grants', fn ($g) => $g->standing()->where('user_id', $u->id)->whereJsonContains('areas', $area)));
    }

    public static function throughCompany(User $u, LegalEntity $e): bool
    {
        return self::opensBy($u, self::openCompanies($e));
    }

    /** الشركاتُ التي تفتح هذا الكيان: مربوطةٌ به تحقُّقاً، وقدرتُها مفعَّلة @return list<string> */
    public static function openCompanies(LegalEntity $e): array
    {
        $ids = $e->verified()->orderBy('company_id')->pluck('company_id')->map('strval')->all();

        return $ids === [] ? [] : Company::whereIn('id', CompanyFeatures::onlyEnabled(self::FEATURE, $ids))->orderBy('id')->pluck('id')->map('strval')->all();
    }

    /** أيصله هذا الحسابُ من واحدةٍ منها؟ @param list<string> $companies */
    public static function opensBy(User $u, array $companies): bool
    {
        if ($companies === [] || ! self::byCompany($u)) return false;
        $mine = hub_company_ids($u);

        return $mine === null || array_intersect($mine, $companies) !== [];
    }

    /** منحتُه القائمةُ اليوم */
    public static function grantOf(User $u, LegalEntity $e): ?LegalEntityGrant
    {
        return LegalEntityGrant::standing()->where('user_id', $u->id)->where('legal_entity_id', $e->id)->orderBy('id')->get()->get(0);
    }

    /** من يبدأ ملفَّ كيان: إذنُ الكتابة على شركةٍ مفعَّلة، ويكتب الدولةَ واسماً */
    public static function mayCreate(?User $u): bool
    {
        $hidden = self::hidden($u);

        return $u !== null && ! self::isQueued($u) && hub_can($u, 'companies', self::WRITE) && self::companyIds($u) !== []
            && ! in_array('country', $hidden, true) && array_diff(['name_ar', 'name_en'], $hidden) !== [];
    }

    // ── ملفُّ الشركة نفسِها (حقائقُها المؤرَّخة) ──

    /** الشركةُ لمن يقرأ ملفَّها، أو ٤٠٤ */
    public static function company(?User $u, string $companyId): Company
    {
        abort_if(self::companyIds($u, [$companyId]) === [], 404, self::GONE);

        return Company::findOrFail($companyId);
    }

    /** أيقرأ حقائقَ هذه الشركة، أو يكتبها، أو يقرأ الخاصَّ منها؟ @param self::READ|self::WRITE|self::PRIVATE $key */
    public static function onCompany(?User $u, string $companyId, string $key = self::READ): bool
    {
        return $u !== null && hub_can($u, 'companies', $key) && self::companyIds($u, [$companyId]) !== [];
    }

    // ── الكيانُ والشركةُ سواءٌ لحقائقهما ──

    public static function readsOf(?User $u, LegalEntity|Company $of): bool
    {
        return $of instanceof Company ? self::onCompany($u, (string) $of->id) : self::reaches($u, (string) $of->id);
    }

    public static function writesOf(?User $u, LegalEntity|Company $of): bool
    {
        return $of instanceof Company ? ! self::isQueued($u) && self::onCompany($u, (string) $of->id, self::WRITE) : self::mayWrite($u, $of);
    }

    public static function seesPrivateOf(?User $u, LegalEntity|Company $of): bool
    {
        return $of instanceof Company ? self::onCompany($u, (string) $of->id, self::PRIVATE) : self::seesPrivate($u, $of);
    }

    /** أعمدةُ الكيان المحجوبةُ عن دوره في صفحة الشركة @return list<string> */
    public static function hidden(?User $u): array
    {
        return array_keys(array_filter(self::LIKE, fn (string $f) => $u === null || hub_field_mode($u, 'companies', $f) === 'hide'));
    }

    /** اسمُ الكيان لهذا القارئ */
    public static function name(?User $u, LegalEntity $e): string
    {
        $hidden = self::hidden($u);
        $names = array_filter([in_array('name_ar', $hidden, true) ? null : $e->name_ar, in_array('name_en', $hidden, true) ? null : $e->name_en]);

        return (string) (reset($names) ?: '•••');
    }
}
