<?php

namespace App\Support\Group;

use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\User;
use App\Support\Access\OneCompany;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/{Access/GroupView,Consolidation/Reach}.php
 *
 * **البابُ الوحيد إلى مجموعات الشركات.** لا يعرف أحدٌ بوجود مجموعةٍ ولا اسمَها ولا رقماً منها حتى يصل إلى أعضائها كلِّهم في
 * الفترة المسؤول عنها: من رأى المجموعَ وشركاتِه عرف ما لا يراه بالطرح. وما لا يصله يُقال فيه ما يُقال عمّا لا وجودَ له.
 */
final class Groups
{
    public const FEATURE = 'finance.groups';

    /** مفتاحُ الدور على وحدة `companies` */
    public const READ = 'groupView';

    public const GONE = 'لا مجموعةَ بهذا الرابط ضمن ما تراه';

    public const ONE = 'هذا القسمُ يجمع أرقامَ شركاتٍ معاً، ودورُك يعرض شركةً واحدةً في كلِّ مرّة';

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('company_groups') && SchemaCache::hasTable('company_group_members');
    }

    /** لماذا لا يفتح هذا القسم؟ */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'مجموعاتُ الشركات لفريق المنشأة',
            ! hub_can($u, 'companies', 'v') || ! hub_can($u, 'companies', self::READ) => 'لا تملك قراءةَ مجموعات الشركات',
            ! ModuleGate::isWhole($u) => 'حسابُك محدودٌ بعملاءَ أو مشاريع، والمجموعةُ على مستوى الشركات',
            ! OneCompany::combines($u) => self::ONE,
            default => null,
        };
    }

    /** الشركاتُ المفعَّلةُ التي يصلها @return list<string> */
    public static function reach(?User $u): array
    {
        return $u === null || self::denied($u) !== null || ! self::areReady() ? [] : CompanyFeatures::onlyEnabled(self::FEATURE, hub_company_ids($u));
    }

    /** أيظهر القسمُ في قائمته؟ */
    public static function offers(?User $u): bool
    {
        return self::reach($u) !== [] || ($u !== null && hub_is_owner($u) && self::areReady());
    }

    /**
     * ما يراه من المجموعات في فترة: كلُّ عضوٍ كان فيها يوماً منها ضمن ما يصله. ومجموعةٌ لا عضوَ لها في الفترة لا تُقرأ لها.
     *
     */
    public static function query(?User $u, string $from, string $to)
    {
        $mine = self::reach($u);
        if ($mine === []) return CompanyGroup::query()->whereRaw('1 = 0');
        $in = fn (Builder $m) => $m->whereNull('withdrawn_at')->during($from, $to);

        return CompanyGroup::query()->whereHas('members', fn (Builder $m) => $in($m))->whereDoesntHave('members', fn (Builder $m) => $in($m)->whereNotIn('company_id', $mine));
    }

    /** المجموعةُ لمن يصلها في هذه الفترة، أو ٤٠٤ بلا فرقٍ بين غيابها ومنعها */
    public static function find(?User $u, string $id, string $from, string $to): CompanyGroup
    {
        return self::query($u, $from, $to)->findOr($id, fn () => abort(404, self::GONE));
    }

    /** أيصل إلى كلِّ من كان عضواً فيها يوماً؟ من يغيّر أعضاءَها يعرفهم كلَّهم */
    public static function reachesAll(?User $u, CompanyGroup $g): bool
    {
        $all = $g->members()->orderBy('id')->pluck('company_id')->map('strval')->unique()->all();

        return $all !== [] && array_diff($all, self::reach($u)) === [];
    }

    /** يكتب المجموعةَ من يُعدّ حساباتها: تحريرُ القيود بلا موافقةٍ مسبقة @param list<string> $companies ما تمسُّه الكتابة */
    public static function mayWrite(?User $u, array $companies = []): bool
    {
        return $u !== null && self::denied($u) === null && hub_can($u, 'entries', 'e') && ! hub_needs_approval($u, 'entries', 'e') && array_diff($companies, self::reach($u)) === [];
    }

    /** أعضاؤها في فترة: الأمُّ أوّلاً ثم الأقدم @return Collection<int, CompanyGroupMember> */
    public static function members(CompanyGroup $g, string $from, string $to): Collection
    {
        return CompanyGroupMember::query()->where('group_id', $g->id)->whereNull('withdrawn_at')->during($from, $to)
            ->orderByDesc('is_head')->orderBy('from_day')->orderBy('company_id')->orderBy('id')->get()->toBase();
    }

    /** أسماءُ شركاتٍ لهذا القارئ. ومن حُجب عنه الاسمُ يراها بأرقامها @param iterable<string> $ids @return array<string, string> */
    public static function names(?User $u, iterable $ids): array
    {
        $ids = array_values(array_unique([...$ids]));
        $names = Company::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'name_ar', 'name_en'])->keyBy('id')->map(fn ($c) => (string) ($c->name_ar ?: $c->name_en))->all();
        $hidden = $u === null || hub_field_mode($u, 'companies', 'nameAr') === 'hide';
        $out = [];
        foreach ($ids as $n => $id) $out[$id] = $hidden ? 'شركة ' . ($n + 1) : ($names[$id] ?? 'شركةٌ حُذفت');

        return $out;
    }
}
