<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/StandingGrant.php
 *
 * **أيُّ المنح المؤرَّخة تصحّ الآن؟** المكانُ الواحد الذي يقولها، وتسأله `hub_company_ids`.
 *
 * من مُنح يوماً صار مقيَّداً: إن انتهت منحُه ولا قائمةَ دائمةً له فله `[]` (لا شيء) لا `null` (الكلّ).
 *
 * الموعدُ يُقرأ عند كلِّ سؤالٍ لا بمهمّةٍ مجدولة. والصفوفُ تُقرأ مرّةً في الطلب لكلِّ الأشخاص: النسخةُ
 * `scoped` فتُنسى مع كلِّ طلبٍ وكلِّ عملٍ في الطابور، وتُعاد قراءتُها بعد دقيقةٍ في عمليّةٍ طويلة.
 */
final class CompanyGrants
{
    /** ما يُقال لمن لا شركةَ له الآن */
    public const NONE = 'لا شركة في نطاقك الآن: انتهت مدةُ ما مُنح لك. اطلب تجديده من مدير المستخدمين.';

    private const KEEP = 60;

    /** @var array<string, list<array{string, int, int}>>|null لكلِّ من مُنح يوماً: [الشركة، البداية، النهاية] لما لم ينتهِ */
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
        if ($given === null) return $lasting ?: null;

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
        abort_if($mine === [], 403, self::NONE);

        return $mine[0] ?? null;
    }

    /** يدخل في مفتاح كلِّ محفوظٍ يتبع الصلاحية: منحةٌ بدأت أو انتهت لا تُقدَّم بعدها شاشةٌ حُسبت قبلها. وبلا منحٍ فراغ */
    public static function epoch(): string
    {
        $all = app(self::class)->rows();
        if ($all === []) return '';
        $now = [];
        foreach (array_keys($all) as $id) $now[] = $id . '=' . implode(',', app(self::class)->standing((string) $id) ?? []);
        sort($now);

        return ':g' . substr(hash('sha256', implode('|', $now)), 0, 12);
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

    /** ما يصحّ لهذا الشخص الآن، أو null إن لم يُمنح يوماً @return list<string>|null */
    private function standing(string $userId): ?array
    {
        $mine = $this->rows()[$userId] ?? null;
        if ($mine === null) return null;
        $t = now()->getTimestamp();
        $on = array_column(array_filter($mine, fn (array $r) => $r[1] <= $t && $t <= $r[2]), 0);
        sort($on);

        return array_values(array_unique($on));
    }

    /** @return array<string, list<array{string, int, int}>> */
    private function rows(): array
    {
        $t = now()->getTimestamp();
        if ($this->rows !== null && $t >= $this->readAt && $t - $this->readAt < self::KEEP) return $this->rows;
        $this->readAt = $t;
        if (! SchemaCache::hasTable('user_company_grants')) return $this->rows = [];

        // استعلامٌ واحد: صفٌّ لكلِّ من مُنح يوماً، ومعه ما لم ينتهِ من منحه — لا التاريخُ كلُّه
        $ever = DB::table('user_company_grants')->whereNull('lifted_at')->distinct()
            ->select('user_id', DB::raw('NULL as company_id'), DB::raw('NULL as starts_at'), DB::raw('NULL as ends_at'));
        $open = DB::table('user_company_grants')->whereNull('lifted_at')->whereNull('revoked_at')->where('ends_at', '>=', now())
            ->select('user_id', 'company_id', 'starts_at', 'ends_at');
        $rows = [];
        foreach ($ever->unionAll($open)->get() as $r) {
            $rows[(string) $r->user_id] ??= [];
            if ($r->company_id !== null) {
                $rows[(string) $r->user_id][] = [(string) $r->company_id, Carbon::parse($r->starts_at)->getTimestamp(), Carbon::parse($r->ends_at)->getTimestamp()];
            }
        }

        return $this->rows = $rows;
    }
}
