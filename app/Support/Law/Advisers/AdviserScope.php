<?php

namespace App\Support\Law\Advisers;

use App\Models\AdviserEngagement;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Contract;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\TwoPeople;

/**
 * من يفتح أوراقَ الشركة لمستشارٍ من خارجها، وعمَّ، وأيُّ الأوراق له أن يسلّمها. لا يسلّم أحدٌ ما لا يقرؤه هو.
 * وما يصل المستشارَ نفسَه في `AdviserRoom`.
 */
final class AdviserScope
{
    public const FEATURE = 'law.advisers';

    /** إذنُها على وحدة `companies` (config/hub_permissions.php) */
    public const MANAGE = 'lawAdvisers';

    /** ما يكون عنه الارتباط. وأوراقُه مرفقاتُ سجلِّه، والكيانُ أوراقُه على شركته */
    public const SUBJECTS = ['cases' => 'قضية', 'contracts' => 'عقد', 'entity' => 'كيان قانوني'];

    /** لماذا لا يفتح هذا الحسابُ الشاشة؟ null = يفتح ما يصله */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'هذه الشاشةُ لفريق المنشأة',
            ! self::isOn() => 'العملُ مع مستشارين من الخارج غيرُ مفعَّلٍ لأيِّ شركة',
            self::companyIds($u) !== [] => null,
            hub_can($u, 'companies', self::MANAGE) => 'العملُ مع مستشارين من الخارج غيرُ مفعَّلٍ لشركاتك',
            default => 'تسليمُ الأوراق إلى مستشارٍ لحامل إذنه',
        };
    }

    public static function isOn(): bool
    {
        return ModuleGate::on(self::FEATURE) !== [];
    }

    /** شركاتٌ له أن يسلّم أوراقَها. الإذنُ على مستوى الشركة، فلا يحمله من قُيِّد بمشاريع أو عملاء @return list<string> */
    public static function companyIds(?User $u): array
    {
        if ($u === null || ! TwoPeople::isPerson($u) || hub_is_client($u) || ! hub_can($u, 'companies', 'v') || ! hub_can($u, 'companies', self::MANAGE) || ! ModuleGate::isWhole($u)) return [];

        return Company::whereIn('id', CompanyFeatures::onlyEnabled(self::FEATURE, hub_company_ids($u)))->orderBy('id')->pluck('id')->map('strval')->all();
    }

    public static function manages(?User $u, string $companyId): bool
    {
        return in_array($companyId, self::companyIds($u), true);
    }

    // ── الموضوع ──

    /**
     * ما يُفتح عنه ارتباط، لمن يقرؤه: اسمُه وشركتُه وأين أوراقُه. وللكيان شركاتُه التي يديرها، يُختار منها.
     *
     * @return ?array{type: string, id: string, name: string, companies: list<string>, url: string}
     */
    public static function subject(User $u, string $type, string $id): ?array
    {
        if (! isset(self::SUBJECTS[$type]) || $id === '') return null;
        $mine = self::companyIds($u);
        if ($type === 'entity') {
            $e = EntityScope::query($u)->find($id);
            $of = $e === null ? [] : array_values(array_intersect(EntityScope::openCompanies($e), $mine));

            return $e === null || $of === [] ? null : ['type' => $type, 'id' => (string) $e->id, 'name' => EntityScope::name($u, $e), 'companies' => $of, 'url' => route('law.entity', $e->id)];
        }
        $row = hub_read($type, $u)?->where('id', $id)->orderBy('id')->first(['id', 'company_id', 'title']);

        return $row === null || ! in_array((string) $row->company_id, $mine, true) ? null
            : ['type' => $type, 'id' => (string) $row->id, 'name' => FieldMask::hidden($type, 'title', $u) ? 'بلا عنوانٍ يظهر لك' : (string) $row->title, 'companies' => [(string) $row->company_id], 'url' => route('m.show', [$type, $row->id])];
    }

    /** أين أوراقُ الموضوع وآراؤه @return array{0: string, 1: string} الوحدةُ والسجلّ */
    public static function folder(AdviserEngagement $e): array
    {
        return $e->subject_type === 'entity' ? ['companies', (string) $e->company_id] : [$e->subject_type, (string) $e->subject_id];
    }

    /** ما يزال الموضوعُ لشركة الارتباط؟ نُقل أو حُذف فأُغلق معه */
    public static function holds(AdviserEngagement $e): bool
    {
        if (! Company::whereKey($e->company_id)->exists()) return false;
        if ($e->subject_type === 'entity') return LegalEntity::whereKey($e->subject_id)->whereHas('verified', fn ($l) => $l->where('company_id', $e->company_id))->exists();

        return self::rows($e->subject_type)?->whereKey($e->subject_id)->where('company_id', $e->company_id)->exists() ?? false;
    }

    /** القدرةُ لشركته، والموضوعُ ما يزال لها */
    public static function live(AdviserEngagement $e): bool
    {
        return CompanyFeatures::on(self::FEATURE, (string) $e->company_id) && self::holds($e);
    }

    /** السجلاتُ القائمة، بلا ما حُذف @return \Illuminate\Database\Eloquent\Builder<LegalCase>|\Illuminate\Database\Eloquent\Builder<Contract>|null */
    private static function rows(string $type): ?\Illuminate\Database\Eloquent\Builder
    {
        return match ($type) {
            'cases' => LegalCase::query(), 'contracts' => Contract::query(), default => null,
        };
    }

    // ── الارتباطات ──

    /** @return \Illuminate\Support\Collection<int, AdviserEngagement> ما يديره هذا الحساب، الأحدثُ أوّلاً */
    public static function list(User $u): \Illuminate\Support\Collection
    {
        $all = AdviserEngagement::whereIn('company_id', self::companyIds($u))->with(['company', 'user'])->orderByDesc('created_at')->orderByDesc('id')->limit(300)->get();
        $seen = [];
        foreach ($all->groupBy('subject_type') as $type => $rows) {
            $ids = $rows->pluck('subject_id')->unique()->all();
            foreach (self::readable($u, (string) $type, $ids) as $id) $seen[$type . $id] = true;
        }

        return $all->filter(fn (AdviserEngagement $e) => isset($seen[$e->subject_type . $e->subject_id]))->values()->toBase();
    }

    public static function find(User $u, string $id): AdviserEngagement
    {
        $e = AdviserEngagement::whereIn('company_id', self::companyIds($u))->findOr($id, fn () => abort(404, EntityScope::GONE));
        abort_if(self::readable($u, $e->subject_type, [$e->subject_id]) === [], 404, EntityScope::GONE);

        return $e;
    }

    /** ما يقرؤه من الموضوعات، ومعها ما حُذف: يبقى ارتباطُه يُرى ويُنهى @param array<int, string> $ids @return list<string> */
    private static function readable(User $u, string $type, array $ids): array
    {
        if ($type === 'entity') return EntityScope::query($u)->whereIn('id', $ids)->orderBy('id')->pluck('id')->map('strval')->all();
        $q = hub_read($type, $u);
        if ($q === null) return [];
        $gone = array_diff($ids, self::rows($type)?->whereIn('id', $ids)->orderBy('id')->pluck('id')->map('strval')->all() ?? []);

        return array_values([...$q->whereIn('id', $ids)->orderBy('id')->pluck('id')->map('strval')->all(), ...$gone]);
    }

    // ── الأوراق ──

    /** ما يملك أن يسلّمه من أوراق الموضوع: يقرؤها هو، ولم تُحجب @return \Illuminate\Support\Collection<string, Attachment> */
    public static function papers(User $u, AdviserEngagement $e): \Illuminate\Support\Collection
    {
        [$module, $record] = self::folder($e);
        if (! hub_can($u, $module, 'v')) return collect();
        $q = DocumentPolicy::known(Attachment::where('module', $module)->where('record_id', $record), $u, 'attachments');

        return DocumentPolicy::filterListable($u, $q->orderBy('sort')->orderBy('created_at')->orderBy('id')->get())
            // ومحتواها محتوى ورقةٍ سريةٍ في موضعٍ آخر: من لا يحمل الإذنَ لا يسلّمها، ولا يُقال له لماذا
            ->reject(fn (Attachment $a) => $a->av_status === 'infected' || (! DocumentPolicy::opensPrivileged($u) && self::isPrivileged($a)))->keyBy('id')->toBase();
    }

    /** أسريةٌ مهنياً هي؟ بوسمها، أو لأنّ محتواها محتوى ورقةٍ موسومةٍ في موضعٍ آخر */
    public static function isPrivileged(Attachment $a): bool
    {
        return DocumentPolicy::privileged($a) || Privilege::heldContent($a->checksum);
    }
}
