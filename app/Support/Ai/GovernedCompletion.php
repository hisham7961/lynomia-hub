<?php

namespace App\Support\Ai;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskWatch;
use App\Support\Ai\Auditor\AuditorAi;
use App\Support\Ai\Gateway\AiBreaker;
use App\Support\Ai\Gateway\AiChat;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Gateway\LiteLlmAdmin;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Governance\AiGovernance;
use App\Support\Ai\Governance\AiPolicy;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Routing\AiRouteRun;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Routing\AiRouting;
use App\Support\Ai\Workforce\HoldBook;

/**
 * **النداءُ المحكومُ الواحد — البابُ الوحيدُ إلى كلِّ نداءٍ مدفوع** (`AiChat` وفحصُ الاعتماد).
 * (`docs/ai-hub/46-ai-roadmap.md` §٢ — الخطوةُ صفر)
 *
 * كانت حلقةُ «اقبل ← نادِ ← سوِّ ← قرِّر» محبوسةً داخل مولِّدِ «اسأل Hub»، فكلُّ
 * ميزةِ ذكاءٍ ثانيةٍ كانت ستنسخها — **أو تتجاوزها**. وهنا تعيش مرّةً واحدة، فتنال
 * كلُّ ميزةٍ مجاناً ما ناله المساعد:
 *
 *  · **الحوكمةُ عند كلِّ محاولة** — `AiGovernance::admit` (سياسةٌ + حجزُ ميزانيّة +
 *    صفٌّ في السجلّ) قبل النداء، ثمّ تسويةٌ بعده: `settleOk` · `settleFailed` ·
 *    `abandon` لِما لم يغادر الخادمَ أصلاً (فلا يُحاسَب).
 *  · **سقفُ النداءاتِ للطلبِ كلِّه** — يُفحَص قبل النداءِ لا بعدَه.
 *  · **سقفُ المخرَج بعد تضييقِ السياسة** — والأشدُّ يفوز (`min` لا `max`).
 *  · **رحلةٌ واحدةٌ عبر سلسلةِ الغرض** (`AiRouteRun`) — إعادةٌ واحتياطٌ وتهدئةُ مزوّد.
 *  · **ولا نومَ في مسارٍ متزامن** — مهلةٌ أطولُ من `MAX_SYNC_DELAY` تُحوَّل قراراً.
 *  · **ودرجةُ ما يُرسَل تحت سقف المزوّد** (`OutboundPolicy`) — وإلا يُختار غيرُه أو يُرفَض قبل الاتصال.
 *    والدرجةُ تُقاس هنا لكلِّ ميزة (`grade`)، فلا تفلت منها ميزةٌ نسيت أن تعلن.
 *  · **والأسماءُ رموزٌ في الطريق إن طُلب ذلك** (`Minimiser`) — تعود في الردّ، فلا ترى ميزةٌ رمزاً.
 *
 * وما لا يعرفه هذا الصنفُ عمداً: **معنى الردّ**. يُعيد متنَ البوّابةِ كما هو
 * (`['ok' => true, 'data' => …]`) أو رمزَ إخفاقٍ مصنَّفاً (`AskFailures`)، والميزةُ
 * تقرأ الردَّ بشكلِها هي — أداةً كان أو جواباً أو JSON مُهيكلاً.
 *
 * **ولا يُعيد بناءَ ثقة:** كلُّ ما يعود من النموذجِ طلبٌ غيرُ موثوقٍ تُصادقه الميزة.
 */
final class GovernedCompletion
{
    /** أطولُ انتظارٍ يُقبَل داخلَ طلبٍ متزامن — وما فوقَه يُحوَّل قراراً لا نوماً */
    public const MAX_SYNC_DELAY = 2;

    private int $calls = 0;

    private int $attempts = 0;

    private array $lastUsage = [];

    private ?string $lastFailure = null;

    private ?string $lastEventId = null;

    /** (C-063) آخرُ ميزانيّةٍ منعت: لماذا ومتى يُعاد @var array{why:string, retry_at:?\Carbon\CarbonInterface}|null */
    private ?array $full = null;

    /** كم من أثر الرحلة كُتب في الدفتر */
    private int $told = 0;

    /** شركةُ صاحبِ الطلبِ كما اشتُقّت عند الفتح — تُردّ حين لا شركةَ للبند */
    private ?string $baseCompany;

    /** آخرُ منعٍ كان لشركةِ البندِ وحدَها؟ */
    private bool $companyOnly = false;

    /** درجةُ آخرِ نداء. تبدأ بدرجة الميزة نفسِها */
    private string $level;

    /** ما أعلنه صاحبُ النداء التالي عمّا يحمله (`carrying`). و`null`: لم يُعلن */
    private ?string $declared = null;

    /** رموزُ هذا الطلب، والرمزُ واحدٌ لصاحبه في خطواته كلِّها (C-014) */
    private ?Minimiser $names;

    /** ورموزُ أرقامِ جولةٍ لا يحمل مزوّدٌ لها «مقيداً» */
    private ?Minimiser $numbers = null;

    private function __construct(
        private AiRouteRun $run,
        private array $gov,
        private int $maxCalls,
        private int $maxOutput,
        private string $feature,
        private bool $unattended,
        private ?\Closure $may = null,
        private bool $digital = false,
    ) {
        $this->baseCompany = $gov['company_id'] ?? null;
        $this->level = Sensitivity::feature($feature);
        $this->names = Minimiser::forRequest();
    }

    /**
     * **سياقُ الحوكمةِ لميزةٍ — بعد أن مرّ تخويلُ Hub الخاصُّ بها.**
     *
     * ما يفعله «اسأل Hub» في منسّقه، مرّةً واحدةً لكلِّ ميزةٍ أخرى: يبني السياق،
     * ويرفع `hub_allowed` — **والمُنادي مسؤولٌ أنّه لم يُنادِ إلّا بعد تخويلِه
     * هو** (فالرايةُ اسمُها ما تعنيه: «مرّ تخويلُ Hub») — ثمّ يقرأ السياسةَ للغرضِ
     * ويحمل سقوفَها في السياقِ لقطةً واحدةً للطلبِ كلِّه.
     *
     * @return array{ok: bool, code: ?string, gov: array}
     */
    public static function authorize(mixed $user, AiProfile $profile, string $feature, ?string $correlation = null): array
    {
        $gov = AiGovernance::context($user, (string) $profile->key, $feature, $correlation);
        $gov['hub_allowed'] = true;

        $verdict = AiPolicy::evaluate($gov);
        if (! $verdict['allowed']) {
            return ['ok' => false, 'code' => (string) ($verdict['code'] ?? AskFailures::POLICY_DENIED), 'gov' => $gov];
        }

        $gov['limits'] = (array) $verdict['limits'];
        $gov['tools']  = (bool) $verdict['tools'];

        return ['ok' => true, 'code' => null, 'gov' => $gov];
    }

    /**
     * **توليدُ فحصٍ واحدٌ على نموذجٍ بعينِه** (المستويان D وE) — بلا سلسلةٍ ولا احتياط، وبالبابِ نفسِه:
     * مفتاحُ الإيقاف، فالسياسة، فالحجز، فصفُّ الدفتر، فالتسوية. والتفعيلُ وحدَه لا يُشترَط:
     * وظيفةُ الفاحصِ تجربةُ ما لم يُفعَّل بعد.
     *
     * @param  \Closure(array): ?string  $judge  يقرأ متنَ الردّ ويعيد رمزَ الإخفاق، أو null لدليلٍ قائم
     * @return array{blocked: ?string, res: ?array}
     */
    public static function probe(AiModel $model, array $body, int $maxOutput, \Closure $judge): array
    {
        $inTok = (int) ceil(mb_strlen(json_encode($body, JSON_UNESCAPED_UNICODE) ?: '') / AskContext::CHARS_PER_TOKEN);
        $admit = self::admitProbe($model, $inTok, $maxOutput);
        if (! $admit['ok']) return ['blocked' => (string) $admit['why'], 'res' => null];

        $res   = AiChat::complete(['model' => (string) $model->litellm_model_name] + $body, $maxOutput, $admit['event']->call_id);
        AiBreaker::heard(AiBreaker::answered($res), $admit['trial']);
        $price = (array) ($model->pricing ?? []);
        if (! $res['sent']) {
            AiGovernance::abandon($admit['event'], $admit['holds'], (string) $res['failure']);
        } elseif ($res['ok'] && ($bad = $judge((array) $res['data'])) === null) {
            AiGovernance::settleOk($admit['event'], $admit['holds'], (array) $res['usage'], $price, (int) $res['ms'], $res['status']);
        } else {
            // الكلفةُ تُلتزَم مهما كان الحكم: النداءُ وقع وأُنفق
            AiGovernance::settleFailed($admit['event'], $admit['holds'], $res['ok'] ? $bad : (string) $res['failure'],
                $res['cause'], $res['status'], (int) $res['ms'], (array) $res['usage'], $price);
        }

        return ['blocked' => null, 'res' => $res];
    }

    /**
     * **فحصُ اعتمادٍ مدفوع** (المستوى B) — البوّابةُ تُنفّذه توليداً صغيراً ولا تُبلِّغ كلفتَه،
     * فيُسوّى بتقديرِه. ووضعٌ لا يُقاس بالرموز (صورةٌ أو صوت) كلفتُه مجهولةٌ فلا يمرّ تحت سقفِ مالٍ مفروض.
     *
     * @return array{blocked: ?string, res: ?array}
     */
    public static function testCredential(AiModel $model, array $params, string $mode): array
    {
        // مسارُ الإدارة لا يأخذ معرّفَ نداء، فلا كلفةَ تُطابَق به بعد
        $admit = self::admitProbe($model, 20, match ($mode) { 'embedding' => 1, default => 16 },
            in_array($mode, ['chat', 'completion', 'embedding'], true), false);
        if (! $admit['ok']) return ['blocked' => (string) $admit['why'], 'res' => null];

        $t0  = microtime(true);
        $res = LiteLlmAdmin::testConnection($params, $mode, true);
        $ms  = (int) round((microtime(true) - $t0) * 1000);
        // مسارُ الإدارة لا يفرّق انقطاعاً عن رفضٍ عندنا: يشهد لها إن ردّت ولا يشهد عليها
        AiBreaker::heard($res['code'] !== null && $res['code'] < 500 ? true : null, $admit['trial']);

        if ($res['ok']) AiGovernance::settleOk($admit['event'], $admit['holds'], [], [], $ms, $res['code']);
        else AiGovernance::settleFailed($admit['event'], $admit['holds'], AskFailures::PROVIDER_FAILURE, null, $res['code'], $ms);

        return ['blocked' => null, 'res' => $res];
    }

    private static function admitProbe(AiModel $model, int $inTok, int $outTok, bool $priced = true, bool $call = true): array
    {
        if (! AiGateway::enabled()) return ['ok' => false, 'why' => AiGateway::whyNotReady()];
        if (($why = OutboundPolicy::refuses($model, Sensitivity::feature('probe'))) !== null) return ['ok' => false, 'why' => $why];

        $pass = AiBreaker::enter();
        if (! $pass['pass']) return ['ok' => false, 'why' => AskFailures::message(AskFailures::GATEWAY_PAUSED)];

        $gov = ['hub_allowed' => true] + AiGovernance::context(auth()->user(), 'probe', 'probe');
        $admit = AiGovernance::admit($gov, $model, $priced ? AiCost::estimate((array) ($model->pricing ?? []), $inTok, $outTok) : null,
            $inTok + $outTok, ['call' => $call], false);
        if (! $admit['ok']) AiBreaker::release($pass['trial']);

        return $admit + ['trial' => $pass['trial']];
    }

    /**
     * **يفتح رحلةً واحدةً للطلبِ المنطقيِّ كلِّه.**
     *
     * @param  array  $gov   سياقُ `AiGovernance::context(...)` — أو `[]` في اختباراتِ عقدٍ بلا مستخدم
     * @param  array{feature: string, max_calls: int, max_output: int, in_tokens?: int, ceiling?: ?float, unattended?: bool, may?: \Closure(): bool}  $opts
     *         `unattended`: جولةٌ لا ينتظر جوابَها أحد (`grade`)، و`may`: أما زال له أن ينادي؟ يُسأل قبل كلِّ محاولةٍ لا عند الفتح
     */
    public static function open(AiProfile $profile, array $gov, array $opts): self
    {
        // الميزةُ باسمها الدقيق (`gov`) لا بغرضها: ميزاتٌ عدّة تتشارك غرضاً ولا تحمل الدرجةَ نفسَها
        $feature = (string) ($gov['feature'] ?? $opts['feature']);
        $run = AiRouteRun::for($profile, [
            'ceiling'    => $opts['ceiling'] ?? null,
            'in_tokens'  => (int) ($opts['in_tokens'] ?? 0),
            'only'       => $gov['only'] ?? null,   // قياسُ النماذج: نموذجٌ بعينِه
            'out_tokens' => (int) $opts['max_output'],
            'feature'    => (string) $opts['feature'],
            'gate'       => self::gate($gov, Sensitivity::feature($feature)),
        ]);

        return new self($run, $gov, (int) $opts['max_calls'], (int) $opts['max_output'], $feature, (bool) ($opts['unattended'] ?? false), $opts['may'] ?? null, $opts['feature'] === AiPurposes::WORKFORCE);
    }

    /** الحاكمُ عند كلِّ نموذج: السياسةُ أوّلاً، ثم سقفُ المزوّد لدرجة ما يُرسَل (`AiRouteRun::refusal`) */
    private static function gate(array $gov, string $level): \Closure
    {
        $policy = $gov === [] ? null : AiGovernance::gateFor($gov);

        return static fn (AiModel $m): bool|string => $policy !== null && ! $policy($m) ? false : (OutboundPolicy::refuses($m, $level) ?? true);
    }

    /**
     * **درجةُ ما يحمله النداءُ التالي** (C-013): درجةُ ما قرأته الميزةُ لهذا النداء، بحقوله (`Sensitivity::of`).
     * تعيينٌ لا تراكم، ولنداءٍ واحد: بندٌ أدنى بعد بندٍ مقيدٍ يعود إلى النموذج الأوّل، ولا يمرّ بندٌ بإعلان ما قبله.
     */
    public function carrying(string $level): self
    {
        $this->weigh($this->declared = $level);

        return $this;
    }

    private function weigh(string $level): void
    {
        $level = Classification::highest(Sensitivity::feature($this->feature), $level);
        if ($level !== $this->level) $this->run->regate(self::gate($this->gov, $this->level = $level));
    }

    /**
     * **البابُ الواحدُ لدرجة ما يخرج** (C-013): أعلى ثلاث، درجةُ الميزة وما أعلنه صاحبُ النداء وما في النصِّ نفسِه من رقمِ شخص.
     * ومن لم يُعلن فنداؤه «مقيد»: النصُّ يُظهر هاتفاً ولا يُظهر أن 2375 راتب، فنسيانُ الإعلان رفضٌ يُرى لا إرسالٌ يُنسى.
     *
     * ويعيد من يُخفي الأرقامَ الشخصيةَ إن لزم إخفاؤها: لجولةٍ لا ينتظرها أحد، حين لا يحمل مزوّدٌ لها «مقيداً» ولا شيءَ يرفعها
     * إليه غيرُ تلك الأرقام. تقريرٌ يوميٌّ فيه هاتفٌ واحدٌ لا يحبس تقاريرَ الفريق. والرقمُ يعود في الجواب، والتدقيقُ يقول ما جرى.
     */
    private function grade(mixed $texts): ?Minimiser
    {
        [$level, $this->declared] = [$this->declared ?? Classification::RESTRICTED, null];
        if (! Sensitivity::anyPersonal($texts)) {
            $this->weigh($level);

            return null;
        }
        if (! $this->unattended || $this->names !== null || Classification::highest(Sensitivity::feature($this->feature), $level) === Classification::RESTRICTED
            || $this->run->anyGoverned(self::gate($this->gov, Classification::RESTRICTED))) {
            $this->weigh(Classification::RESTRICTED);

            return null;
        }
        $this->weigh($level);
        if ($this->numbers === null) {
            hub_audit(OutboundPolicy::HID, AiProfile::MODULE, null, Sensitivity::FEATURES[$this->feature] ?? $this->feature, ['after' => ['feature' => $this->feature,
                'why' => 'لا مزوّدَ لهذه الجولة يستقبل «مقيد»، فخرجت الهواتفُ والهوياتُ ونحوُها رموزاً، وعادت في الجواب']]);
        }

        return $this->numbers ??= Minimiser::ofNumbers();
    }

    /**
     * **رحلةٌ مُغلَقةٌ** — كلُّ نموذجٍ في السلسلةِ مُستبعَدٌ تشغيليّاً الآن (تهدئةٌ أو سقفُ كلفة).
     */
    public function closed(): bool
    {
        return $this->run->closed();
    }

    /**
     * **شركةُ البندِ التالي** (D-09) — الجولةُ المجدولةُ تمرّ على سجلّاتِ شركاتٍ عدّة بجلسةٍ واحدة،
     * فالاستهلاكُ والميزانيّةُ والسياسةُ لشركةِ السجلِّ لا لأحد. و`null` = لا شركةَ معروفة.
     *
     * والمُنادي يمرّر شركةً **قرأها من سجلٍّ في القاعدة**؛ ومع ذلك فلمستخدمٍ مقيَّدِ الشركات
     * لا تُقبل إلّا ضمن شركاتِه.
     */
    public function forCompany(?string $companyId): self
    {
        if ($this->gov === []) return $this;

        $id  = trim((string) $companyId) ?: null;
        $own = $id === null || ($this->gov['user'] ?? null) === null ? null : hub_company_ids($this->gov['user']);
        if (is_array($own) && ! in_array($id, array_map('strval', $own), true)) $id = null;

        $this->gov['company_id'] = $id ?? $this->baseCompany;
        $verdict = AiPolicy::evaluate($this->gov);
        if ($verdict['allowed']) $this->gov['limits'] = (array) $verdict['limits'];
        $this->run->regate(self::gate($this->gov, $this->level));

        return $this;
    }

    /**
     * **أيوقف هذا الإخفاقُ الجولةَ كلَّها؟** — ما يخصّ البندَ وحدَه لا يوقفها، ومثلُه سقفُ شركةٍ
     * واحدةٍ أو سياستُها: وإلّا جوّعت شركةٌ بلغت سقفَها أخواتِها.
     */
    public function stopsBatch(string $code): bool
    {
        if (in_array($code, AuditorAi::ITEM_FAILURES, true)) return false;
        // بندٌ يحمل أكثرَ من ميزته، ودرجةُ الميزة نفسُها محمولة: ما بعده يمضي
        if ($code === AskFailures::ABOVE_CEILING && $this->level !== ($own = Sensitivity::feature($this->feature)) && $this->run->anyGoverned(self::gate($this->gov, $own))) return false;

        return ! ($this->companyOnly && in_array($code, [AskFailures::POLICY_DENIED, AskFailures::ABOVE_CEILING, AskFailures::BUDGET_EXCEEDED, AskFailures::QUOTA_EXCEEDED], true));
    }

    /** لماذا أُغلقت؟ منعُ سياسةٍ لكلِّ نموذجٍ لا يُقال «عطلُ مزوّد»، ولا السقفُ «سياسة» */
    public function closedCode(): string
    {
        return match (true) {
            $this->run->aboveCeiling() => AskFailures::ABOVE_CEILING,
            $this->run->denied() => AskFailures::POLICY_DENIED,
            default => $this->lastFailure ?? AskFailures::PROVIDER_FAILURE,
        };
    }

    /**
     * **نداءٌ واحدٌ وما يليه من قرار** — والحلقةُ محدودةٌ بحاجزين: سقفُ النداءاتِ
     * وإغلاقُ الرحلة.
     *
     * @param  array  $payload     متنُ الطلبِ بلا `model` ولا `max_tokens` — يُضافان هنا
     * @param  int    $inputChars  طولُ المدخلِ بالحروف — لتقديرِ رموزِه عند الحجز
     * @return array{ok: true, data: array}|array{ok: false, code: string}
     */
    public function call(array $payload, int $inputChars): array
    {
        if ($this->names !== null) $payload = $this->names->leaving($payload);
        $hide = $this->grade($payload['messages'] ?? []);
        if ($hide !== null) $payload = $hide->leaving($payload);
        $res = $this->loop($payload, $inputChars, 'chat');
        $back = $hide ?? $this->names;

        return $res['ok'] && $back !== null ? ['data' => $back->returning($res['data'])] + $res : $res;
    }

    /**
     * **تضمينُ نصوصٍ بالحوكمة نفسِها** (العقلُ الثاني · المرحلة ٤) — الحلقةُ ذاتُها: سقفُ النداءات،
     * والقبولُ والحجزُ والتسويةُ لكلِّ محاولة، والرحلةُ عبر سلسلة الغرض. والمخرَجُ متّجهاتٌ لا رموز.
     *
     * @param  list<string>  $texts
     * @return array{ok: true, data: array}|array{ok: false, code: string}
     */
    public function embed(array $texts, int $inputChars): array
    {
        $texts = $this->names?->blanked($texts) ?? $texts;
        $texts = $this->grade($texts)?->blanked($texts) ?? $texts;

        return $this->loop(['input' => array_values($texts)], $inputChars, 'embed');
    }

    /**
     * **تسجيلٌ يصير نصّاً بالحوكمة نفسِها** (C-027). ثمنُه بالثانية لا بالرمز: يُحجز لـ`$seconds`، أطولِ ما قد يكونه، ويُسوّى بما قاسه المزوّد.
     * فإن لم يُعرف ما كلّف (انقطع بعد الإرسال) حُسب `$heard`، ما قسناه نحن، مرفوعاً إلى الدقيقة.
     * ولا يُخفى في صوتٍ اسمٌ ولا رقم، فمن يناديه يعلن أعلى درجة (`carrying`)، ومن لم يعلن فهو «مقيد».
     *
     * @return array{ok: true, data: array, model: string}|array{ok: false, code: string}
     */
    public function transcribe(#[\SensitiveParameter] string $sound, string $name, int $seconds, string $language, ?float $heard = null): array
    {
        $this->grade([]);

        return $this->loop(['sound' => $sound, 'name' => $name, 'seconds' => $seconds, 'heard' => $heard === null ? $seconds : min($seconds, 60 * (int) ceil($heard / 60)), 'language' => $language], 0, 'sound');
    }

    /** @param  'chat'|'embed'|'sound'  $how */
    private function loop(array $payload, int $inputChars, string $how): array
    {
        // سببُ آخرِ إخفاقٍ **في هذا النداءِ المنطقيِّ وحدَه** — لا في الطلبِ كلِّه.
        $stepFailure = null;

        while (true) {
            // ① الحاجزُ الصلب — يُفحَص **قبل** النداءِ لا بعدَه
            if ($this->calls >= $this->maxCalls) {
                return $this->fail($stepFailure ?? AskFailures::TOOL_BUDGET);
            }

            // الإيقافُ هنا لا عند من ينادي: كلُّ نداءٍ بغرض القوّة الرقمية يمرّ من هذا السطر، ومنه ما لا موظفَ له
            if ($this->digital && HoldBook::on($this->gov['company_id'] ?? null, $this->gov['office_id'] ?? null, $this->gov['deployment_id'] ?? null) !== null) return $this->fail($this->lastFailure = AskFailures::POLICY_DENIED);

            // إذنُ صاحبه قد يُسحب والنداءُ الأوّلُ في الطريق: لا إعادةَ ولا احتياطَ بعده
            if ($this->may !== null && ! ($this->may)()) return $this->fail($this->lastFailure = AskFailures::POLICY_DENIED);

            // وحدُّ السياسةِ لنداءاتِ الطلبِ يُفرَض هنا — كان يُحسَب ويُعرَض ولا يقرؤه أحد
            $this->companyOnly = false;
            $cap = (int) ($this->gov['limits']['max_calls_per_request'] ?? 0);
            if ($cap > 0 && $this->calls >= $cap) {
                return $this->fail($stepFailure ?? AskFailures::POLICY_DENIED);
            }

            $model = $this->run->model();
            // السقفُ يُقرأ الآن لا عند الفتح: جولةٌ طويلةٌ قد يُخفَض سقفُ مزوّدِها في وسطها
            if ($model !== null && OutboundPolicy::refuses($model, $this->level) !== null) {
                $model = $this->run->regate(self::gate($this->gov, $this->level))->model();
            }
            if ($model === null) {
                $this->companyOnly = $this->run->denied() && $this->allowedWithoutCompany(null);

                return $this->fail($this->closedCode());
            }

            // ما بقي من مهلة السؤال (C-017): نداءٌ لا تكفيه لا يبدأ، فلا حجزَ له ولا صفّ
            $left = isset($this->gov['until']) ? (float) $this->gov['until'] - AskWatch::now() : null;
            if ($left !== null && $left < AskWatch::LEAST) return $this->fail($stepFailure ?? AskFailures::TIMEOUT);

            // البوّابةُ كلُّها متوقّفة؟ يُسأل قبل الحجز: لا صفَّ في الدفتر ولا نداءَ ولا انتظار (C-010)
            $pass = AiBreaker::enter();
            if (! $pass['pass']) return $this->fail($this->lastFailure = AskFailures::GATEWAY_PAUSED);

            // التضمينُ والصوتُ لا مخرَجَ رمزيَّ لهما
            $outCap = $how === 'chat' ? $this->outputCap() : 1;

            // ② الحوكمةُ تسبق كلَّ محاولة — إعادةً كانت أم احتياطاً
            $this->attempts++;
            $admit = $this->admit($model, $outCap, $inputChars, $how === 'sound' ? (int) $payload['seconds'] : null, $how === 'sound' ? (int) $payload['heard'] : null);

            if (! $admit['ok']) {
                AiBreaker::release($pass['trial']);
                $this->full = in_array($admit['code'], [AskFailures::BUDGET_EXCEEDED, AskFailures::QUOTA_EXCEEDED], true) ? ['why' => (string) ($admit['why'] ?? ''), 'retry_at' => $admit['retry_at'] ?? null] : null;
                $this->companyOnly = ($admit['scope'] ?? null) === 'company'
                    || ($admit['code'] === AskFailures::POLICY_DENIED && $this->allowedWithoutCompany($model));

                return $this->fail($this->lastFailure = (string) $admit['code']);
            }

            $t0 = microtime(true);
            $this->calls++;
            // ترتيبُ المفاتيحِ كما كان حرفيّاً: `model` أوّلاً و`max_tokens` آخراً
            $id  = $admit['event']?->call_id;
            $res = match ($how) {
                'embed' => AiChat::embed(['model' => (string) $model->litellm_model_name] + $payload, $id, $left),
                'sound' => AiChat::transcribe(['model' => (string) $model->litellm_model_name] + $payload, $id, $left),
                default => AiChat::complete(
                    ['model' => (string) $model->litellm_model_name] + $payload + ['max_tokens' => $outCap],
                    $outCap, $id, $left,
                ),
            };
            // مهلةٌ قصصناها نحن ليست بطءَ مزوّد، فلا تُعدّ عليه
            $cut = $left !== null && $left < AiGateway::timeouts()['read'] && ($res['failure'] ?? null) === AskFailures::TIMEOUT;

            $ms = (int) ($res['ms'] ?? round((microtime(true) - $t0) * 1000));
            $this->lastUsage = $res['usage'] ?: $this->lastUsage;
            $answered = AiBreaker::answered($res);
            AiBreaker::heard($answered, $pass['trial']);

            if ($res['ok']) {
                if ($admit['event'] !== null) {
                    AiGovernance::settleOk($admit['event'], $admit['holds'],
                        (array) $res['usage'], (array) ($model->pricing ?? []), $ms, $res['status'],
                        AiChat::shape((array) $res['data']) + ['max_output' => $outCap, 'call' => $res['call_id']]);
                    $this->lastEventId = (string) $admit['event']->id;
                }

                // النجاحُ يمسح تهدئةَ المزوّدِ ولا يُغلق الرحلة
                AiRouting::noteSuccess((string) $model->provider_id);

                // **والنموذجُ الذي خدم فعلاً** — قد يكون احتياطيّاً؛ والتضمينُ يحتاجه (فضاءُ المتّجهات لكلِّ نموذج)
                return ['ok' => true, 'data' => (array) $res['data'], 'model' => (string) $model->litellm_model_name];
            }

            if ($admit['event'] !== null) {
                // ما لم يغادر الخادمَ لا يُحاسَب — وانقطاعُ النقلِ يبقى التزاماً
                if (($res['sent'] ?? true) === false) {
                    AiGovernance::abandon($admit['event'], $admit['holds'],
                        (string) $res['failure']);
                } else {
                    AiGovernance::settleFailed($admit['event'], $admit['holds'],
                        (string) $res['failure'], (string) $res['cause'], $res['status'], $ms,
                        (array) $res['usage'], (array) ($model->pricing ?? []),
                        AiChat::shape((array) ($res['data'] ?? [])) + ['max_output' => $outCap, 'call' => $res['call_id']]);
                }

                $this->lastEventId = (string) $admit['event']->id;
            }

            $this->lastFailure = $stepFailure = (string) $res['failure'];

            $decision = $this->run->fail([
                'code'        => $res['status'],
                'body'        => (string) $res['error'],
                'retry_after' => $res['retry_after'],
                'gateway'     => $answered === false || $cut,
            ]);
            // هذا الإخفاقُ أوقف الإرسالَ أو أخفقت به التجربة: لا إعادةَ ولا احتياطَ عبر البوّابة نفسِها
            if ($answered === false && AiBreaker::nextAt() !== null) return $this->fail($this->lastFailure = AskFailures::GATEWAY_PAUSED);

            // ④ ولا نومَ طويلٌ في مسارٍ متزامن
            if ($decision['action'] === 'retry') {
                $delay = (int) ($decision['delay'] ?? 0);

                if ($delay > self::MAX_SYNC_DELAY) {
                    // مزوّدٌ طلب أن نصبر عليه أخبرَنا أنّه لن يخدمنا الآن — فيُحسَب
                    // عليه إخفاقٌ ثانٍ فتُعجَّل تهدئتُه، ويُستأنَف القرارُ بلا انتظار
                    $decision = $this->run->fail([
                        'code' => $res['status'], 'body' => (string) $res['error'], 'gateway' => $answered === false || $cut,
                    ]);

                    // وإعادةٌ ثانيةٌ تُطلَب رغم ذلك تُعامَل توقّفاً — لا حلقةَ بلا نداء
                    if ($decision['action'] === 'retry') {
                        return $this->fail($this->lastFailure);
                    }
                } elseif ($delay > 0 && $this->calls < $this->maxCalls) {   // لا انتظارَ لنداءٍ لن يقع
                    usleep($delay * 1_000_000);
                }
            }

            if (in_array($decision['action'], ['stop', 'done'], true)) {
                return $this->fail($this->lastFailure);
            }
        }
    }

    /** استهلاكُ آخرِ نداءٍ ناجح + عددُ النداءاتِ في الطلبِ كلِّه */
    public function usage(): array
    {
        // `array_merge` لا `+` — فلا يُسقَط عدُّ النداءاتِ صامتاً بمفتاحٍ متصادم
        return array_merge($this->lastUsage, ['calls' => $this->calls]);
    }

    /** صفُّ سجلِّ الاستهلاكِ لآخرِ محاولة — لربطِ ما بُني عليها بكلفتها */
    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    /** أيُّ ميزانيّةٍ منعت آخرَ نداء، ومتى يُعاد @return array{why:string, retry_at:?\Carbon\CarbonInterface}|null */
    public function full(): ?array
    {
        return $this->full;
    }

    public function calls(): int
    {
        return $this->calls;
    }

    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    /** أثرُ الرحلةِ للتدقيقِ — بلا سرٍّ ولا متنِ ردّ */
    public function trail(): array
    {
        return $this->run->trail();
    }

    /**
     * **قبولُ محاولةٍ واحدة** — أو رفضُها بتصنيفٍ يُقال للمستخدم.
     * وبلا سياقِ حوكمةٍ يمرّ (اختباراتُ عقدٍ بلا مستخدمٍ ولا قاعدة).
     */
    private function admit(AiModel $model, int $outCap, int $inputChars, ?int $seconds = null, ?int $heard = null): array
    {
        if ($this->gov === []) {
            return ['ok' => true, 'code' => null, 'holds' => [], 'event' => null];
        }

        $inTokens = (int) ceil($inputChars / AskContext::CHARS_PER_TOKEN);
        $est      = $seconds === null ? AiCost::estimate((array) ($model->pricing ?? []), $inTokens, $outCap)
            : AiCost::ofSeconds((array) ($model->pricing ?? []), $seconds);

        // سقفُ عملٍ بعينِه فوق الميزانيّات (قياسُ النماذج): يُسأل قبل كلِّ محاولةٍ، إعادةً كانت أم أولى
        if (isset($this->gov['affordable']) && ! ($this->gov['affordable'])($est)) {
            return ['ok' => false, 'code' => AskFailures::BUDGET_EXCEEDED, 'holds' => [], 'event' => null];
        }

        $trail = $this->run->trail();
        $admit = AiGovernance::admit($this->gov, $model, $est, $seconds === null ? $inTokens + $outCap : 0, [
            'attempt'   => $this->attempts,
            'relation'  => $this->attempts === 1 ? 'initial'
                : ($this->run->depth() > 0 ? 'fallback' : 'retry'),
            'parent_id' => $this->lastEventId,
            'likely'    => $heard === null ? $est : AiCost::ofSeconds((array) ($model->pricing ?? []), $heard),
            // لماذا هذا النموذجُ لا الذي قبله (C-009): ما تُخطّي أو أخفق منذ آخرِ صفّ
            'route'     => array_map(fn (array $h) => ['model' => $h['model'], 'cause' => $h['cause'], 'why' => $h['why']], array_slice($trail, $this->told, 10)),
        ]);
        if ($admit['ok']) $this->told = count($trail);

        return $admit;
    }

    /** أكان الطلبُ يمرّ لولا شركةُ البند؟ */
    private function allowedWithoutCompany(?AiModel $model): bool
    {
        if (($this->gov['company_id'] ?? null) === null) return false;
        $gov = ['company_id' => null] + $this->gov;

        return $model === null
            ? $this->run->anyGoverned(self::gate($gov, $this->level))
            : AiGovernance::admitModel($gov, $model)['ok'];
    }

    /** سقفُ المخرَجِ بعد تضييقِ السياسة — تضييقٌ في اتّجاهٍ واحد */
    private function outputCap(): int
    {
        $lim = (int) ($this->gov['limits']['max_output_tokens'] ?? 0);

        return $lim > 0 ? max(1, min($this->maxOutput, $lim)) : $this->maxOutput;
    }

    private function fail(?string $code): array
    {
        return ['ok' => false, 'code' => $code ?? AskFailures::MODEL_FAILURE];
    }
}
