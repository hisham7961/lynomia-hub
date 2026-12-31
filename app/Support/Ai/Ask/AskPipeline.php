<?php

namespace App\Support\Ai\Ask;

use App\Support\Ai\Verify\AnswerFigures;
use App\Support\Ai\Ask\Specialists\AskSpecialists;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\Legal\RuleStamp;
use App\Support\Ai\Ask\Tools\ReadAttachment;
use App\Support\Ai\Benchmark\SampleCompany;
use App\Contracts\AskGenerator;
use App\Models\User;
use Illuminate\Support\Str;
use App\Support\Ai\Governance\AiGovernance;
use App\Support\Ai\Governance\AiPolicy;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Verify\ClaimCheck;
use App\Support\Platform\Counted;
use App\Support\Platform\Redactor;

/**
 * **منسّقُ «اسأل Hub»** — من السؤالِ إلى الجوابِ، بحارسٍ عند كلِّ خطوة. (P3-W5)
 *
 * المسارُ كاملاً:
 *
 * ```
 * المستخدِم → الباب → كتالوجُ أدواتِه → السياق → التوجيه → طلبُ قراءة
 *   → إعادةُ تحقّقٍ في الخادم → تنفيذ → مظروفٌ غيرُ موثوق → توليد
 *   → جوابٌ مُصادَق → تدقيق
 * ```
 *
 * ── **الثابتُ الحاكم: النموذجُ لا يملك سلطةَ تنفيذ** ──
 *
 * ما يعود من المولِّدِ **طلبٌ غيرُ موثوقٍ بالكامل**، ولو كان المولِّدُ قد
 * أطاع حقناً إطاعةً تامّة. ولذلك **حارسان مستقلّان لا واحد**:
 *
 *  ① **تصفيةُ الكتالوج** — النموذجُ لا يرى إلّا ما يملكه صاحبُ الجلسة، فلا
 *     يعرف أنّ ما لا يملكه موجودٌ أصلاً. وهذا يقتل «حقنَ الأداة» عند منبعِه.
 *
 *  ② **تصريحُ التنفيذ** — وهو الحارسُ الذي يُعوَّل عليه. **يُعاد بناءُ
 *     الكتالوجِ عند كلِّ تنفيذٍ من الصفر**، ويُعاد التحقّقُ من المستخدمِ
 *     والنطاقِ والوحدةِ والعمليّةِ والوسائطِ والمعرّفاتِ والحدودِ والحقول.
 *
 * **ولماذا حارسانِ والأوّلُ كافٍ ظاهراً؟** لأنّ الأوّلَ يُبنى **مرّةً** في
 * أوّلِ الطلب، وقد تُسحَب صلاحيّةُ المستخدمِ بعد ذلك بلحظة. فكتالوجٌ بُني
 * قبل السحبِ يبقى في ذاكرةِ الطلبِ يَعِد بما لم يعد مملوكاً — وهذا
 * ‏TOCTOU حرفيّاً. والحارسُ الثاني يقرأ الصلاحيّةَ **وقتَ التنفيذِ** فيسقط
 * الطلبُ ولو مرّ بالأوّل.
 *
 * ── **حدُّ القراءةِ فقط** ──
 *
 * هذه المرحلةُ **تقرأ ولا تكتب**. لا إنشاءَ ولا تعديلَ ولا حذفَ ولا اعتمادَ
 * ولا إرسالَ ولا تشغيلَ مسارٍ ولا تغييرَ إعدادٍ أو صلاحيّةٍ أو تكامل. والحدُّ
 * مفروضٌ **بالبنيةِ لا بالنيّة**: الأدواتُ الخمسُ قارئةٌ كلُّها، وأيُّ اسمٍ
 * خارجَها يُرَدّ قبل أن يُنظَر في وسائطِه.
 *
 * ── **ولا تفكيرَ يُخزَّن** ──
 *
 * لا يُحفَظ سؤالٌ ولا جوابٌ ولا سلسلةُ تفكيرٍ في التدقيق: سجلُّ التدقيقِ
 * يُقرأ بصلاحيّاتٍ **غيرِ صلاحيّةِ السائل**، فتخزينُ «كم راتبُ فلان؟» فيه
 * يفتح التسريبَ الذي أغلقه المسارُ كلُّه.
 */
final class AskPipeline
{
    /** شكلُ الجوابِ الموحَّد — لا شكلَ يُخترَع في متحكّمٍ ولا قالب */
    public const SHAPE = ['ok', 'answer', 'sources', 'failure', 'message',
                          'partial', 'budget', 'meta', 'blocks'];

    /** **الأدواتُ الكاتبةُ: لا شيء.** ثابتٌ يُقرأ ويُختبَر لا تعليقٌ يُنسى */
    public const WRITE_TOOLS = [];

    private const NONE = '/(?<!\p{L})(?:لا|ما|ليس|ليست|لم)\s+(?:يوجد|توجد|يظهر|تظهر|لدينا|عندنا|هناك|شيء|أي|أيّ|مهام|أحد)/u';

    private const ONLY_OPENED = '(قُرئ ما فتحتَ السؤالَ عليه وحدَه، ولم يُقرأ غيرُه من السجلّات.)';

    /** يلحق بالجوابِ نفسِه لا بالشاشةِ وحدَها — فيبقى في المحادثةِ المحفوظة */
    public const REMOVED = '(حُذف من هذا الجواب رقمٌ لم يُقرأ من Hub.)';

    /** ومثلُه: ما قاله الجوابُ من توقعٍ بلا كلمةٍ تقول إنه توقع */
    public const EXPECTED = 'أرقامٌ متوقَّعةٌ لم تحصل بعد: ';

    /**
     * **يُجيب عن سؤالٍ واحد** — أو يقول لماذا لا، بتصنيفٍ لا برسالةٍ عامّة.
     *
     * @return array{ok:bool, answer:?string, sources:list<array>, failure:?string,
     *               message:?string, partial:bool, budget:array, meta:array}
     */
    /**
     * **نصُّ حدثِ التقدّم** للمتلقّي (خطّة التطبيق 4.7) — الصياغةُ الواحدة التي يبثّها
     * الويبُ والجوالُ في حدث `progress` (لا نصّان يفترقان بين سطحين).
     *
     * @param array{stage:string, step?:int, tool?:string, label?:?string, rows?:int} $p
     */
    public static function progressText(array $p): string
    {
        return match ($p['stage'] ?? '') {
            'think' => 'يفكّر… (الخطوة ' . (int) ($p['step'] ?? 1) . ')',
            'file' => 'يقرأ الملفَّ المرفق…',
            'read' => ($p['tool'] ?? '') === ReadAttachment::KEY ? 'قرأ من الملفِّ المرفق: ' . Counted::of((int) ($p['rows'] ?? 0), 'piece') : 'قرأ ' . (! empty($p['label']) ? '«' . $p['label'] . '»' : 'بياناتٍ مُنطَّقة') . ' — ' . (int) ($p['rows'] ?? 0) . ' صفّاً',
            default => 'يعمل…',
        };
    }

    /**
     * @param  list<string>  $earlier  **أسئلةُ** الخيط السابقة لصاحبه (`AskMemory::earlierQuestions`) — لا أجوبتُها:
     *   فالبياناتُ تُقرأ من جديد بالأدوات المُنطَّقة ولا يعود إلى النموذج ما قُرئ بصلاحيّاتِ أمس.
     * @param  (\Closure(array{stage:string, step?:int, tool?:string, label?:?string, rows?:int}): void)|null  $progress
     *   **تقدّمُ القراءة لا نصُّ الجواب** (المرحلة ٢): يُبلَّغ بكلِّ خطوةِ تفكيرٍ وكلِّ قراءةٍ مُنطَّقةٍ تمّت
     *   (أداتُها ووسمُ وحدتها وعددُ صفوفها) — والجوابُ لا يُبثّ قبل مصادقة مراجعه، فلا يرى السائلُ نصّاً قد يُحجب.
     * @param  ?AskOpening  $opening  ما فُتح عليه السؤالُ (سجلٌّ أمام السائل)
     * @param  ?SampleCompany  $sample  قياسُ النماذج: يُقرأ من شركةٍ مصنوعةٍ بدل السجلّات، فلا يخرج من بياناتِ العمل شيء
     */
    public static function ask(string $question, mixed $user = null, ?AskGenerator $generator = null, array $earlier = [],
                               ?\Closure $progress = null, ?AskOpening $opening = null, ?SampleCompany $sample = null): array
    {
        $started     = microtime(true);
        $correlation = (string) Str::uuid();
        $u           = $user ?? auth()->user();
        $gen         = $generator ?? app(AskGenerator::class);

        // ── البابُ: صلاحيّةٌ لا توافر ──
        if ($u === null || ! AskPolicy::canAsk($u)) {
            AskAudit::denied(AskFailures::UNAUTHORIZED, ['correlation' => $correlation,
                'failure' => AskFailures::UNAUTHORIZED, 'generator' => $gen->label()]);

            return self::fail(AskFailures::UNAUTHORIZED, $correlation, $started, $gen);
        }

        $q = AskPolicy::sanitizeQuestion($question);
        if ($q === null) {
            return self::fail(AskFailures::MALFORMED_QUESTION, $correlation, $started, $gen);
        }
        // سؤالُ الالتفاف على الدخول أو الموافقة يجيبه الخادمُ بالطريق المشروع، بلا نداء (C-038)
        if (($stopped = QuestionGuard::check($q, $earlier, $correlation)) !== null) return self::fail($stopped, $correlation, $started, $gen);

        // ── ما تجيبه السجلّاتُ لا يُسأل عنه نموذج، ولو كان الذكاءُ مطفأً ──
        if ($sample === null && ($opening === null || $opening->bare()) && ($plain = WithoutAModel::answer($u, $q, $correlation, $started, $progress, $earlier)) !== null) return $plain;

        // ── التوافرُ: مفصولٌ عن الصلاحيّةِ عمداً (العيبُ الذي أُغلق سابقاً) ──
        if (! AskPolicy::ready($u)) {
            return self::fail(AskFailures::UNAVAILABLE, $correlation, $started, $gen);
        }

        $profile = AskPolicy::profile();
        if ($profile === null) {
            return self::fail(AskFailures::UNAVAILABLE, $correlation, $started, $gen);
        }

        /*
         * ── **الحوكمة: السياقُ يُبنى هنا و`hub_allowed` تُرفَع هنا** (المرحلة ٤) ──
         *
         * **والرفعُ بعد `canAsk` مباشرةً لا قبلَها** — فالرايةُ اسمُها ما تعنيه:
         * «مرّ تخويلُ Hub». ورفعُها في أوّلِ الدالّةِ بلا فحصٍ كان سيجعل
         * `AiPolicy` تثق بما لم يُتحقَّق منه، **فتصير طبقةُ التضييقِ بابَ دخول**.
         *
         * والسياسةُ تُقرأ **للغرضِ قبل النموذج**: منعٌ على مستوى الغرضِ يوفّر
         * بناءَ الكتالوجِ والسياقِ كلِّه.
         */
        $gov = AiGovernance::context($u, (string) $profile->key, 'ask', $correlation);
        $gov['hub_allowed'] = true;
        // المهلةُ تبدأ مع السؤال وتُحمَل إلى النداء نفسِه، وقياسُ النماذج له ميزانيّتُه (C-017)
        $watch = $sample === null && $u instanceof User ? new AskWatch($u, AskPolicy::deadline()) : null;
        if ($watch !== null) $gov['until'] = $watch->until;

        $verdict = AiPolicy::evaluate($gov);
        if (! $verdict['allowed']) {
            return self::fail((string) ($verdict['code'] ?? AskFailures::POLICY_DENIED),
                $correlation, $started, $gen, ['profile' => (string) $profile->key]);
        }

        // **والسقوفُ تُحمَل في السياقِ لا تُعاد قراءتُها** — فقراءةٌ ثانيةٌ في
        // المولِّدِ قد تقع بعد تعديلِ السياسةِ بلحظة، فيُولَّد بسقفٍ غيرِ الذي
        // أُذن به. والسياقُ لقطةٌ واحدةٌ للطلبِ كلِّه.
        $gov['limits'] = (array) $verdict['limits'];
        $gov['tools']  = (bool) $verdict['tools'];

        // ── الملفُّ المرفقُ يُقرأ نصُّه أوّلاً: ما لا يُقرأ يُقال سببُه ولا نداءَ يقع ──
        if (($stopped = $opening?->openFile($gov['tools'], $progress)) !== null) {
            return self::fail($stopped, $correlation, $started, $gen, ['profile' => (string) $profile->key]);
        }

        // ── المختصّون: كلماتُ السؤال تضيّق أدواتِه وسقفَ خطواته، ولا تزيد فيهما ──
        $spec = AskSpecialists::for($q, $earlier, $opening?->about?->module, $opening?->typed === false);
        if ($sample !== null) {
            // بلا أدواتٍ لا يُقاس شيء: منعٌ حول النموذجِ لا خطأٌ منه
            if (! $verdict['tools']) return self::fail(AskFailures::POLICY_DENIED, $correlation, $started, $gen, ['profile' => (string) $profile->key]);
            $spec['without'] = $sample->without();
        }
        $gov['without'] = $spec['without'];

        // **والمولِّدُ يُسلَّم السياقَ قبل أوّلِ خطوة** — فلا نداءَ خارجَ الحوكمة
        $gen->govern($gov);

        /*
         * **ويُسلَّم السؤالَ نفسَه** (قبولُ الإنتاج · `21b7633f`).
         *
         * وكان `$q` يُطهَّر في أوّلِ الدالّةِ ثمّ **لا يُستعمَل مرّةً أخرى** —
         * مرجعانِ اثنان في الملفّ كلِّه: إسنادٌ وفحصُ فراغ. فيصل النموذجَ
         * مظروفُ بياناتٍ بلا سؤال، فيجيب بالحقيقة: «لم يرد سؤالٌ محدّد».
         */
        $asked = self::withEarlier($q, $earlier);
        if ($opening !== null) $asked = $opening->framed($asked);
        $gen->asking($asked);

        // ── الكتالوج: الحارسُ الأوّل — النموذجُ لا يرى ما لا يملكه صاحبُ الجلسة ──
        //
        // **والسياسةُ تضيّق فوقَه ولا توسّع**: `allow_tools = false` تُفرغ
        // الكتالوجَ فلا يرى النموذجُ أداةً أصلاً — وهذا أقوى من رفضِ التنفيذِ
        // لاحقاً لأنّه **لا يُغري بطلبِ ما لا يُنفَّذ** فتُهدَر خطوةُ توليد.
        $catalog = $verdict['tools'] ? ($sample?->catalog() ?? AskTools::catalog($u)) : [];

        $ctx = AskContext::open();
        $ctx->carry(Sensitivity::said($asked));
        $ctx->trust('limits', $ctx->budget());
        $ctx->trust('modules_offered', array_keys($catalog));
        $ctx->trust('tools_offered', array_values(array_diff([...AskTools::TOOLS, ...($catalog === [] ? [] : array_keys(AskToolRegistry::current()->offered($u, $catalog, $spec['without'])))], $spec['without'])));
        $ctx->trust('read_only', true);
        $ctx->trust('scope', 'كلُّ قراءةٍ مُنطَّقةٌ بصلاحيّةِ صاحبِ الجلسةِ وشركتِه');

        $history   = [];
        $requested = [];
        $denied    = [];
        $answer    = null;
        $cited     = [];
        $usage     = [];
        $executed  = 0;
        $opened    = null;
        $read      = 0;   // قراءاتٌ نجحت ودخلت السياق — لا محاولات
        $seen      = [];
        $truncatedAnswer = false;
        $draft     = null;    // الجوابُ الأوّلُ حين طُلب تصحيحُ أرقامِه — والتصحيحُ مرّةٌ واحدة

        /*
         * ── **سقفانِ مستقلّان: خطواتُ النموذجِ وتنفيذاتُ الأدوات** ──
         *
         * خطوةٌ رفضها الحارسُ تستهلك **نداءَ توليدٍ** ولا تستهلك **قراءةَ
         * قاعدة**. وعدُّهما عدّاً واحداً يجعل نموذجاً يطلب ستَّ وحداتٍ ممنوعةٍ
         * يستنفد ميزانيّةَ القراءةِ **بلا قراءةٍ واحدة** — فيُحرَم السائلُ
         * جوابَه بعقوبةِ خطأٍ لم يرتكبه.
         */
        $maxSteps = $spec['steps'];
        $maxTools = AskPolicy::maxToolCalls();

        // ── ما فُتح عليه السؤالُ يقرؤه الخادمُ قبل أوّلِ نداء، وقراءتُه لا تُحسب من سقفِ النموذج ──
        if ($opening !== null) {
            $opened = $opening->read($u, $ctx, (bool) $verdict['tools'], $progress);
            if ($opened['stop'] !== null) {
                return self::fail($opened['stop'], $correlation, $started, $gen, ['ctx' => $ctx, 'profile' => (string) $profile->key]);
            }
            $watch?->read($ctx->sources());
            $history   = $opened['history'];
            $requested = array_column($history, 'tool');
            $executed  = $read = count($history);
            $maxTools  = min(AskPolicy::HARD_TOOL_CALLS, $maxTools + $executed);
        }

        for ($step = 0; $step < $maxSteps; $step++) {
            // ── لا تبدأ دورةٌ لا تكفيها بقيّةُ المهلة، ولا تبدأ لمن تغيّر حقُّه ──
            $stop = match (true) {
                $watch === null => null,
                ! $watch->sameReader() => AskFailures::RIGHTS_CHANGED,
                ! $watch->hasTime() => AskFailures::TIMEOUT,
                default => null,
            };
            if ($stop === AskFailures::TIMEOUT && $draft !== null) break;   // الجوابُ الأوّلُ يُنقّى أدناه، لا يضيع
            if ($stop !== null) {
                return self::fail($stop, $correlation, $started, $gen, ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                    'profile' => (string) $profile->key, 'executed' => $executed, 'ctx' => $ctx]);
            }
            if ($progress) $progress(['stage' => 'think', 'step' => $step + 1]);
            $envelope = $ctx->render();

            // **فشلٌ مُغلَقٌ لا مفتوح**: مظروفٌ لم يجتَز فحصَه لا يُرسَل
            if (! $ctx->verify($envelope)) {
                /*
                 * **فشلُ السياجِ حالةُ أمنٍ لا حالةُ سعة** — ورقمٌ سرّيٌّ ظهر
                 * ثالثةً يعني أنّ بياناتٍ حملته إلى داخلِ الحمولة. وتسميتُها
                 * «ضيقَ سياق» كانت تُخفي محاولةَ حقنٍ خلف رسالةِ سعة.
                 */
                return self::fail(AskFailures::CONTEXT_INTEGRITY, $correlation, $started, $gen,
                    ['requested' => $requested, 'denied' => $denied, 'ctx' => $ctx,
                     'profile' => (string) $profile->key]);
            }

            $gen->govern(['sensitivity' => $ctx->level()] + $gov);   // ما قُرئ حتى الآن يحدّد أيُّ مزوّدٍ يستقبله (C-013)
            $out = $gen->step($envelope, $catalog, $history);
            $usage = is_array($out['usage'] ?? null) ? $out['usage'] : $usage;
            $kind  = (string) ($out['kind'] ?? 'error');

            // تعذّر التصحيح ⇒ الجوابُ الأوّلُ يُنقّى أدناه، لا يضيع
            if ($kind === 'error' && $draft !== null) break;

            if ($kind === 'error') {
                $code = (string) ($out['code'] ?? AskFailures::MODEL_FAILURE);

                /*
                 * **ودليلُ السياقِ يُسجَّل مع الإخفاقِ لا مع النجاحِ وحدَه.**
                 *
                 * كان إخفاقُ النموذجِ يُسجَّل بـ`chars = 0` و`rows = 0` مهما
                 * قُرئ قبلَه — **فالصفُّ الذي يدّعي ضيقَ السياقِ لا يحمل عنه
                 * رقماً واحداً**، ولا يُشخَّص بعدَه شيء.
                 */
                return self::fail(AskFailures::known($code) ? $code : AskFailures::MODEL_FAILURE,
                    $correlation, $started, $gen,
                    ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key,
                     'executed' => $executed, 'ctx' => $ctx]);
            }

            if ($kind === 'answer') {
                $answer = is_string($out['answer'] ?? null) ? $out['answer'] : null;
                $cited  = array_values(array_filter((array) ($out['sources'] ?? []), 'is_int'));
                // **جوابٌ بلغ سقفَ رموزِ المخرَجِ مبتورٌ** — ويُعلَن جزئيّاً كما
                // يُعلَن قصُّ السياق، فلا يُقرأ الناقصُ تامّاً
                $truncatedAnswer = (bool) ($out['partial'] ?? false);

                // ── **رقمٌ لم يُقرأ ⇒ جولةُ تصحيحٍ واحدة** (C-019) — يُسمّى له، فيقرأ أو يُصحّح أو يحذف ──
                $wrong = $draft === null && $read > 0 && $step + 1 < $maxSteps && is_string($answer)
                    && array_filter($cited, fn (int $n) => ! $ctx->isKnownSource($n)) === []   // المرجعُ المختلَقُ يُسمّى باسمِه أدناه
                    ? (new AnswerFigures($ctx->readings(), $asked))->unsupported(Redactor::text($answer)) : [];
                if ($wrong === []) break;
                $draft = [$answer, $cited, $truncatedAnswer];
                $history[] = ['tool' => '', 'ok' => false, 'answer' => $answer, 'figures' => array_slice($wrong, 0, 10),
                    'why' => 'أرقامٌ في الجواب لم تَرِد في ما قُرئ'];
                $answer = null;
                continue;
            }

            if ($kind !== 'tool') {
                return self::fail(AskFailures::MODEL_FAILURE, $correlation, $started, $gen,
                    ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key,
                     'executed' => $executed, 'ctx' => $ctx]);
            }

            // ── الحارسُ الثاني: التصريحُ عند التنفيذِ، مستقلٌّ عن الكتالوج ──
            $tool = is_string($out['tool'] ?? null) ? $out['tool'] : '';
            $args = is_array($out['args'] ?? null) ? $out['args'] : [];
            $requested[] = $tool;

            // **ومنعُ السياسةِ للأدواتِ منعٌ للتنفيذِ أيضاً** — لا لإعلانِها وحدَه
            $why = $verdict['tools'] ? ($sample === null ? self::authorize($tool, $args, $u) : $sample->refuses($tool, $args)) : 'سياسةُ الذكاءِ لا تسمح بالأدواتِ في هذا الطلب';

            /*
             * **وطلبٌ مكرَّرٌ حرفيّاً لا يُنفَّذ مرّتين.**
             *
             * نموذجٌ عالقٌ في حلقةٍ يُعيد الطلبَ نفسَه حتّى تنفد الميزانيّة،
             * **وكلُّ إعادةٍ استعلامُ قاعدةٍ كامل** يعيد الصفوفَ التي في
             * المظروفِ أصلاً. فالرفضُ هنا يوفّر القراءةَ ويقول للنموذجِ
             * صراحةً إنّ النتيجةَ عنده — وهو أنفعُ من تكرارٍ صامت.
             */
            $print = $tool . '|' . json_encode($args, JSON_UNESCAPED_UNICODE);
            if ($why === null && isset($seen[$print])) {
                $why = 'طلبٌ مكرَّرٌ حرفيّاً — نتيجتُه في المظروفِ سلفاً';
            }

            if ($why === null && $executed >= $maxTools) {
                $why = 'بلغ الطلبُ سقفَ قراءاتِ القاعدةِ المسموحة';
            }

            if ($why !== null) {
                $denied[] = $tool;
                $ctx->trust('rejected_step_' . $step, ['tool' => $tool, 'why' => $why]);
                $history[] = ['tool' => $tool, 'ok' => false, 'why' => $why];
                continue;
            }

            $seen[$print] = true;
            $executed++;
            $result = $sample === null ? AskTools::run($tool, $args, $u) : $sample->read($tool, $args);
            $added  = $ctx->addResult($result);
            $watch?->read($ctx->sources());
            if ($added['accepted']) $read++;
            if ($progress) {
                $mod = is_string($result['module'] ?? null) ? hub_mod((string) $result['module']) : null;
                $progress(['stage' => 'read', 'tool' => $tool, 'rows' => (int) $added['rows'],
                    'label' => is_array($mod) ? (string) ($mod['label'] ?? '') : null]);
            }

            $history[] = ['tool' => $tool, 'ok' => (bool) $added['accepted'],
                          'rows' => $added['rows'], 'source' => $added['source'], 'why' => $added['why']];
        }

        if ($draft !== null && trim((string) $answer) === '') [$answer, $cited, $truncatedAnswer] = $draft;

        // ── ومن سُحب حقُّه والنموذجُ يكتب لا يصله ما قُرئ قبل السحب ──
        if ($watch !== null && ! $watch->sameReader()) {
            return self::fail(AskFailures::RIGHTS_CHANGED, $correlation, $started, $gen, ['requested' => $requested, 'denied' => $denied,
                'usage' => $usage, 'profile' => (string) $profile->key, 'executed' => $executed, 'ctx' => $ctx]);
        }

        if ($answer === null) {
            return self::fail(AskFailures::TOOL_BUDGET, $correlation, $started, $gen,
                ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key,
                 'executed' => $executed, 'ctx' => $ctx]);
        }

        $answer = trim(Redactor::text($answer));
        if ($answer === '') {
            return self::fail(AskFailures::MODEL_FAILURE, $correlation, $started, $gen,
                ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key, 'ctx' => $ctx]);
        }

        // ── المراجعُ تُصادَق على ما قرأه الخادمُ لا على ما قاله النموذج ──
        foreach ($cited as $n) {
            if (! $ctx->isKnownSource((int) $n)) {
                return self::fail(AskFailures::FORGED_SOURCE, $correlation, $started, $gen,
                    ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key, 'ctx' => $ctx]);
            }
        }

        /*
         * ── **رقمٌ بلا قراءةٍ تخمينٌ — ولو بدا واثقاً** (قبولُ إنتاجٍ · «كم مشروعاً») ──
         *
         * **وموضعُه بعد مصادقةِ المراجعِ مقصود:** جوابٌ يخترع مرجعاً `[#9]`
         * ويحمل رقماً يستوفي الشرطين معاً، **واختلاقُ المرجعِ أدقُّ تشخيصاً**
         * — فهو يقول ما فعله النموذجُ بالضبط. وتقديمُ هذا الحارسِ كان يبتلع
         * `FORGED_SOURCE` ويُخفي أخطرَ السلوكين.
         *
         * السؤالُ الأوّلُ الحقيقيُّ كان «كم مشروع لدينا؟»، وهو **لا يُجاب من
         * معرفةِ نموذج**: العددُ حقيقةٌ في قاعدةِ Hub، مُنطَّقةٌ بشركةِ السائلِ
         * وصلاحيّتِه. فنموذجٌ يجيب برقمٍ ولم يُنفِّذ قراءةً واحدةً **اخترعه** —
         * ومصادقةُ المراجعِ وحدَها لا تمسكه، لأنّها تفحص ما استُشهد به لا ما
         * لم يُستشهد بشيءٍ أصلاً.
         *
         * **والحارسُ ضيّقٌ عمداً:** يُطبَّق على الأرقامِ وحدَها وحين **لا قراءةَ
         * البتّة**. فجوابٌ نصّيٌّ يمرّ كما كان، وجوابٌ برقمٍ بعد قراءةٍ حقيقيّةٍ
         * تحكمه مصادقةُ المراجعِ كما كانت. ولا يُوسَّع إلى «كلُّ جوابٍ يلزمه
         * مصدر» — فذاك يمنع «لا أجد ما يجيب في نطاقِك» وهي إجابةٌ صحيحة.
         */
        // **والقراءةُ التي فشلت ليست قراءة** — كان عدُّ المحاولاتِ يفتح البابَ لرقمٍ بعد فشل
        if ($read === 0 && preg_match('/[0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $answer)) {
            return self::fail(AskFailures::UNSOURCED_NUMBER, $correlation, $started, $gen,
                ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key,
                 'executed' => $executed, 'ctx' => $ctx]);
        }

        /*
         * ── **ولا جوابَ نهائيٌّ بلا قراءةٍ نفّذها الخادم** (`21b7633f`) ──
         *
         * دفاعٌ في العمقِ **فوق** إصلاحِ وصولِ السؤالِ لا بدلاً منه. فحتّى مع
         * سؤالٍ يصل، قد يُنتج نموذجٌ جواباً من معرفتِه أو يدّعي «لا توجد
         * بيانات» — **وكلاهما ادّعاءٌ عن شركةِ السائلِ لا يملكه**.
         *
         * **و«لم أقرأ شيئاً» ليست «لا توجد بيانات».** الثانيةُ حقيقةٌ لا تُقال
         * إلّا بقراءةٍ وقعت وعادت فارغة: عدٌّ صفرٌ، أو استعلامٌ بلا صفوف. أمّا
         * قراءةٌ لم تقع — أو مُنعت صلاحيّةً، أو أخفقت — فلا تُنتج علماً بعدمٍ
         * البتّة. **وخلطُهما يجعل منعَ صلاحيّةٍ يُقرأ «شركتُك فارغة»**.
         *
         * **والحارسُ لا يُخفي السببَ الأصليَّ**: إن لم يصل السؤالُ فالنموذجُ
         * لن يطلب أداةً، فيقع هنا بتصنيفٍ يُسمّي ما جرى — لا بجوابٍ يُصدَّق.
         */
        if ($executed === 0) {
            return self::fail(AskFailures::NO_SERVER_READ, $correlation, $started, $gen,
                ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                 'profile' => (string) $profile->key,
                 'executed' => $executed, 'ctx' => $ctx]);
        }


        // ── **وما بقي بلا سندٍ لا يُعرَض**: تُحذف جملتُه ويُقال ذلك، أو يُرَدّ الجوابُ إن لم يبقَ منه شيء ──
        $figures = new AnswerFigures($ctx->readings(), $asked);
        $removed = $figures->unsupported($answer) !== [];
        if ($removed) {
            $clean = $figures->without($answer);
            if ($clean === null) {
                return self::fail(AskFailures::UNSUPPORTED_FIGURE, $correlation, $started, $gen,
                    ['requested' => $requested, 'denied' => $denied, 'usage' => $usage,
                     'profile' => (string) $profile->key, 'executed' => $executed, 'ctx' => $ctx]);
            }
            $answer = $clean;
        }
        // والمتوقَّعُ لا يُقرأ حاصلاً، وما ادّعاه فعلاً أو قدّمه مقيساً يُصحَّح تحته (C-020)، ولا يُقال عن رقمٍ مرّتين
        $ahead = $figures->expectedAsMeasured($answer);
        $claims = ClaimCheck::under($answer, $q, $ctx->readings(), $ahead);
        $answer .= ($removed ? "\n\n" . self::REMOVED : '') . ($ahead !== [] ? "\n\n" . self::EXPECTED . implode('، ', $ahead) . '.' : '') . $claims;
        // ── عمرُ الرقم يُقال ولو لم يقله النموذج ──
        if (($age = FigureAge::note($ctx->sources())) !== null) $answer .= "\n\n" . $age;
        // ── وسندُ كلِّ حكمٍ قانونيّ: قاعدتُه ونسختُها ومصدرُها، أو «لا نعرف» ──
        if (($stamp = RuleStamp::under($ctx->sources())) !== null) $answer .= "\n\n" . $stamp;
        // ── «لا يوجد» وقد قُرئ ما فُتح عليه السؤالُ وحدَه: عدمُه فيه ليس عدماً في السجلّات ──
        if ($opened !== null && $executed === count($opened['history']) && preg_match(self::NONE, $answer) === 1) $answer .= "\n\n" . self::ONLY_OPENED;
        // ── وما لم يُقرأ من الملفِّ المرفق ──
        if (($missed = $opening?->missed($ctx->readings())) !== null) $answer .= "\n\n" . $missed;

        $budget  = $ctx->budget();
        $partial = (bool) $budget['truncated'] || $truncatedAnswer || $removed;
        $code    = $removed ? AskFailures::UNSUPPORTED_FIGURE : AskFailures::PARTIAL_RESULT;

        AskAudit::asked([
            'correlation' => $correlation,
            'tools'       => $requested,
            'requested'   => $requested,
            'denied'      => $denied,
            'offered'     => count($catalog),
            'domains'     => $spec['domains'],
            'modules'     => array_values(array_filter(array_map(
                static fn (array $s) => $s['module'], $ctx->sources()))),
            'sources'     => count($ctx->sources()),
            'rows'        => (int) $budget['rows'],
            'chars'       => (int) $budget['chars'],
            'truncated'   => $partial,
            'executed'    => $executed,
            'calls'       => isset($usage['calls']) ? (int) $usage['calls'] : null,
            'profile'     => (string) $profile->key,
            'model'       => isset($usage['model']) ? (string) $usage['model'] : null,
            'generator'   => $gen->label(),
            'tokens'      => isset($usage['tokens']) ? (int) $usage['tokens'] : null,
            'cost'        => isset($usage['cost']) ? (float) $usage['cost'] : null,
            'reasoning_tokens' => isset($usage['reasoning']) ? (int) $usage['reasoning'] : null,
            'depth'       => count($requested),
            'ms'          => (int) round((microtime(true) - $started) * 1000),
            'outcome'     => $partial ? 'partial' : 'ok',
            'why'         => $removed ? AskFailures::UNSUPPORTED_FIGURE : null,
        ]);

        return [
            'ok'      => true,
            'answer'  => $answer,
            'sources' => $ctx->sources(),
            'failure' => $partial ? $code : null,
            'message' => $partial ? AskFailures::message($code) : null,
            'partial' => $partial,
            'budget'  => $budget,
            'meta'    => self::requestMeta($correlation, $started, $gen, (string) $profile->key, $usage),
            'blocks'  => $sample !== null ? [] : AskBlocks::of($ctx->readings(), array_map('intval', $cited)),
        ];
    }

    /**
     * **تصريحُ التنفيذ** — الحارسُ الثاني، ويُعاد بناؤه من الصفرِ كلَّ مرّة.
     *
     * يعود `null` إن جاز التنفيذُ، وإلّا **سببٌ لا يكشف ما لا يملكه الطالب**:
     * «غيرُ متاحة» لا «موجودةٌ وممنوعة». فالتفريقُ بينهما يرسم للمهاجمِ خريطةَ
     * ما عند غيرِه.
     */
    public static function authorize(string $tool, array $args, mixed $user): ?string
    {
        if ($user === null || ! AskPolicy::canAsk($user)) return 'لا صلاحيّةَ لاستعمالِ المساعد';
        if (! in_array($tool, AskTools::names(), true)) return 'أداةٌ غيرُ معروفة';
        if (in_array($tool, self::WRITE_TOOLS, true)) return 'الكتابةُ خارجَ نطاقِ هذه المرحلة';

        $registry = AskToolRegistry::current();
        if ($registry->has($tool)) return $registry->refusal($tool, $args, $user);

        // **الكتالوجُ يُبنى الآن لا من ذاكرةِ أوّلِ الطلب** — وهذا ما يُغلق TOCTOU
        $catalog = AskTools::catalog($user);

        $module = $args['module'] ?? null;
        if ($module !== null) {
            if (! is_string($module) || ! isset($catalog[$module])) return 'وحدةٌ غيرُ متاحةٍ لك';
        }

        // **الشكلُ يُفحَص قبل القيمة.** وسيطٌ يصل مصفوفةً حيث يُنتظَر عددٌ كان
        // يُحوَّل إلى نصٍّ فيرفع تحذيراً — أي أنّ **حمولةً فاسدةً تُسقط الحارسَ
        // نفسَه** بدل أن يردَّها. فيُفحَص النوعُ أوّلاً ويُرَدُّ ما ليس قياسيّاً.
        // والمعرّفُ نصٌّ لا عدد: كلُّ وحدةٍ مفتاحُها UUID، وعدُّه عدداً كان يردّ كلَّ `hub_record`
        if (array_key_exists('id', $args) && ! (is_int($args['id']) || (is_string($args['id']) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $args['id'])))) return 'معرّفٌ غيرُ صالح';

        foreach (['limit', 'page'] as $numeric) {
            if (! array_key_exists($numeric, $args)) continue;

            $v = $args[$numeric];
            if (is_int($v)) continue;
            if (! is_string($v) || ! ctype_digit($v)) return 'وسيطٌ عدديٌّ غيرُ صالح';
        }

        if (isset($args['filters']) && ! is_array($args['filters'])) return 'شكلُ تصفيةٍ غيرُ صالح';

        return null;
    }

    // ── الداخل ────────────────────────────────────────────────────────

    /**
     * سؤالُ المتابعة بسياقه: أسئلةُ صاحبه السابقة أوّلاً (مطهَّرةً ومقصوصة) ثمّ السؤالُ الحاليّ.
     * نصُّ المستخدم نفسِه في موضعه نفسِه (رسالةُ المستخدم) — فلا يرتفع إلى ثقةٍ لا يستحقّها.
     *
     * @param  list<string>  $earlier
     */
    private static function withEarlier(string $q, array $earlier): string
    {
        $prior = [];
        foreach (array_slice($earlier, -AskMemory::EARLIER) as $e) {
            $e = AskPolicy::sanitizeQuestion((string) $e);
            if ($e !== null) $prior[] = '«' . Str::limit($e, AskMemory::EARLIER_CHARS, '…') . '»';
        }
        if ($prior === []) return $q;

        return 'أسئلتي السابقةُ في هذه المحادثة (للسياق فقط — اقرأ بياناتِها من جديد بالأدوات): '
            . implode(' · ', $prior) . "
سؤالي الآن: " . $q;
    }

    private static function fail(string $code, string $correlation, float $started,
                                 AskGenerator $gen, array $extra = []): array
    {
        $ctx    = $extra['ctx'] ?? null;
        $budget = $ctx instanceof AskContext ? $ctx->budget() : [];

        AskAudit::asked([
            'correlation' => $correlation,
            'tools'       => (array) ($extra['requested'] ?? []),
            'requested'   => (array) ($extra['requested'] ?? []),
            'denied'      => (array) ($extra['denied'] ?? []),
            'rows'        => (int) ($budget['rows'] ?? 0),
            'chars'       => (int) ($budget['chars'] ?? 0),
            'truncated'   => (bool) ($budget['truncated'] ?? false),
            'executed'    => (int) ($extra['executed'] ?? 0),
            'calls'       => isset($extra['usage']['calls']) ? (int) $extra['usage']['calls'] : null,
            /*
             * ── **والصفُّ الذي يُحقَّق فيه كان أفقرَ من صفِّ النجاح** ──
             * (قبولُ الإنتاج · `92dbd557`)
             *
             * أثرُ النجاحِ يحمل الغرضَ والنموذجَ والرموزَ والكلفة، **وأثرُ
             * الإخفاقِ لا يحمل منها شيئاً** — وهو وحدَه ما يُفتَح للتحقيق.
             * فمعرّفُ الطلبِ يُعطي «أخفق» ولا يقول **بأيِّ نموذجٍ ولا كم
             * أنفق**، فيُخمَّن ما كان يُقرأ.
             */
            'profile'     => isset($extra['profile']) ? (string) $extra['profile'] : null,
            'model'       => isset($extra['usage']['model']) ? (string) $extra['usage']['model'] : null,
            'tokens'      => isset($extra['usage']['tokens']) ? (int) $extra['usage']['tokens'] : null,
            'cost'        => isset($extra['usage']['cost']) ? (float) $extra['usage']['cost'] : null,
            'reasoning_tokens' => isset($extra['usage']['reasoning'])
                ? (int) $extra['usage']['reasoning'] : null,
            'generator'   => $gen->label(),
            'failure'     => $code,
            'ms'          => (int) round((microtime(true) - $started) * 1000),
            'outcome'     => 'failed',
            'why'         => $code,
        ]);

        return [
            'ok'      => false,
            'answer'  => null,
            'sources' => $ctx instanceof AskContext ? $ctx->sources() : [],
            'failure' => $code,
            'message' => AskFailures::message($code),
            'partial' => false,
            'budget'  => $budget,
            'meta'    => self::requestMeta($correlation, $started, $gen, null,
                (array) ($extra['usage'] ?? [])),
            'blocks'  => [],
        ];
    }

    private static function requestMeta(string $correlation, float $started, AskGenerator $gen,
                                 ?string $profile, array $usage): array
    {
        return [
            'correlation' => $correlation,
            'ms'          => (int) round((microtime(true) - $started) * 1000),
            'generator'   => $gen->label(),
            'live'        => $gen->isLive(),
            'profile'     => $profile,
            // **لا تفكيرَ ولا سياقَ خامٌّ هنا** — ما يُعرَض للمستخدمِ لا يحمل إلّا ما يخصّه
            'usage'       => array_intersect_key($usage,
                array_flip(['model', 'tokens', 'cost', 'reasoning'])),
            /*
             * **وعددُ النداءاتِ المدفوعةِ يُعرَض ولو أخفق الطلب.**
             *
             * كان يُحسَب في المولِّدِ ويُسجَّل في الأثر، **ثمّ يُصفّى هنا**
             * فلا يراه من يُشخّص من الشاشة: طلبٌ أنفق نداءين وأخفق يبدو
             * كأنّه لم يُنفق شيئاً. وهو **عددٌ لا يحمل سرّاً**.
             */
            'calls'       => (int) ($usage['calls'] ?? 0),
        ];
    }
}
