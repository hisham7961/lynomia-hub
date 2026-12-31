<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/StandingGrant.php
 *
 * **أيُّ المنح المؤرَّخة تصحّ الآن؟** المكانُ الواحد الذي يقولها، وتسأله `hub_company_ids`.
 *
 * من بدأت له منحةٌ يوماً صار مقيَّداً: إن انتهت منحُه ولا قائمةَ دائمةً له فله `[]` (لا شيء) لا `null` (الكلّ).
 * ومنحةٌ لم تبدأ بعد، أو سُحبت قبل أن تبدأ، لا تقيّد أحداً.
 *
 * الموعدُ يُقرأ عند كلِّ سؤالٍ لا بمهمّةٍ مجدولة. والصفوفُ تُقرأ مرّةً في الطلب لكلِّ الأشخاص: النسخةُ
 * `scoped` فتُنسى مع كلِّ طلبٍ وكلِّ عملٍ في الطابور، وتُعاد قراءتُها بعد دقيقةٍ في عمليّةٍ طويلة.
 */
final class CompanyGrants
{
    /** ما يُقال لمن لا شركةَ له الآن، ولا منحةَ له تبدأ لاحقاً (`none`) */
    public const NONE = 'لا شركة في نطاقك الآن: انتهت مدةُ ما مُنح لك أو سُحب. اطلب تجديده من مدير المستخدمين.';

    /** ولمن لم تُكتب له شركةٌ قطّ (`CompanyReach`) */
    public const UNSET = 'لم تُحدَّد لحسابك شركةٌ بعد، فلا يظهر لك سجلّ. اطلبها من مدير المستخدمين.';

    private const KEEP = 60;

    /** @var array<string, array{begun: bool, open: list<array{string, int, int}>, acts: string}>|null أبدأت له منحةٌ يوماً؟ و[الشركة، البداية، النهاية] لما لم ينتهِ، وبصمةُ أفعاله في الشركات */
    private ?array $rows = null;

    private int $readAt = 0;

    /**
     * القائمةُ الدائمة ومعها ما يصحّ من المنح الآن.
     *
     * @param  list<string>  $lasting
     * @return list<string>|null null لمن لا قيدَ عليه
     */
    public static function over(mixed $user, array $lasting): ?array
    {
        // هويّةٌ في الذاكرة (موظفٌ رقميّ بإذن صاحبه، قارئُ خطّة) محصورةٌ بما كُتب لها فلا تتّسع بمنحة صاحبها
        $given = $user instanceof User && $user->exists ? app(self::class)->standing((string) $user->getKey()) : null;
        if ($given === null) return $lasting ?: (CompanyReach::none($user) ? [] : null);

        return array_values(array_unique([...$lasting, ...$given]));
    }

    /** شركاتُ شخصٍ كما تصفه شاشاتُ الإدارة: قائمتُه المكتوبة ومنحُه، مالكاً كان أو غيرَ مالك @return list<string>|null */
    public static function listed(mixed $u): ?array
    {
        return self::over($u, self::written($u));
    }

    /** ما هو له على الدوام، وبه وحدَه يمنح غيرَه على الدوام @return list<string>|null null لمن لا قيدَ عليه */
    public static function lasting(?User $u): ?array
    {
        return $u === null || hub_company_ids($u) === null ? null : self::written($u);
    }

    /** الشركةُ التي يُنسب إليها ما يكتبه المقيَّد. ومن لا شركةَ له الآن لا يكتب: بلا نسبةٍ يقرؤه الجميع */
    public static function home(?User $u): ?string
    {
        $mine = $u === null ? null : hub_company_ids($u);
        abort_if($mine === [], 403, self::none($u));

        return $mine[0] ?? null;
    }

    /** أيُعرض عليه «جديد» في هذه الوحدة؟ من لا شركةَ له الآن يُردّ عند الحفظ (`ModuleTenancy::inheritCompany`)، فلا يُدعى إليه */
    public static function mayAdd(?User $u, string $module): bool
    {
        return hub_can($u, $module, 'a') && ($module === 'companies' || ! hub_company_col($module) || hub_company_ids($u) !== []);
    }

    /** ما يُقال لمن لا شركةَ له الآن: متى تُفتح له إن كان لها موعد، وإلا فلماذا أُغلقت */
    public static function none(?User $u): string
    {
        $next = $u === null ? null : self::next($u);

        if ($next === null && $u !== null && ! (app(self::class)->rows()[(string) $u->getKey()]['begun'] ?? false) && self::written($u) === []) return self::UNSET;

        return $next === null ? self::NONE : 'لا شركة في نطاقك الآن. تُفتح لك شركةٌ يوم ' . $next->format('Y-m-d') . '.';
    }

    /** بدايةُ أقربِ منحةٍ له لم تبدأ بعد */
    public static function next(User $u): ?Carbon
    {
        $t = now()->getTimestamp();
        $later = array_filter(array_column(app(self::class)->rows()[(string) $u->getKey()]['open'] ?? [], 1), fn (int $from) => $from > $t);

        return $later === [] ? null : Carbon::createFromTimestamp(min($later), config('app.timezone'));
    }

    /** يُلحق بنسخة المزامنة: جوالُ من تحدّه منحُه يعيد مزامنتَه كاملةً حين يتغيّر ما هو له. وبلا منحٍ فراغ */
    public static function stamp(mixed $u): string
    {
        $on = $u instanceof User ? app(self::class)->standing((string) $u->getKey()) : null;

        return ($on === null ? '' : '-g' . substr(hash('sha256', implode(',', self::listed($u) ?? [])), 0, 10)) . str_replace(':', '-', $u instanceof User && $u->is(auth()->user()) ? OneCompany::key() : '');
    }

    /** أله فعلٌ في شركةٍ بعينها فوق دوره؟ من القراءة نفسِها، فلا استعلامَ لمن لا فعلَ له (`CompanyAuthority`) */
    public static function holdsActs(User $u): bool
    {
        return (app(self::class)->rows()[(string) $u->getKey()]['acts'] ?? '') !== '';
    }

    /** يدخل في مفتاح كلِّ محفوظٍ يتبع الصلاحية: منحةٌ بدأت أو انتهت لا تُقدَّم بعدها شاشةٌ حُسبت قبلها. وبلا منحٍ فراغ */
    public static function epoch(): string
    {
        $all = app(self::class)->rows();
        if ($all === []) return OneCompany::key();
        $now = [];
        foreach ($all as $id => $r) $now[] = $id . '=' . implode(',', app(self::class)->standing((string) $id) ?? ['*']) . $r['acts'];
        sort($now);

        return ':g' . substr(hash('sha256', implode('|', $now)), 0, 12) . OneCompany::key();
    }

    /** المنحُ التي بدأت ولم يُرفع قيدُها — بها يصير صاحبُها مقيَّداً. وما سُحب قبل أن يبدأ لم يقع */
    public static function begun(): Builder
    {
        return DB::table('user_company_grants')->whereNull('lifted_at')->where('starts_at', '<=', now())
            ->where(fn (Builder $w) => $w->whereNull('revoked_at')->orWhereColumn('revoked_at', '>=', 'starts_at'));
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::class);
    }

    /** @return list<string> */
    private static function written(mixed $u): array
    {
        $ids = is_array($u->companies) ? $u->companies : (json_decode((string) ($u->companies ?? '[]'), true) ?: []);

        return array_values(array_filter(array_map('strval', $ids)));
    }

    /** ما يصحّ لهذا الشخص الآن، أو null إن لم تبدأ له منحةٌ يوماً @return list<string>|null */
    private function standing(string $userId): ?array
    {
        $mine = $this->rows()[$userId] ?? null;
        $t = now()->getTimestamp();
        $begun = array_filter($mine['open'] ?? [], fn (array $r) => $r[1] <= $t);
        if ($begun === [] && ! ($mine['begun'] ?? false)) return null;
        $on = array_column(array_filter($begun, fn (array $r) => $t <= $r[2]), 0);
        sort($on);

        return array_values(array_unique($on));
    }

    /** @return array<string, array{begun: bool, open: list<array{string, int, int}>, acts: string}> */
    private function rows(): array
    {
        $t = now()->getTimestamp();
        if ($this->rows !== null && $t >= $this->readAt && $t - $this->readAt < self::KEEP) return $this->rows;
        $this->readAt = $t;
        if (! SchemaCache::hasTable('user_company_grants')) return $this->rows = [];

        // استعلامٌ واحد: صفٌّ لكلِّ من بدأت له منحةٌ يوماً، ومعه ما لم ينتهِ من منحه — لا التاريخُ كلُّه
        $ever = self::begun()->distinct()
            ->select('user_id', DB::raw('NULL as company_id'), DB::raw('NULL as starts_at'), DB::raw('NULL as ends_at'), DB::raw('0 as acts'));
        $open = DB::table('user_company_grants')->whereNull('lifted_at')->whereNull('revoked_at')->where('ends_at', '>=', now())
            ->select('user_id', 'company_id', 'starts_at', 'ends_at', DB::raw('0 as acts'));
        $all = $ever->unionAll($open);
        // وصفٌّ لكلِّ من له أفعالٌ في شركاتٍ بعينها: عددُها وآخرُها، وهي نفسُها تُقرأ لصاحبها وحدَه حين يُسأل
        if (SchemaCache::hasTable('user_company_permissions')) {
            $all->unionAll(DB::table('user_company_permissions')->whereNull('revoked_at')->where(fn (Builder $w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
                ->groupBy('user_id')->select('user_id', DB::raw('NULL as company_id'), DB::raw('MAX(created_at) as starts_at'), DB::raw('NULL as ends_at'), DB::raw('COUNT(*) as acts')));
        }
        $rows = [];
        foreach ($all->get() as $r) {
            $rows[(string) $r->user_id] ??= ['begun' => false, 'open' => [], 'acts' => ''];
            if ((int) $r->acts > 0) {
                $rows[(string) $r->user_id]['acts'] = '~' . $r->acts . '@' . $r->starts_at;
            } elseif ($r->company_id === null) {
                $rows[(string) $r->user_id]['begun'] = true;
            } else {
                $rows[(string) $r->user_id]['open'][] = [(string) $r->company_id, Carbon::parse($r->starts_at)->getTimestamp(), Carbon::parse($r->ends_at)->getTimestamp()];
            }
        }

        return $this->rows = $rows;
    }
}
