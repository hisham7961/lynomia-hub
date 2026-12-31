<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiMandate;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Ai\Verify\WordsThatGive;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * **التفويض (E-034):** دورٌ كُتب له `mandate` في `roles.php` لا يعمل إلا بتفويضٍ سارٍ كتبه المالك: لأيِّ شيء، وإلى متى، وكم جولة. يُسحب في
 * الحال، ولا يُعدَّل بل يُكتب غيرُه، ويسقط بتغيّر شروط الموظف. ولا يزيده التفويضُ حقّاً: شروطُه وسقوفُه وإيقافُه كما هي، وما يكتبه مسودةٌ تنتظر إنساناً.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Officer/{Mandates,MandateDesk,Terms}.php (أُعيدت كتابتُه: لا محرّكَ ثانياً)
 */
final class Mandates
{
    public const AUDIT_WRITE = 'تفويض موظف رقمي';

    public const AUDIT_WITHDRAW = 'سحب تفويض موظف رقمي';

    public const MAX_DAYS = 90;

    public const MAX_ROUNDS = 60;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_mandates') && SchemaCache::hasColumn('ai_runs', 'mandate_id');
    }

    /** أيلزم هذا الدورَ تفويض؟ */
    public static function needed(?string $role): bool
    {
        return (bool) (Roles::all()[(string) $role]['mandate'] ?? false);
    }

    /** السارُّ الآن، لشروطه السارية وحدَها */
    public static function live(AiDeployment $d): ?AiMandate
    {
        return self::ready() ? AiMandate::query()->where('deployment_id', $d->id)->where('version_id', (string) $d->version_id)->where('withdrawn_at', null)->where('ends_on', '>=', BusinessDate::today())->latest('written_at')->latest('id')->first() : null;
    }

    /** لماذا لا يعمل بلا تفويض؟ null = دورٌ لا يلزمه، أو له تفويضٌ سارٍ */
    public static function whyNot(AiDeployment $d): ?string
    {
        if (! self::needed($d->role_key) || self::live($d) !== null) return null;
        // القائمُ منها واحدٌ على الأكثر، فإن لم يكن فآخرُ ما سُحب
        $all = self::ready() ? AiMandate::query()->where('deployment_id', $d->id)->latest('withdrawn_at')->latest('id')->get() : collect();
        $last = $all->firstWhere('withdrawn_at', null) ?? $all->get(0);

        return match (true) {
            $last === null => 'لا يعمل بلا تفويض يكتبه المالك',
            $last->withdrawn_at !== null => 'سُحب تفويضه',
            $last->version_id !== $d->version_id => 'تغيّرت شروطه بعد التفويض، فيلزمه تفويض جديد',
            default => 'انتهى تفويضه في ' . $last->ends_on->toDateString(),
        };
    }

    /**
     * جولةٌ تأخذ مكانَها من التفويض السارّ عند أوّل خطوة، مرّةً واحدة. وإن كُتب غيرُه في أثنائها أخذته من الجديد.
     *
     * @return ?string لماذا لا تعمل، وnull = تعمل
     */
    public static function take(AiRun $r, AiDeployment $d): ?string
    {
        if (! self::needed($d->role_key)) return null;
        $m = self::live($d);
        if ($m === null) return self::whyNot($d);
        if ($r->mandate_id === $m->id) return null;
        AiMandate::query()->whereKey($m->id)->tap(fn ($q) => $q->lockForUpdate())->first(['id']);
        if (self::used($m) >= $m->rounds) return 'بلغ حدّ الجولات في تفويضه (' . $m->rounds . ')';
        $r->forceFill(['mandate_id' => $m->id])->save();

        return null;
    }

    private static function used(AiMandate $m): int
    {
        return AiRun::query()->where('mandate_id', $m->id)->count();
    }

    // ── ما يفعله المالك ──

    /** أله أن يفوّض أو يسحب؟ null = له */
    public static function mayNotWrite(User $u): ?string
    {
        return self::ready() && TwoPeople::isPerson($u) && hub_is_owner($u) ? null : 'التفويض يكتبه المالك ويسحبه وحده';
    }

    /** @param array<string, mixed> $in goal, until, rounds @return array{ok:bool, why?:string} */
    public static function write(User $u, AiDeployment $d, array $in): array
    {
        if (($no = self::mayNotWrite($u)) !== null) return ['ok' => false, 'why' => $no];
        $s = fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $goal = mb_substr(trim(Redactor::text($s('goal'))), 0, 1000);
        $until = $s('until');
        $rounds = preg_match('/^\d{1,3}$/D', $s('rounds')) === 1 ? (int) $s('rounds') : 0;
        $no = match (true) {
            ! self::needed($d->role_key) => 'هذا الدور لا يلزمه تفويض',
            $d->state !== 'active' || $d->version_id === null => 'اعتمد شروطه أولاً: التفويض لشروط سارية',
            $s('version') !== (string) $d->version_id => 'تغيّرت شروطه بعد أن فتحت الصفحة. اقرأها ثم فوّضه',
            $goal === '' => 'اكتب ما تفوّضه فيه',
            ($gives = WordsThatGive::first($goal)) !== null => 'في التفويض ما يمنحه إذناً أو يعفيه من موافقة: «' . mb_substr($gives, 0, 120) . '». أعد كتابته',
            preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) !== 1 || BusinessDate::at($until, '00:00')?->toDateString() !== $until || $until < BusinessDate::today() || $until > BusinessDate::now()->addDays(self::MAX_DAYS)->toDateString() => 'اختر نهايته من اليوم إلى ' . self::MAX_DAYS . ' يوماً',
            $rounds < 1 || $rounds > self::MAX_ROUNDS => 'اكتب عدد الجولات من 1 إلى ' . self::MAX_ROUNDS,
            default => null,
        };
        if ($no !== null) return ['ok' => false, 'why' => $no];

        return DB::transaction(function () use ($u, $d, $goal, $until, $rounds) {
            // النسخةُ تُقرأ بعد القفل: شروطٌ اعتُمدت في هذه اللحظة لم يقرأها المالك
            $now = AiDeployment::query()->whereKey($d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($now->version_id !== $d->version_id || $now->state !== 'active') return ['ok' => false, 'why' => 'تغيّرت شروطه للتو. اقرأها ثم فوّضه'];
            foreach (AiMandate::query()->where('deployment_id', $d->id)->where('withdrawn_at', null)->oldest('id')->get() as $old) $old->forceFill(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdrawn_why' => 'كُتب غيره'])->save();
            $m = AiMandate::create(['deployment_id' => $d->id, 'version_id' => $now->version_id, 'company_id' => $d->company_id, 'goal' => $goal, 'rounds' => $rounds, 'ends_on' => $until, 'written_by' => $u->id, 'written_at' => now()]);
            hub_audit(self::AUDIT_WRITE, Staff::MODULE, $d->id, $d->name, ['after' => ['mandate' => $m->id, 'until' => $until, 'rounds' => $rounds]]);

            return ['ok' => true];
        });
    }

    /** @return array{ok:bool, why?:string} */
    public static function withdraw(User $u, AiDeployment $d, string $why): array
    {
        if (($no = self::mayNotWrite($u)) !== null) return ['ok' => false, 'why' => $no];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب السحب'];

        return DB::transaction(function () use ($u, $d, $why) {
            $all = AiMandate::query()->where('deployment_id', $d->id)->where('withdrawn_at', null)->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->get();
            if ($all->isEmpty()) return ['ok' => false, 'why' => 'لا تفويض له'];
            foreach ($all as $m) $m->forceFill(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdrawn_why' => $why])->save();
            hub_audit(self::AUDIT_WITHDRAW, Staff::MODULE, $d->id, $d->name, ['reason' => $why]);

            return ['ok' => true];
        });
    }

    /** ما يُعرض في صفحة الموظف، وnull لدورٍ لا يلزمه @return array{goal:?string, until:?string, rounds:?int, used:?int, by:?string, at:?string, why_not:?string, can_write:bool}|null */
    public static function show(User $u, AiDeployment $d): ?array
    {
        if (! self::needed($d->role_key)) return null;
        $m = self::live($d);

        return ['goal' => $m?->goal, 'until' => $m?->ends_on->toDateString(), 'rounds' => $m?->rounds, 'used' => $m === null ? null : self::used($m), 'by' => $m?->written_by === null ? null : User::withTrashed()->whereKey($m->written_by)->value('name'),
            'at' => $m?->written_at?->toIso8601String(), 'why_not' => self::whyNot($d), 'can_write' => self::mayNotWrite($u) === null && $d->state === 'active'];
    }
}
