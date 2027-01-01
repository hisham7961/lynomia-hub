<?php

namespace App\Support\Ai\Brief;

use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Auditor\AuditorAi;
use App\Support\Ai\Auditor\Text;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Verify\AnswerFigures;
use App\Support\Ai\Verify\Checks\CheckList;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\KpiCentre;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **الموجزُ التنفيذيّ الأسبوعيّ — «خمسةُ أمورٍ تحتاج قرارَك هذا الأسبوع»** (docs/ai-hub/47 §العمود و — المرحلة ٧).
 *
 * لا يُعيد جمعَ ما يُجمَع: يقرأ **إشاراتِ مركز الفعل** (`ActionCenter::signals`) بعين المالك نفسِه — فالنطاقُ
 * موروثٌ لا مخترَق — ومعها حصادَ خطّة الذكاء: اقتراحاتٌ تنتظر، والتزاماتٌ مُصعَّدة، ومؤشّراتٌ خارج الهدف،
 * ومخاطرُ ملفّات الفهم. ونداءٌ واحدٌ يرتّب ويختار خمسةً بسببها و«القرارِ المطلوب»، ورابطُ كلِّ بندٍ من إشارته
 * (رقمُ البند يُحال على الخادم — لا رابطَ من النموذج). صباحَ الأحد إشعارٌ للمالك، والصفحة `/ai/brief`.
 *
 * **ولا يسقط كلُّه** (C-039): الأقسامُ تُحسب أوّلاً (`BriefSections`) والنموذجُ يصوغ. فإن أُطفئ الذكاءُ أو تعذّر
 * النداءُ صدرت الأمورُ من التنبيهات نفسِها بترتيب شدّتها (`counted`)، وقسمٌ تعذّرت قراءتُه يُسمّى.
 */
final class ExecBrief
{
    public const FEATURE = 'exec_brief';

    public const KIND = 'exec_brief';

    public const MAX_SIGNALS = 60;

    private const TOP = 5;

    /** حرفٌ معطوبٌ في سطرٍ لا يُسقط الموجزَ كلَّه من الحفظ */
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** صاغه النموذج */
    public const PHRASED = 'ok';

    /** صدر من التنبيهات بلا صياغة، و`error_code` سببُه */
    public const COUNTED = 'counted';

    public const SYSTEM = 'أنت مساعدٌ تنفيذيّ لمالك الشركة. تتسلّم "signals" (تنبيهاتُ النظام، كلٌّ برقمه "n" وشدّته وعنوانه وسببه) و"ai" '
        . '(أعدادُ ما ينتظر من اقتراحات الذكاء والالتزامات المصعَّدة، والمؤشّراتُ خارج الهدف، ومخاطرُ المشاريع). '
        . 'اختر **خمسةَ أمورٍ على الأكثر تحتاج قرارَ المالك هذا الأسبوع** — الأعلى أثراً لا الأكثر عدداً، ولا تكرّر أمراً. '
        . 'الشكل: {"items": [{"n": رقمُ الإشارة التي يستند إليها أو null، "title": عنوانٌ قصير، "why": لماذا الآن في جملة، '
        . '"decision": القرارُ المطلوب من المالك في جملة}]}.';

    public static function ready(): bool
    {
        return SchemaCache::hasTable('exec_briefs');
    }

    public static function enabled(): bool
    {
        return self::ready() && (string) setting('ai.exec_brief', '0') === '1';
    }

    public static function week(): string
    {
        return now()->format('o-\WW');
    }

    /** المالكون الفعّالون — مستلمو الموجز */
    public static function owners()
    {
        $roles = Role::query()->where('is_owner', true)->pluck('id')->all();

        return User::query()->whereIn('role_id', $roles)->where('status', 'نشط')->orderBy('id')->get();
    }

    /** @return array{built: int, notified: int, code: ?string} `code` = لماذا لم يصُغه النموذج */
    public static function run(bool $dry = false, bool $force = false, ?User $only = null): array
    {
        $out = ['built' => 0, 'notified' => 0, 'code' => null];
        if (! self::ready()) return $out;

        foreach ($only ? [$only] : self::owners() as $u) {
            if (! $u instanceof User) continue;
            $had = DB::table('exec_briefs')->where('user_id', $u->id)->where('week', self::week())->value('status');
            // بناه بيده قبل موعده لم يُشعَر به: ما قيل له هو الحدّ، لا وجودُ الموجز
            $told = DB::table('notifications_hub')->where('user_id', $u->id)->where('kind', self::KIND)->where('created_at', '>=', now()->startOfWeek(\Carbon\CarbonInterface::MONDAY))->exists();
            if ($had === self::PHRASED && $told && ! $force) continue;
            if ($dry) { $out['built']++; continue; }

            $r = self::build($u);
            $out['built']++;
            $out['code'] = $r['code'] ?? $out['code'];
            // إشعارٌ واحدٌ في الأسبوع، ولو أُعيد بناؤه بعد أن صدر بلا صياغة
            if (! $only && ! $told) {
                $says = $r['count'] > 0 ? Counted::of($r['count'], 'matter') . ' بانتظار قرارك' : $r['says'];
                hub_notify((string) $u->id, self::KIND, '🗓️ موجزُ الأسبوع جاهز' . ($says === null ? '' : ': ' . $says)
                    . ($r['missing'] === [] ? '' : '. وتعذّرت قراءةُ: ' . implode('، ', $r['missing'])) . '. افتحه من «موجز الأسبوع».', null, null, ['repeat_key' => self::KIND . ':' . self::week()]);
                $out['notified']++;
            }
        }

        return $out;
    }

    /** @return array{count: int, code: ?string, missing: list<string>, says: ?string} `says` = ما قُرئ من التنبيهات، و`null`: لم تُقرأ */
    public static function build(User $u): array
    {
        $r = self::everywhere(fn () => app(BriefSections::class)->read($u));
        [$items, $code] = self::phrased($r['signals'], $r['ai']);
        $items ??= array_map(self::plain(...), array_slice($r['signals'], 0, self::TOP));

        DB::table('exec_briefs')->updateOrInsert(['user_id' => (string) $u->id, 'week' => self::week()], [
            'id' => DB::table('exec_briefs')->where('user_id', $u->id)->where('week', self::week())->value('id') ?? (string) Str::uuid(),
            'items' => json_encode($items, self::JSON), 'signals' => count($r['signals']), 'status' => $code === null ? self::PHRASED : self::COUNTED,
            'error_code' => $code === null ? null : Str::limit($code, 60, ''), 'generated_at' => now(), 'updated_at' => now(), 'created_at' => now(),
        ] + (SchemaCache::hasColumn('exec_briefs', 'sections') ? ['sections' => json_encode($r['sections'], self::JSON)] : []));

        return ['count' => count($items), 'code' => $code, 'missing' => self::missing($r['sections']), 'says' => array_column($r['sections'], 'says', 'key')['signals'] ?? null];
    }

    /** الموجزُ لكلِّ شركات صاحبه ويُقرأ أسبوعاً: لا تضيّقه الشركةُ أو العميلُ المختاران ساعةَ حُدّث */
    private static function everywhere(\Closure $read): array
    {
        $picked = array_filter(['hub.company' => session('hub.company'), 'hub.client' => session('hub.client')]);
        session()->forget(array_keys($picked));
        try {
            return $read();
        } finally {
            if ($picked !== []) session($picked);
        }
    }

    /**
     * أسماءُ ما تعذّرت قراءتُه: قسمٌ كاملٌ باسمه، ومصدرٌ داخلَ قسمٍ باسمه.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return list<string>
     */
    public static function missing(array $sections): array
    {
        $out = [];
        foreach ($sections as $s) array_push($out, ...($s['state'] === BriefSections::FAILED ? [$s['label']] : $s['missing']));

        return $out;
    }

    /**
     * النداءُ الواحد: يختار ويصوغ. ولا يصله من الأقسام مالٌ ولا التزامٌ ولا حالُ بيانات.
     *
     * @param  list<array<string, mixed>>  $signals
     * @param  array<string, mixed>  $ai
     * @return array{0: ?list<array<string, mixed>>, 1: ?string} البنود، أو `null` ورمزُ السبب
     */
    private static function phrased(array $signals, array $ai): array
    {
        if ($signals === [] && $ai === []) return [[], null];   // لا شيءَ يُصاغ، فلا نداء
        if (! AiGateway::enabled()) return [null, AskFailures::UNAVAILABLE];
        $sent = [];
        foreach (array_slice($signals, 0, self::MAX_SIGNALS) as $i => $s) {
            $sent[] = array_filter(['n' => $i + 1, 'sev' => (string) ($s['sev'] ?? ''), 'title' => FollowUp::clip((string) ($s['title'] ?? ''), 180),
                'why' => FollowUp::clip((string) ($s['why'] ?? ''), 200)], fn ($v) => $v !== '');
        }

        $profile = ProjectReportDigest::profile();
        if ($profile === null) return [null, AskFailures::MODEL_UNAVAILABLE];
        $auth = GovernedCompletion::authorize(null, $profile, self::FEATURE, 'brief:' . Str::uuid());
        if (! $auth['ok']) return [null, (string) ($auth['code'] ?: AskFailures::POLICY_DENIED)];
        $gov = $auth['gov'];
        $gov['user'] = $gov['user_id'] = $gov['role_id'] = $gov['company_id'] = null;
        $gc = GovernedCompletion::open($profile, $gov, ['feature' => AiPurposes::DIGEST, 'max_calls' => 1, 'max_output' => 900, 'in_tokens' => 4000, 'unattended' => true]);

        $res = FollowUp::call($gc->carrying(self::level(array_slice($signals, 0, self::MAX_SIGNALS))), self::SYSTEM, ['signals' => $sent, 'ai' => $ai]);
        if (! $res['ok']) return [null, (string) $res['code']];

        // رقمٌ لم يُرسل إليه لا يُنسب إلى الموجز: بندُه يعود بنصِّ إشارته، ولا بندَ بلا إشارة
        $read = new AnswerFigures([['tool' => 'brief', 'complete' => true, 'count' => null, 'rows' => $sent, 'note' => json_encode($ai, JSON_UNESCAPED_UNICODE) ?: '']]);
        $picked = $used = [];
        foreach (is_array($res['json']['items'] ?? null) ? array_values($res['json']['items']) : [] as $it) {
            if (count($picked) === self::TOP) break;
            if (! is_array($it) || ! is_scalar($it['title'] ?? null)) continue;
            $n = is_numeric($it['n'] ?? null) ? (int) $it['n'] : 0;
            $sig = $signals[$n - 1] ?? null;
            $title = AuditorAi::str($it['title'], 160);
            if ($title === '' || ($sig !== null && isset($used[$n]))) continue;
            $used[$n] = true;
            $one = ['title' => $title, 'why' => AuditorAi::str($it['why'] ?? '', 300), 'decision' => AuditorAi::str($it['decision'] ?? '', 300),
                'sev' => (string) ($sig['sev'] ?? ''), 'url' => self::url($sig)];
            if ($read->unsupported(implode("\n", [$one['title'], $one['why'], $one['decision']])) !== []) {
                if ($sig === null) continue;
                $one = self::plain($sig);
            } else {
                $one['notes'] = [...($sig === null ? ['لا تنبيه وراء هذا البند، فتحقق منه قبل القرار.'] : []), ...CheckList::notes(implode("\n", [$one['title'], $one['why'], $one['decision']]), ['signals' => $sent, 'ai' => $ai])];
            }
            $picked[] = $one;
        }

        return $picked === [] ? [null, AskFailures::MALFORMED_MODEL_RESPONSE] : [$picked, null];
    }

    /**
     * البندُ بنصِّ إشارته، بلا صياغةٍ ولا «قرارٍ مطلوب» لم يقله أحد.
     *
     * @param  array<string, mixed>  $sig
     * @return array{title: string, why: string, decision: string, sev: string, url: ?string}
     */
    private static function plain(array $sig): array
    {
        return ['title' => Text::clip((string) ($sig['title'] ?? ''), 160), 'why' => Text::clip((string) ($sig['why'] ?? ''), 300), 'decision' => '', 'sev' => (string) ($sig['sev'] ?? ''), 'url' => self::url($sig)];
    }

    /** إشارةٌ عن شخصٍ أو راتبٍ (إجازة، إقامة، عقد عمل، راتبٌ في مصروف) ترفع درجةَ الموجز كلِّه @param list<array<string, mixed>> $signals */
    private static function level(array $signals): string
    {
        return Sensitivity::raised(array_map(fn ($s) => [(string) ($s['module'] ?? ''), (string) ($s['record_id'] ?? '')], $signals)) ? Classification::RESTRICTED
            : Classification::highest(Classification::CONFIDENTIAL, ...array_map(fn ($s) => Sensitivity::about((string) ($s['module'] ?? '')), $signals));
    }

    /** رابطُ البند من إشارته — لا من النموذج */
    private static function url(?array $sig): ?string
    {
        if ($sig === null) return null;
        if (! empty($sig['url'])) return (string) $sig['url'];
        if (! empty($sig['module']) && ! empty($sig['record_id']) && hub_mod((string) $sig['module'])) {
            return route('m.show', [$sig['module'], $sig['record_id']]);
        }

        return null;
    }

    public static function latest(User $u): ?object
    {
        if (! self::ready()) return null;

        return DB::table('exec_briefs')->where('user_id', $u->id)->orderByDesc('week')->orderByDesc('id')->first();
    }

    /**
     * آخرُ موجزٍ كما يُعرض على الويب والجوال، أو `null` إن لم يُبنَ بعد.
     *
     * @return ?array{week: string, built_at: ?\Carbon\CarbonImmutable, signals: int, phrased: bool, why: ?string, items: list<array<string, mixed>>, sections: list<array<string, mixed>>, missing: list<string>}
     */
    public static function shown(User $u): ?array
    {
        if (($b = self::latest($u)) === null) return null;
        $sections = array_values(array_filter((array) json_decode((string) ($b->sections ?? '[]'), true), fn ($s) => is_array($s) && BriefSections::still($u, $s)));
        $items = array_values((array) json_decode((string) $b->items, true));

        return ['week' => (string) $b->week, 'built_at' => $b->generated_at === null ? null : \Carbon\CarbonImmutable::parse($b->generated_at), 'signals' => (int) $b->signals,
            'phrased' => $b->status === self::PHRASED && $items !== [], 'why' => match (true) {
                $b->status === self::PHRASED => null,
                $b->error_code === AskFailures::UNAVAILABLE => 'الذكاءُ مطفأٌ أو لم يكتمل إعدادُه',
                default => rtrim(AskFailures::message((string) $b->error_code), '.'),
            }, 'items' => $items, 'sections' => $sections, 'missing' => self::missing($sections)];
    }
}
