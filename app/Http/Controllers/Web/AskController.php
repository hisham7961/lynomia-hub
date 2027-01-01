<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskFile;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskOpening;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskSubject;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Voice\VoiceQuestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * **شاشةُ «اسأل Hub»** (المرحلة ٣ · P3-W6).
 *
 * ── **البابُ صلاحيّةٌ والتوافرُ رسالةٌ داخلَ الصفحة** ──
 *
 * `canAsk` وحدَها تفتح الصفحة. أمّا جاهزيّةُ البوّابةِ والغرضِ فتُقال **في
 * الصفحة**، لا بإخفائها: لو أُخفيت عند انقطاعِ خدمةٍ لظنَّ صاحبُ الصلاحيّةِ
 * أنّه فقدها، وهو العيبُ نفسُه الذي يفصله `AskFailures`.
 *
 * ── **والمحادثةُ المحفوظة: مرحلتُها جاءت بشروطها كاملة** (المرحلة ٢ · v2.605.0) ──
 *
 * كانت المرحلةُ ٣ ترفض الحفظ: سؤالٌ مثل «كم راتبُ فلان؟» يصير صفّاً يُقرأ لاحقاً
 * بصلاحيّاتٍ غيرِ صلاحيّةِ سائله. وقالت إنّ المحفوظاتِ تحتاج «مِلكيّةً ونطاقاً وتحقّقاً
 * عند كلِّ قراءةٍ وسياسةَ احتفاظٍ وحذف — ولا تُبنى بنصفها». وهي الآن في `AskMemory`
 * بالشروط تلك حرفاً: خيطٌ لصاحبه وحدَه، وجوابٌ لا يُعرَض ما لم تجتز مصادرُه الحارسَ
 * **من جديد**، وأسئلةٌ سابقةٌ فقط (لا أجوبة) تصل النموذج، ونصوصٌ مشفَّرةٌ خارجَ التدقيق،
 * ومقصُّ عمرٍ ومحوٌ لصاحبه. وأثرُ التدقيقِ ما زال يقول مَن سأل ومتى — لا ماذا.
 *
 * ── **وما لا يُعرَض أبداً** ──
 *
 * لا حمولةَ أداةٍ خام، ولا مظروفَ سياق، ولا سلسلةَ تفكير، ولا سرّ. المعروضُ
 * **جوابٌ مُصادَقٌ ومصادرُه التي قرأها الخادمُ** لا التي ادّعاها النموذج.
 */
class AskController extends Controller
{
    /** حارسُ الصفحة — **هو نفسُه شرطُ ظهورِ الرابطِ** في الشريطِ ولوحةِ الأوامر */
    protected function gate(): void
    {
        AskPolicy::gate();
    }

    public function index(Request $r)
    {
        $this->gate();
        // `?module=&id=` من زرِّ السجل: تفتح الصفحةَ عنه ولا تسأل، فلا كلفةَ لفتحها
        $open = $this->opening($r);

        return view('ask.index', $this->screen($open->thread, false, $open->about));
    }

    /** خيطُ غيرِه وسجلٌّ ليس له ٤٠٤ كغيرِ الموجود (لا «ممنوع» تُفشي الوجود) */
    private function opening(Request $r): AskOpening
    {
        return AskOpening::of($r->user(), $r->only(['q', 'thread', 'module', 'id', 'file'])) ?? abort(404);
    }

    /** يسأل ويعرض — ويحفظ في خيطِ صاحبه إن كانت الذاكرةُ مفعَّلة (`AskMemory`) */
    public function run(Request $r)
    {
        $this->gate();

        return view('ask.index', $this->answer($r, $this->opening($r)));
    }

    /**
     * **السؤالُ نفسُه مع تقدّم القراءة** (المرحلة ٢ · «تدفّقُ الجواب» بصيغته الصادقة): أحداثُ SSE بكلِّ
     * خطوةِ تفكيرٍ وكلِّ قراءةٍ مُنطَّقةٍ تمّت (وحدتُها وعددُ صفوفها) — **ولا حرفَ من الجواب قبل مصادقة
     * مراجعه**: الحدثُ الأخيرُ (`done`) يحمل الصفحةَ نفسَها التي يعيدها `run`. والمسارُ ذاتُ الحرّاس
     * (`answer()` واحدٌ للمسارين)، وبلا JavaScript يبقى النموذجُ العاديّ.
     */
    public function stream(Request $r)
    {
        $this->gate();
        // خيطُ غيرِه ٤٠٤ **قبل** فتح البثّ — فلا يُرسَل رأسُ 200 لطلبٍ مرفوض
        $open = $this->opening($r);

        return response()->stream(function () use ($r, $open) {
            // **يُكمل وإن أُغلق التبويب**: النداءُ دُفع ثمنُه، فالتدقيقُ ودورُ الخيط يُكتبان ولو غاب المتلقّي
            ignore_user_abort(true);
            $send = function (string $event, array $data): void {
                if (connection_aborted()) return;
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                if (ob_get_level() > 0) @ob_flush();
                flush();
            };
            // **والخطأُ بعد رأس 200 حدثٌ يُقال** — لا صفحةُ ٥٠٠ داخل بثٍّ بدأ فيقرؤها المتصفّحُ «انقطاعاً»
            try {
                $data = $this->answer($r, $open, function (array $p) use ($send) {
                    // الصياغةُ الواحدةُ للسطحَين (`AskPipeline::progressText`) — يبثّها الجوالُ حرفاً
                    $send('progress', ['stage' => $p['stage'], 'text' => AskPipeline::progressText($p)]);
                });
                // والـnonce مع الصفحة: تُكتب فوق صفحةٍ قائمة فتبقى سياستُها — والعميلُ يستبدله بـnonce صفحته
                $send('done', ['html' => view('ask.index', $data)->render(), 'nonce' => \App\Support\Security\ContentSecurity::nonce()]);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                $send('error', ['text' => $e->getStatusCode() === 404 ? 'لم تعُد هذه المحادثةُ موجودة' : 'تعذّر إكمالُ الطلب']);
            } catch (\Throwable $e) {
                report($e);
                $send('error', ['text' => 'تعذّر إكمالُ الجواب بسبب خطأٍ في الخادم — حاول مجدّداً']);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',   // nginx: لا يُخزَّن البثُّ مؤقّتاً
        ]);
    }

    /**
     * سؤالٌ يُقال فيعود نصّاً إلى مربّعه (C-027)، ولا يُسأل به شيء. والتسجيلُ يُمحى هنا مهما كان الجواب، ولو رُدّ صاحبُه.
     */
    public function voice(Request $r): JsonResponse
    {
        $file = $r->file('recording');
        try {
            $this->gate();
            abort_unless(VoiceQuestion::may($r->user()), 403, 'السؤال بالصوت يحتاج صلاحيته في دورك.');
            $in = $r->validate(VoiceQuestion::rules(), [], VoiceQuestion::LABELS);
            $res = VoiceQuestion::hear($in['recording'], $r->user(), isset($in['seconds']) ? (float) $in['seconds'] : null);

            return response()->json($res, $res['ok'] ? 200 : 422, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
        } finally {
            VoiceQuestion::discard($file);
        }
    }

    /** بابٌ واحدٌ للسؤال — للعرض العاديّ وللبثّ: ما فُتح عليه (`AskOpening`)، والمتابعة، والحفظ @return array<string,mixed> */
    private function answer(Request $r, AskOpening $open, ?\Closure $progress = null): array
    {
        $asked    = AskPolicy::sanitizeQuestion($open->question);
        $result   = $open->ask($r->user(), $progress);
        // يُحفظ دورٌ فقط إن كانت الذاكرةُ مفعَّلةً والسؤالُ غيرَ فارغ — وهو وحدَه ما يُسقَط من التاريخ المعروض
        $saved    = AskMemory::enabled() && $asked !== null;
        $thread   = $open->record($r->user(), $result);

        // **`array_merge` لا `+`**: عاملُ الجمعِ يُبقي مفاتيحَ الطرفِ الأيسر،
        // و`screen()` يحمل `result => null` — فكان الجوابُ يُبنى ثمّ يُطمَس
        // بفراغٍ قبل العرض، والصفحةُ تعود كأن شيئاً لم يكن.
        return array_merge($this->screen($thread, $saved, $open->about), [
            'result' => $result,
            // **السؤالُ يُعاد عرضُه للمستخدمِ نفسِه** — لا يُخزَّن ولا يُدقَّق
            'asked'  => $asked,
            // وما صاغه الخادمُ لا يُعاد إلى مربّع الكتابة كأنّ صاحبَه كتبه
            'typed'  => $open->typed && $asked !== null,
        ] + ($thread === null ? ['file' => $open->fileCard()] : []));
    }

    /** محوُ خيطٍ واحدٍ أو كلِّ خيوط صاحب الجلسة — لا يمسّ خيطَ غيره أبداً */
    public function forget(Request $r)
    {
        $this->gate();
        $one = $r->filled('thread') ? (string) $r->input('thread') : null;
        if ($one !== null) abort_if(AskMemory::open($r->user(), $one) === null, 404);
        $n = AskMemory::forget($r->user(), $one);

        return redirect()->route('ask.index')->with('ok', $one ? 'مُحيت المحادثة' : "مُحيت محادثاتُك ({$n})");
    }

    /**
     * حالةُ الشاشةِ المشتركة — **ولا سرَّ فيها ولا تفصيلَ بنيةٍ داخليّة**.
     *
     * @param  bool  $justAsked  الدورُ الأخيرُ معروضٌ جواباً حيّاً فلا يُكرَّر في التاريخ
     * @param  ?AskSubject  $about  السجلُّ الذي يُسأل عنه
     * @return array<string,mixed>
     */
    private function screen(?\App\Models\AskThread $thread = null, bool $justAsked = false, ?AskSubject $about = null): array
    {
        $u = auth()->user();
        $threads = AskMemory::threads($u);
        $turns = $thread ? AskMemory::turns($u, $thread) : [];
        if ($justAsked) array_pop($turns);

        $ready   = AskPolicy::ready();
        $profile = AskPolicy::profile();
        $canFix  = \App\Support\Ai\Center\AiAccess::canManage();
        // زرُّ الصوت يُعرض إن كان يعمل الآن. وما ينقصه يُقال لمن يُصلحه وحدَه، وبعد أن فُعِّل
        $spoken  = VoiceQuestion::may($u) && $ready;
        $mute    = $spoken ? VoiceQuestion::whyNot($u) : null;
        if ($spoken && $mute === null) request()->attributes->set('ask_voice', true);

        return [
            'ready'    => $ready,
            'whyNot'   => $ready ? null : AskPolicy::whyNot(),
            'profile'  => $profile?->label,
            // عددُ الوحداتِ المتاحةِ له — **بلا أسمائها**: الأسماءُ خريطةٌ لما
            // يملكه، وهي تُعرَض في الصفحةِ نفسِها لصاحبِها، فلا بأس. لكنّ
            // العددَ وحدَه يكفي للطمأنة قبل أوّلِ سؤال.
            'modules'  => count(AskTools::catalog()),
            'tools'    => AskTools::names(),
            // **الحدودُ كما تُفرَض الآن لا كما كُتبت يوماً** — فالمضبوطُ من
            // الإعداداتِ يُغيّر السلوكَ، وشاشةٌ تعرض الثابتَ تَعِد بما لا يقع
            'limits'   => [
                'question' => AskPolicy::MAX_QUESTION_CHARS,
                'steps'    => AskPolicy::maxToolCalls(),
                'rows'     => AskPolicy::MAX_ROWS_PER_TOOL,
                // **والسقفُ الذي يُنتج `OUTPUT_LIMIT` يُعرَض** — فرسالةُ الإخفاقِ
                // تُحيل إليه، وقارئُها كان لا يرى كم هو الآن
                'output'   => AskPolicy::maxOutputTokens(),
            ],
            'result'   => null,
            'asked'    => null,
            'typed'    => false,
            // **من يملك الإصلاحَ يُعطى الطريقَ إليه** — ولا يُعرَض لغيرِه بابٌ مغلق
            'canFix'   => $canFix,
            /*
             * **أيصلح النموذجُ لسؤالٍ قصير؟** — من التهيئةِ لا من نداء.
             *
             * ولمن يملك التبديلَ وحدَه: اسمُ النموذجِ وقدراتُه تفصيلُ بنيةٍ لا
             * يخصّ السائل، **وعرضُه للجميعِ يوسّع سطحَ المعرفةِ بلا فائدةٍ له**.
             */
            'voice'    => $spoken && $mute === null ? VoiceQuestion::card($u) : null,
            'voiceWhy' => $canFix && $mute !== null && VoiceQuestion::enabledFor($u) ? $mute : null,
            'advisory' => ($canFix && $profile !== null)
                ? \App\Support\Ai\Ask\AskModelAdvisory::read($profile) : null,
            'failures' => AskFailures::MESSAGES,
            // الذاكرة (المرحلة ٢): خيوطُه وحدَه، والأدوارُ بأجوبةٍ مُعادةِ التحقّق
            'memory'   => AskMemory::enabled(),
            'memoryDays' => AskMemory::days(),
            'threads'  => $threads,
            'threadsAbout' => AskSubject::ofThreads($u, $threads),
            'thread'   => $thread,
            'turns'    => $turns,
            'about'    => $about?->card($u),
            // ملفُّ المحادثة، وما يُقبل منه الآن
            'file'     => AskFile::ofThread($thread)?->card(),
            'fileTakes' => ['kb' => AskFile::maxKb(), 'size' => hub_bytes(AskFile::maxKb() * 1024), 'pages' => AskFile::MAX_PAGES,
                'types' => '.' . implode(',.', AskFile::TYPES)],
        ];
    }
}
