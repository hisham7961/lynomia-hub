<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AskThread;
use App\Models\User;
use App\Support\Ai\Ask\AskFigures;
use App\Support\Ai\Ask\AskFile;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskOpening;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskSubject;
use App\Support\Ai\Voice\VoiceQuestion;
use App\Support\Collaboration\NotificationLink;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * **«اسأل Hub» على الجوال** — المرحلة ٢ (`docs/ai-hub/46-ai-roadmap.md` §٤).
 *
 * **لا قاعدةَ ثانية:** السؤالُ يمرّ بـ`AskPipeline::ask` نفسِه (الحوكمة · الأدوات المُنطَّقة · مصادقةُ
 * المراجع)، والخيوطُ بـ`AskMemory` نفسِها (لصاحبها وحدَه · الجوابُ يُعاد تحقّقُه عند كلِّ قراءة ·
 * المتابعةُ بالأسئلة لا بالأجوبة). والبابُ `AskPolicy::canAsk` كالويب — وحسابُ العميل محجوبٌ قبله
 * بسياج `mobile.portal` (قائمةٌ بيضاء لا تشمل هذه المسارات).
 *
 * **وما يصل التطبيق:** الجوابُ المُصادَق ومصادرُه (وسمُ الوحدة وعددُ صفوفها ومعرّفاتُها للروابط العميقة)
 * — لا مظروفَ ولا حمولةَ أداةٍ ولا مفتاحَ ملاحظة. والإخفاقُ رمزٌ آليٌّ (`failure`) يُفرَّع عليه، ورسالةٌ عربيّة.
 */
class MobileAskController extends Controller
{
    private function gate(Request $r): ?Response
    {
        $r->attributes->set('request_source', 'mobile');
        if (! AskPolicy::canAsk($r->user())) {
            return Api::error(Api::FORBIDDEN, 403, '«اسأل Hub» يحتاج صلاحيّةَ استعمالِ المساعد');
        }

        return null;
    }

    private function ok(array $data, int $status = 200): Response
    {
        return response()->json(['data' => $data, 'request_id' => Api::requestId()], $status,
            [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** خيطُ صاحب الجلسة أو ٤٠٤ — غيرُ الموجود وخيطُ غيرِه سواء */
    private function thread(Request $r, ?string $id): AskThread|Response|null
    {
        if ($id === null || $id === '') return null;
        $t = AskMemory::open($r->user(), $id);

        return $t ?? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
    }

    /**
     * ما فُتح عليه السؤال: خيطُه، والسجلُّ الذي أمامه بوحدته ومعرّفِه وحدَهما (ولا عنوانَ يُؤخذ من التطبيق)، وملفٌّ
     * يُقرأ نصُّه ولا يُحفظ أصلُه. خيطُ غيرِه وسجلٌّ ليس له ٤٠٤ كغيرِ الموجود. و`q` تُترك لمن فتح سجلّاً أو أرفق ملفّاً، فيصوغ
     * الخادمُ السؤال. وما لا يُقرأ من الملفّات يعود إخفاقاً برمزِه (`FILE_*`) كأيِّ سؤالٍ لم يُجَب.
     */
    private function opening(Request $r): AskOpening|Response
    {
        $data = $r->validate([
            'q' => ['nullable', 'required_without_all:module,file', 'string', 'max:' . AskPolicy::MAX_QUESTION_CHARS],
            'thread' => ['nullable', 'string', 'max:64'],
            'module' => ['nullable', 'required_with:id', 'string', 'max:40'],
            'id' => ['nullable', 'required_with:module', 'string', 'max:64'],
            // لا قاعدةَ `file`: ملفٌّ قطعه الخادمُ لحجمه يصل برمزِه (`FILE_TOO_BIG`) لا «فشل الرفع»
            'file' => ['nullable', function (string $name, mixed $file, \Closure $fail) {
                if (! $file instanceof UploadedFile) $fail('أرسل الملفَّ نفسَه في الحقل file (multipart/form-data).');
            }],
        ], [], ['q' => 'السؤال', 'module' => 'وحدة السجل', 'id' => 'معرّف السجل', 'file' => 'الملف']);

        return AskOpening::of($r->user(), $data) ?? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
    }

    /** `POST ask` — سؤالٌ (ومتابعةٌ في خيطٍ بـ`thread`، أو عن سجلٍّ بـ`module` و`id`) */
    public function ask(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;
        $open = $this->opening($r);
        if ($open instanceof Response) return $open;

        $result = $open->ask($r->user());

        return $this->ok($this->payload($r->user(), $open, $result, $open->record($r->user(), $result)));
    }

    /** `GET ask/voice`: أيُعرض زرُّ السؤال بالصوت، وحدودُ التسجيل. وما ينقصه يُقال نصّاً */
    public function voiceCard(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;

        return $this->ok(VoiceQuestion::card($r->user()));
    }

    /**
     * `POST ask/voice` (F-025): تسجيلٌ يعود نصّاً إلى مربّع السؤال، ولا يُسأل به شيء. يُمحى التسجيلُ عندنا مهما كان الجواب،
     * وعلى التطبيق أن يمحوه من الهاتف كذلك.
     */
    public function voice(Request $r): Response
    {
        $file = $r->file('recording');
        try {
            if ($deny = $this->gate($r)) return $deny;
            if (! VoiceQuestion::may($r->user())) return Api::error(Api::FORBIDDEN, 403, 'السؤال بالصوت يحتاج صلاحيته في دورك.');
            $in = $r->validate(VoiceQuestion::rules(), [], VoiceQuestion::LABELS);
            $res = VoiceQuestion::hear($in['recording'], $r->user(), isset($in['seconds']) ? (float) $in['seconds'] : null, (string) ($in['language'] ?? 'ar'));

            return $res['ok'] ? $this->ok(['text' => $res['text'], 'cut' => $res['cut']])
                : Api::error(Api::BUSINESS_RULE_VIOLATION, 422, $res['message'], ['reason' => $res['code']]);
        } finally {
            VoiceQuestion::discard($file);
        }
    }

    /**
     * `POST ask/stream` — السؤالُ نفسُه **بالبثّ** (SSE · خطّة التطبيق 4.7): أحداثُ الويب
     * نفسُها — `progress` ثمّ `done` أو `error` — بحمولاتٍ JSON. البابُ والتحقّقُ والخيطُ
     * (غيرُه ٤٠٤) **قبل** فتح البثّ، فلا يُرسَل رأسُ 200 لطلبٍ مرفوض؛ والخنقُ على المسار
     * (`AskPolicy::THROTTLE`). `done` يحمل حمولةَ `POST ask` حرفاً (الجوابُ لا يُبثّ قبل
     * مصادقة مراجعه — الأنبوبُ نفسُه)، و`error` رمزاً آليّاً + نصّاً عربيّاً.
     */
    public function stream(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;
        $open = $this->opening($r);
        if ($open instanceof Response) return $open;
        $user = $r->user();
        $requestId = Api::requestId();

        return response()->stream(function () use ($open, $user, $requestId) {
            // **يُكمل وإن انقطع الاتصال**: النداءُ دُفع ثمنُه، فالتدقيقُ ودورُ الخيط يُكتبان
            ignore_user_abort(true);
            $send = function (string $event, array $payload): void {
                if (connection_aborted()) return;
                echo 'event: ' . $event . "\n" . 'data: '
                    . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                if (ob_get_level() > 0) @ob_flush();
                flush();
            };
            try {
                $result = $open->ask($user, function (array $p) use ($send) {
                    $send('progress', array_filter([
                        'stage' => (string) $p['stage'],
                        'step' => isset($p['step']) ? (int) $p['step'] : null,
                        'label' => $p['label'] ?? null,
                        'rows' => isset($p['rows']) ? (int) $p['rows'] : null,
                        'text' => AskPipeline::progressText($p),
                    ], fn ($v) => $v !== null));
                });
                $send('done', ['data' => $this->payload($user, $open, $result, $open->record($user, $result)), 'request_id' => $requestId]);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                $send('error', $e->getStatusCode() === 404
                    ? ['code' => Api::RESOURCE_NOT_FOUND, 'text' => 'لم تعُد هذه المحادثةُ موجودة', 'request_id' => $requestId]
                    : ['code' => Api::codeFor($e->getStatusCode()), 'text' => 'تعذّر إكمالُ الطلب', 'request_id' => $requestId]);
            } catch (\Throwable $e) {
                report($e);
                $send('error', ['code' => Api::INTERNAL_ERROR,
                    'text' => 'تعذّر إكمالُ الجواب بسبب خطأٍ في الخادم — حاول مجدّداً', 'request_id' => $requestId]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',   // nginx: لا يُخزَّن البثُّ مؤقّتاً
        ]);
    }

    /** حمولةُ الجواب الواحدة — لـ`POST ask` ولحدث `done` في البثّ (لا شكلان يفترقان) */
    private function payload(User $u, AskOpening $open, array $result, ?AskThread $thread): array
    {
        return [
            // السؤالُ كما أُجيب: يعرضه التطبيقُ حين يصوغه الخادمُ عن السجل
            'question' => (string) AskPolicy::sanitizeQuestion($open->question),
            'about' => $open->about?->card($u),
            'file' => AskFile::ofThread($thread)?->card() ?? $open->fileCard(),
            'ok' => (bool) $result['ok'],
            'answer' => $result['ok'] ? (string) $result['answer'] : null,
            'partial' => (bool) ($result['partial'] ?? false),
            'failure' => $result['ok'] ? null : (string) $result['failure'],
            'message' => (string) ($result['message'] ?? ''),
            'sources' => array_map(fn ($s) => [
                'n' => (int) ($s['n'] ?? 0),
                'module' => $s['module'] ?? null,
                'label' => $s['label'] ?? null,
                'rows' => (int) ($s['rows'] ?? 0),
                'ids' => array_values((array) ($s['ids'] ?? [])),
                'complete' => (bool) ($s['complete'] ?? false),
                'partial' => ! ($s['complete'] ?? false) || ! empty($s['partial']),
                'fields_left' => (int) ($s['fields_left'] ?? 0),
            ], (array) ($result['sources'] ?? [])),
            'figures' => array_map(self::figure(...), AskFigures::shape($u, (array) ($result['sources'] ?? []))),
            'blocks' => array_map(fn (array $b) => array_diff_key($b, ['url' => 1, 'open' => 1]), array_values((array) ($result['blocks'] ?? []))),
            'thread' => $thread?->id,
            'request' => (string) ($result['meta']['correlation'] ?? ''),
            'waiting' => isset($result['waiting']) ? self::waiting($result['waiting']) : null,
        ];
    }

    /** «ماذا ينتظرني؟» من السجلّات: كلُّ عنصرٍ بوجهته (سجلٌّ أو شاشة)، ولا رابطَ ويبٍ يخرج إلى الجوال */
    private static function waiting(array $w): array
    {
        return ['lead' => (string) $w['lead'], 'more' => (int) $w['more'], 'items' => array_map(fn (array $i) => [
            'kind' => $i['kind'], 'label' => $i['label'], 'title' => $i['title'], 'due' => $i['due'], 'days' => $i['days'], 'when' => $i['when'],
            'target' => $i['module'] === null ? null : ['module' => $i['module'], 'id' => $i['id'], 'action' => 'show'],
            'screen' => $i['module'] === null ? NotificationLink::screenOf($i['url']) : null,
        ], $w['items'])];
    }

    /** رابطُ الويب لا يخرج إلى الجوال: وجهتُه `screen` @param array<string, mixed> $f @return array<string, mixed> */
    private static function figure(array $f): array
    {
        return array_diff_key($f, ['url' => 1]);
    }

    /** `GET ask/threads` — خيوطي (الأحدثُ أوّلاً) */
    public function threads(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;
        $threads = AskMemory::threads($r->user());
        $about = AskSubject::ofThreads($r->user(), $threads);

        return $this->ok([
            'memory' => AskMemory::enabled(),
            'retention_days' => AskMemory::days(),
            // ما يُقبل من ملفٍّ مع السؤال الآن
            'file_limits' => ['types' => AskFile::TYPES, 'max_kb' => AskFile::maxKb(), 'max_pages' => AskFile::MAX_PAGES, 'max_chars' => AskFile::MAX_CHARS],
            'threads' => $threads->map(fn (AskThread $t) => [
                'id' => $t->id, 'title' => (string) $t->title, 'last_at' => $t->last_at?->toIso8601String(), 'about' => $about[(string) $t->id] ?? null,
            ])->values()->all(),
        ]);
    }

    /** `GET ask/threads/{id}` — أدوارُ خيطي، والجوابُ المحفوظُ **مُعادُ التحقّق** (`hidden` حين سقطت مصادرُه) */
    public function show(Request $r, string $id): Response
    {
        if ($deny = $this->gate($r)) return $deny;
        $t = $this->thread($r, $id);
        if ($t instanceof Response) return $t;
        if ($t === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');

        return $this->ok([
            'id' => $t->id,
            'title' => (string) $t->title,
            'about' => AskSubject::ofThread($t)?->card($r->user()),
            'file' => AskFile::ofThread($t)?->card(),
            'turns' => array_map(fn ($x) => [
                'question' => $x['question'], 'answer' => $x['answer'], 'ok' => $x['ok'],
                'hidden' => $x['hidden'], 'hidden_note' => $x['hidden_note'], 'failure' => $x['failure'],
                'at' => $x['at']?->toIso8601String(), 'figures' => array_map(self::figure(...), $x['figures']),
            ], AskMemory::turns($r->user(), $t)),
        ]);
    }

    /** `DELETE ask/threads/{id}` — محوُ خيطي */
    public function destroy(Request $r, string $id): Response
    {
        if ($deny = $this->gate($r)) return $deny;
        $t = $this->thread($r, $id);
        if ($t instanceof Response) return $t;
        if ($t === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');

        return $this->ok(['deleted' => AskMemory::forget($r->user(), $t->id)]);
    }

    /** `DELETE ask/threads` — محوُ كلِّ خيوطي */
    public function destroyAll(Request $r): Response
    {
        if ($deny = $this->gate($r)) return $deny;

        return $this->ok(['deleted' => AskMemory::forget($r->user())]);
    }
}
