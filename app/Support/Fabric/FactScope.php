<?php

namespace App\Support\Fabric;

use App\Models\User;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\MirrorScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **البابُ الوحيد إلى حقائق المصادر** — كلُّ شاشةٍ ومؤشّرٍ وأداةِ ذكاءٍ وتنبيهٍ يأخذ صفوفَه من هنا.
 *
 * يُقرأ النوعُ متى اجتمع:
 *  ١) شرطُ أرقام الشركة القائم (`MirrorScope::denied`): حسابٌ داخليٌّ يرى المستنداتِ الماليّةَ ومبالغَها، غيرُ مقيَّدٍ بعملاءَ أو مشاريع؛
 *  ٢) رؤيةُ وحدات المجال وحقلِه، كما في `AREAS`؛
 *  ٣) شركةٌ مسموحةٌ له، والقدرةُ مفعَّلةٌ فيها.
 * والشركةُ شركةُ المصدر لحظةَ دخول الحقيقة: مصدرٌ أُسند بعدها إلى أخرى لا ينقل ما مضى.
 */
final class FactScope
{
    public const FEATURE = 'connect.sources';

    /** لكلِّ مجالٍ ما يلزم فوق الشرط العامّ. حقلُ `field` محجوباً = المجالُ كلُّه محجوب */
    public const AREAS = [
        'selling' => ['modules' => [], 'no' => ''],
        'payments' => ['modules' => ['banks'], 'no' => 'لا تملك رؤيةَ البنوك والصناديق', 'field' => ['banks', 'balance', 'الأرصدةُ محجوبةٌ عن دورك']],
        'bank' => ['modules' => ['banks'], 'no' => 'لا تملك رؤيةَ البنوك والصناديق', 'field' => ['banks', 'balance', 'الأرصدةُ محجوبةٌ عن دورك']],
        'books' => ['modules' => ['entries', 'accounts2'], 'no' => 'لا تملك رؤيةَ القيود ودليل الحسابات'],
        'logistics' => ['modules' => ['stock', 'purchases'], 'no' => 'لا تملك رؤيةَ المخزون والمشتريات', 'field' => ['stock', 'qty', 'الكميّاتُ محجوبةٌ عن دورك']],
        'marketing' => ['modules' => ['social', 'posts'], 'no' => 'لا تملك رؤيةَ التسويق', 'field' => ['posts', 'spend', 'الإنفاقُ محجوبٌ عن دورك']],
        'technology' => ['modules' => ['subs', 'servers'], 'no' => 'لا تملك رؤيةَ الاشتراكات والسيرفرات', 'field' => ['subs', 'amount', 'كلفةُ الاشتراكات محجوبةٌ عن دورك']],
        'process' => ['modules' => ['projects', 'tasks'], 'no' => 'لا تملك رؤيةَ المشاريع والمهام'],
    ];

    /** ما يحمل رقمَ دفعةٍ أو طلبٍ يتبعه */
    private const FOLLOWS = ['charge_key' => 'charges', 'order_key' => 'orders'];

    /** أقامت جداولُها؟ كودُ الإصدار يعمل دقائقَ قبل هجرته، والجدولُ الزمنيُّ يدور فيها */
    public static function isReady(): bool
    {
        return SchemaCache::hasTable('fabric_records') && SchemaCache::hasTable('reconciliation_steps');
    }

    /** لماذا لا يقرأ هذا الحسابُ هذا المجال؟ null = يقرؤه (في شركاته) */
    public static function denied(string $area, ?User $u): ?string
    {
        $a = self::AREAS[$area] ?? throw new \InvalidArgumentException("مجالٌ غيرُ معروف: {$area}");
        if (($no = MirrorScope::denied($u)) !== null) return $no;
        foreach ($a['modules'] as $module) if (! hub_can($u, $module, 'v')) return $a['no'];
        if (isset($a['field']) && hub_field_mode($u, $a['field'][0], $a['field'][1]) === 'hide') return $a['field'][2];

        return null;
    }

    /** بيانُ حركة البنك والطرفُ الآخرُ فيها: حقُّ من يرى رقمَ الحساب */
    public static function seesBankWords(?User $u): bool
    {
        return self::denied('bank', $u) === null && hub_field_mode($u, 'banks', 'iban') !== 'hide';
    }

    /** الشركاتُ التي يقرأ فيها هذا المجالَ الآن @param list<string>|null $only تضييقٌ لا يوسّع @return list<string> */
    public static function companies(string $area, ?User $u, ?array $only = null): array
    {
        if (self::denied($area, $u) !== null) return [];
        $allowed = hub_company_ids($u);
        if ($only !== null) $allowed = $allowed === null ? array_values($only) : array_values(array_intersect($allowed, $only));

        return CompanyFeatures::onlyEnabled(self::FEATURE, $allowed);
    }

    /**
     * صفوفُ نوعٍ يراها هذا الحساب: القائمُ منها، بلا ما ذهب من مصدره وبلا ما كان تجربة.
     * الحقولُ الممنوعة (`Dataset::withheld`) لا تُعرض من هنا: من يعرض بيانَ البنك يسأل `seesBankWords` أوّلاً.
     *
     * @param  list<string>|null  $only
     */
    public static function query(string $dataset, ?User $u, ?array $only = null): Builder
    {
        $set = Datasets::get($dataset);

        return self::standing($set, self::companies($set->area, $u, $only));
    }

    /** أهي مفعَّلةٌ لهذه الشركة؟ وما دخل قبل إطفائها يبقى ولا يُقرأ */
    public static function isOn(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId);
    }

    /** للعمل المجدول بلا مستخدم. ناتجُه لا يُعرض على أحدٍ إلا بعد `denied`/`companies` على قارئه */
    public static function forCompany(string $dataset, string $companyId): Builder
    {
        return self::standing(Datasets::get($dataset), self::isOn($companyId) ? [$companyId] : []);
    }

    /** @param list<string> $companies */
    private static function standing(Dataset $set, array $companies): Builder
    {
        $table = $set->table();

        return self::withoutTrials($set, DB::table($table)->whereIn("{$table}.company_id", $companies)->whereNull("{$table}.gone_at"), $table);
    }

    /**
     * بلا ما كان تجربة: ما قاله المصدرُ عن الشيء نفسه، وحيث سكت فما يتبع دفعةً أو طلباً من المصدر نفسه كان تجربة. مبلغٌ
     * رُدّ عن دفعةٍ تجريبيةٍ ليس مالاً، ولا شيءَ فيه يقول ذلك.
     *
     * @param  string  $as  اسمُ جدول النوع في السؤال
     */
    public static function withoutTrials(Dataset $set, Builder $q, string $as): Builder
    {
        $silent = function (Builder $w) use ($set, $as): void {
            foreach (array_intersect_key(self::FOLLOWS, $set->fields) as $field => $of) {
                $w->whereNotExists(fn (Builder $x) => $x->selectRaw('1')->from(Datasets::get($of)->table(), 'tried')->whereColumn('tried.company_id', "{$as}.company_id")
                    ->whereColumn('tried.connect_source_id', "{$as}.connect_source_id")->whereColumn('tried.key', "{$as}.{$field}")->where('tried.is_test', true));
            }
        };
        if (! isset($set->fields['is_test'])) return tap($q, $silent);

        return $q->where(fn (Builder $w) => $w->where("{$as}.is_test", false)->orWhere(fn (Builder $n) => tap($n->whereNull("{$as}.is_test"), $silent)));
    }
}
