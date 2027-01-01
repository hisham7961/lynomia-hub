<?php

namespace App\Support\Ai\Gateway;

use Illuminate\Support\Facades\Http;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Routing\AiRouting;
use App\Support\Platform\Redactor;

/**
 * **طبقةُ نقلِ التوليدِ الواحدة** — `POST /v1/chat/completions`. (المرحلة ٣ · جاهزيّةُ الإنتاج)
 *
 * **ولا اسمَ مزوّدٍ في هذا الملفِّ ولا في الطلبِ الذي يبنيه.** العقدُ الذي
 * تنفّذه هذه الطبقةُ عقدُ **البوّابةِ** لا عقدُ مزوّدٍ بعينِه: اسمُ
 * النموذجِ سلسلةٌ سجّلها المالكُ في البوّابة، والبوّابةُ وحدَها تعرف من
 * وراءَه. وثمرةُ ذلك أنّ مزوّداً يُضاف غداً يعمل **بلا سطرٍ يُكتَب هنا**.
 *
 * ── **ولمَ طبقةٌ ثانيةٌ و`AiProbes::generate()` قائمة؟** ──
 *
 * الفاحصُ يُثبِت **أنّ النموذجَ يُنتج**: مُحفِّزٌ ثابتٌ من الشيفرةِ وستّةَ عشرَ
 * رمزاً وردٌّ لا يُقرَأ منه إلّا طولُه. وهذه الطبقةُ **تُجري محادثةً**: أدواتٌ
 * وتسلسلُ رسائلَ ومعرّفاتُ نداءٍ وسببُ انتهاءٍ يُقرَأ ويُبنى عليه. فدمجُهما
 * كان سيحشو مسارَ الفحصِ الرخيصِ بتحليلٍ لا يحتاجه، **ويجعل سقفَ الستّةَ عشرَ
 * رمزاً — وهو حارسُ كلفةِ الفحص — يحكم المحادثةَ فيبتر كلَّ جواب**.
 *
 * ── **ثلاثةُ حرّاسٍ يمرّ بها كلُّ نداء** ──
 *
 *  ① **حارسُ الصادرِ الخماسيُّ** `AiGateway::outboundGate()` ثمّ تثبيتُ
 *     العنوانِ **وبلا اتّباعِ أيِّ تحويل** — فردُّ `302` لا يقود الطلبَ إلى
 *     هدفٍ لم يُفحَص.
 *
 *  ② **سقفُ المخرَجِ يُفرَض هنا ولا يُستقبَل.** الحمولةُ تُبنى في مكانٍ أعلى،
 *     **والسقفُ يُعاد فرضُه بعد الدمج**: فلا حمولةٌ تمرّ سقفاً أعلى ممّا أقرّته
 *     السياسة، ولو كان مصدرُها خطأً في شيفرتِنا.
 *
 *  ③ **`stream` مُطفأٌ قسراً.** البثُّ يبني طلبَ الأداةِ من `delta` بفهارسَ
 *     متتابعة — سطحُ تحليلٍ إضافيٌّ في مسارٍ **مدخلُه غيرُ موثوق** — ولا يشتري
 *     شيئاً: الجوابُ يُعرَض دفعةً واحدةً بعد المصادقةِ على مراجعِه.
 *
 * ── **والتصنيفُ من العقدِ المقروءِ لا من الرمزِ وحدَه** ──
 *
 * قُرئ عقدُ الإصدارِ المثبَّتِ حرفاً (`docs/ai-hub/24-litellm-chat-contract.md`)
 * فكشف مصيدتين لا يراهما من بنى على «الواجهةِ القياسيّةِ المتوافقة» بلا قراءة:
 *
 *  · **تجاوزُ نافذةِ السياقِ يعود `400`** — `ContextWindowExceededError` يرث
 *    `BadRequestError` (`exceptions.py:504`). فالرمزُ وحدَه يقول «طلبٌ فاسد»
 *    عن سؤالٍ كلُّ عيبِه أنّه احتاج سياقاً أوسع.
 *
 *  · **`429` ليست دائماً حدَّ معدّل** — `_types.py:3855` يفرض الرمزَ نفسَه على
 *    «‏`No healthy deployment available`»، أي على **انقطاعِ خدمةٍ**. ولو
 *    صُنِّف حدَّ معدّلٍ لقيل للمستخدمِ «انتظر قليلاً» عن عطلٍ لا يُصلحه
 *    الانتظار — **وهو بعينِه العيبُ الذي تفصله `AskFailures` أصلاً**.
 */
final class AiChat
{
    public const PATH = '/v1/chat/completions';

    /** مسارُ التضمين في البوّابة (العقدُ القياسيّ نفسُه) — للعقل الثاني (`App\Support\Ai\Brain`) */
    public const EMBED_PATH = '/v1/embeddings';
    public const SOUND_PATH = '/v1/audio/transcriptions';

    /** ترويسةُ معرّفِ النداء: ما نرسله فيها يُكتب في سجلِّ إنفاق البوّابة، وتعيده في الردّ */
    public const CALL_ID = 'x-litellm-call-id';

    /** الشكلُ الموحَّدُ للردّ — لا شكلَ يُخترَع في مُستدعٍ */
    public const SHAPE = ['ok', 'status', 'failure', 'cause', 'data',
                          'error', 'retry_after', 'usage', 'ms', 'sent', 'call_id'];

    /** ما يُحتفَظ به من متنِ الخطأِ — بعد الطمسِ وللتصنيفِ لا للعرض */
    public const MAX_ERROR_CHARS = 300;

    /** **علاماتُ المتنِ** — من `exceptions.py` و`_types.py` حرفاً */
    public const MARK_CONTEXT   = ['contextwindowexceeded', 'context window', 'maximum context'];
    public const MARK_NO_DEPLOY = ['no healthy deployment', 'no deployments available'];
    public const MARK_TIMEOUT   = ['litellm.timeout'];
    public const MARK_POLICY    = ['contentpolicyviolation'];

    /**
     * **دلالاتُ نفادِ الرصيد** — نصُّ المزوّدِ الأصليُّ كما يصل.
     *
     * والدليلُ أنّه يصل: `exception_mapping_utils.py` يبني الرسالةَ
     * `"RateLimitError: {provider} - {message}"` — **فالمتنُ الأصليُّ ينجو
     * حرفيّاً**. والدلالاتُ عامّةٌ على المال لا على مزوّدٍ بعينِه.
     */
    public const MARK_CREDITS = ['no credits', 'credit balance', 'insufficient_quota',
                                 'insufficient credit', 'exceeded your current quota',
                                 'billing', 'add credits', 'payment required'];

    /** بادئةُ كلِّ استثناءٍ تولّده LiteLLM — ودلالتُها أنّ العطلَ **خلفَ** البوّابة */
    public const MARK_BEYOND_GATEWAY = 'litellm.';

    /**
     * **نداءٌ واحدٌ غيرُ مُبثوث** — ويعود بشكلٍ واحدٍ نجح أم أخفق.
     *
     * ── **و`sent` تقول: أغادر الطلبُ الخادمَ أصلاً؟** (تدقيقُ ما قبل المرحلة ٥) ──
     *
     * وهذه الطبقةُ **وحدَها** تعرف الجواب، فلا يُستنتَج في مُستدعٍ: رفضانِ
     * يقعان **قبل فتحِ أيِّ مقبس** — بوّابةٌ غيرُ جاهزةٍ ووجهةٌ يرفضها حارسُ
     * الصادر — **لا يبلغان أحداً ولا يكلّفان فلساً**، فحاملُهما `sent = false`
     * ويُفرَج عن حجزِ ميزانيّتِه ولا يُحسَب على حصّة.
     *
     * **وما عداهما `true`**، ومنه انقطاعُ النقلِ قصداً: مهلةٌ انقضت تعني أنّ
     * الطلبَ ربّما وصل وعُولج، **فالإفراجُ عنه يكذب**. و`cause = bad_request`
     * لا تكفي للتفريق — فردُّ ٤٠٠ من البوّابةِ سببُه `bad_request` أيضاً وقد
     * وقع وأُنفق.
     *
     * @param  array  $body              حمولةُ الطلبِ كما بُنيت أعلى
     * @param  int    $maxOutputTokens   **السقفُ المُقرّ** — يُفرَض هنا لا يُقترَح
     * @param  ?string  $callId          معرّفُ النداء كما يُكتب في سجلِّ إنفاق البوّابة (C-006)
     * @param  ?float   $within          ما بقي من مهلة الطلب بالثواني (C-017): يقصّ مهلةَ القراءة ولا يزيدها
     * @return array{ok:bool, status:?int, failure:?string, cause:?string, data:?array,
     *               error:?string, retry_after:?int, usage:array, ms:int, sent:bool, call_id:?string}
     */
    public static function complete(array $body, int $maxOutputTokens, ?string $callId = null, ?float $within = null): array
    {
        $t0 = microtime(true);

        if (! AiGateway::enabled()) {
            return self::fail(AskFailures::UNAVAILABLE, 'bad_request', null,
                AiGateway::whyNotReady() ?? 'بوّابةُ النماذجِ غيرُ جاهزة', $t0, false);
        }

        $url  = AiGateway::url(self::PATH);
        $gate = AiGateway::outboundGate($url);
        if (! ($gate['ok'] ?? false)) {
            return self::fail(AskFailures::GATEWAY_FAILURE, 'bad_request', null,
                (string) ($gate['why'] ?? 'وجهةٌ مرفوضة'), $t0, false);
        }

        // ② السقفُ يُعاد فرضُه بعد الدمج · ③ البثُّ مُطفأٌ قسراً
        $payload = $body;
        $payload['max_tokens'] = max(1, min((int) ($payload['max_tokens'] ?? $maxOutputTokens),
            max(1, $maxOutputTokens)));
        $payload['stream'] = false;

        return self::post($url, $gate, $payload, $t0, $callId, $within);
    }

    /**
     * **تضمينُ نصوص** — البابُ نفسُه (بوّابةٌ مفعّلة · حارسُ الخروج · المهلات · الطمس · التصنيف)
     * على مسار التضمين. لا يُنادى إلّا من `GovernedCompletion::embed` (الحوكمةُ والسجلّ هناك).
     *
     * @param  array{model: string, input: list<string>}  $body
     */
    public static function embed(array $body, ?string $callId = null, ?float $within = null): array
    {
        $t0 = microtime(true);

        if (! AiGateway::enabled()) {
            return self::fail(AskFailures::UNAVAILABLE, 'bad_request', null,
                AiGateway::whyNotReady() ?? 'بوّابةُ النماذجِ غيرُ جاهزة', $t0, false);
        }

        $url  = AiGateway::url(self::EMBED_PATH);
        $gate = AiGateway::outboundGate($url);
        if (! ($gate['ok'] ?? false)) {
            return self::fail(AskFailures::GATEWAY_FAILURE, 'bad_request', null,
                (string) ($gate['why'] ?? 'وجهةٌ مرفوضة'), $t0, false);
        }

        return self::post($url, $gate, ['model' => (string) $body['model'], 'input' => array_values((array) $body['input'])], $t0, $callId, $within);
    }

    /**
     * تسجيلٌ إلى نصّ (`POST /v1/audio/transcriptions`)، بالبوّابة والتصنيف أنفسِهما. والصوتُ من الذاكرة، ولا يُكتب على القرص.
     *
     * @param  array{model: string, sound: string, name: string, language: string}  $body
     */
    public static function transcribe(#[\SensitiveParameter] array $body, ?string $callId = null, ?float $within = null): array
    {
        $t0 = microtime(true);

        if (! AiGateway::enabled()) {
            return self::fail(AskFailures::UNAVAILABLE, 'bad_request', null, AiGateway::whyNotReady() ?? 'بوّابةُ النماذجِ غيرُ جاهزة', $t0, false);
        }

        $url  = AiGateway::url(self::SOUND_PATH);
        $gate = AiGateway::outboundGate($url);
        if (! ($gate['ok'] ?? false)) {
            return self::fail(AskFailures::GATEWAY_FAILURE, 'bad_request', null, (string) ($gate['why'] ?? 'وجهةٌ مرفوضة'), $t0, false);
        }

        $sound = (string) $body['sound'];
        if ($sound === '') return self::fail(AskFailures::FILE_UNREADABLE, 'bad_request', null, 'لا تسجيل', $t0, false);

        // `verbose_json` يعيد طولَ ما سُمع، وبه تُسوّى الكلفةُ إن لم تُبلَّغ
        $res = self::post($url, $gate, ['model' => $body['model'], 'language' => $body['language'], 'response_format' => 'verbose_json'],
            $t0, $callId, $within, ['bytes' => $sound, 'name' => $body['name']]);
        $long = $res['data']['duration'] ?? $res['data']['usage']['seconds'] ?? null;
        if ($res['ok'] && is_numeric($long) && $long > 0) $res['usage']['seconds'] = (float) $long;

        return $res;
    }

    /**
     * نصٌّ فوق ٢ ميغابايت تكتبه المكتبةُ في ملفٍّ مؤقّتٍ على القرص (`php://temp`)، ويبقى إن ماتت العمليّة. وهذا لا يغادر الذاكرة.
     *
     * @return resource
     */
    private static function inMemory(#[\SensitiveParameter] string $bytes)
    {
        $m = fopen('php://memory', 'w+b');
        if ($m === false) throw new \RuntimeException('no memory stream');
        fwrite($m, $bytes);
        rewind($m);

        return $m;
    }

    /** الإرسالُ وتصنيفُ الردّ — مشتركٌ بين المحادثة والتضمين والصوت @param ?array{bytes: string, name: string} $file */
    private static function post(string $url, array $gate, array $payload, float $t0, ?string $callId, ?float $within, ?array $file = null): array
    {
        $to = AiGateway::timeouts();
        if ($within !== null) $to['read'] = min($to['read'], max(1, (int) floor($within)));   // بقيّةُ مهلة الطلب

        try {
            $res = Http::withOptions(AiGateway::requestOptions($gate['ip'], $url))
                ->connectTimeout($to['connect'])
                ->timeout($to['read'])
                ->withHeaders([
                    'User-Agent'    => 'LynomiaHub-Ask/1.0',
                    'Authorization' => 'Bearer ' . AiGateway::key(),
                    'Accept'        => 'application/json',
                ] + ($callId === null ? [] : [self::CALL_ID => $callId]))
                ->when($file !== null, fn ($q) => $q->attach('file', self::inMemory($file['bytes']), $file['name']))
                ->post($url, $payload);
        } catch (\Throwable $e) {
            /*
             * **انقطاعُ النقلِ ليس صنفاً واحداً.** مهلةٌ انقضت تعني أنّ الطلبَ
             * ربّما وصل وعُولج — فإعادتُه تُنفق مرّةً ثانية. ووصلةٌ مرفوضةٌ
             * تعني أنّ شيئاً لم يُنفَق. والرسالةُ تُطمَس قبل أن تُقرَأ: متنُ
             * استثناءِ نقلٍ قد يحمل عنواناً أو ترويسة.
             */
            $why = Redactor::text($e->getMessage());

            // والسببُ `transient` في الحالتين: كلاهما عطلٌ عابرٌ يحتمل الإعادةَ
            // بقرارِ `AiRouting`، والفرقُ في **ما يُقال للمستخدمِ** لا في التوجيه
            return self::fail(
                self::looksTimeout($why) ? AskFailures::TIMEOUT : AskFailures::GATEWAY_FAILURE,
                'transient', null, mb_substr($why, 0, self::MAX_ERROR_CHARS), $t0, ! self::neverConnected($why));
        }

        $status = $res->status();
        $ms     = (int) round((microtime(true) - $t0) * 1000);
        $callId = $res->header(self::CALL_ID) ?: $callId;

        if ($status >= 200 && $status < 300) {
            $json = is_array($res->json()) ? $res->json() : [];

            return [
                'ok'          => true,
                'status'      => $status,
                'failure'     => null,
                'cause'       => null,
                'data'        => $json,
                'error'       => null,
                'retry_after' => null,
                'usage'       => self::usage($json, $res->header('x-litellm-response-cost')),
                'ms'          => $ms,
                'sent'        => true,
                'call_id'     => $callId,
            ];
        }

        // **المتنُ يُطمَس ثمّ يُقصّ قبل أن يُقرَأ** — لا لأنّه يُعرَض، بل لأنّه
        // يُسجَّل في الأثرِ ويُصنَّف، وكلاهما بابٌ لتسريبٍ لو مرّ خاماً
        $raw   = Redactor::text((string) $res->body());
        $clip  = mb_substr($raw, 0, self::MAX_ERROR_CHARS);
        $after = $res->header('retry-after');

        return [
            'ok'          => false,
            'status'      => $status,
            'failure'     => self::classify($status, $raw),
            'cause'       => AiRouting::classify(['code' => $status, 'body' => $raw]),
            'data'        => null,
            'error'       => 'HTTP ' . $status . ($clip === '' ? '' : ' · ' . $clip),
            'retry_after' => is_numeric($after) ? max(1, (int) $after) : null,
            'usage'       => [],
            'ms'          => $ms,
            'sent'        => true,
            'call_id'     => $callId,
        ];
    }

    /**
     * **من (الرمزِ · المتنِ) إلى تصنيفِ الإخفاق** — والقاعدةُ واحدةٌ مقروءةٌ
     * من العقد، والاستثناءاتُ فوقَها معدودةٌ ومُبرَّرة.
     *
     * **القاعدة:** متنٌ يحمل بادئةَ `litellm.` معناه أنّ العطلَ وقع **خلفَ**
     * البوّابةِ — عند المزوّدِ أو النموذج — فهو `PROVIDER_FAILURE`. وما لا
     * يحملها ردَّته البوّابةُ من عندِها فهو `GATEWAY_FAILURE`. وهذا يفرّق
     * **مفتاحَ إدارةٍ مرفوضاً عندنا** من **اعتمادِ مزوّدٍ مرفوضٍ عنده**، وكلاهما
     * يعود `401`.
     *
     * والافتراضُ عند الشكِّ `GATEWAY_FAILURE`: أقربُ إلى «عطلٌ في خدمةٍ»،
     * **ولا يُلمِّح البتّةَ إلى صلاحيّةٍ ناقصة**.
     */
    public static function classify(int $status, string $body): string
    {
        $b = mb_strtolower($body);

        // ① المهلةُ أوّلاً — رمزُها ٤٠٨ وقد تصل بمتنِها على رمزٍ آخر
        if ($status === 408 || self::has($b, self::MARK_TIMEOUT)) return AskFailures::TIMEOUT;

        // ⓪ **الدفعُ المطلوبُ رمزٌ صريحٌ للمال** — ولا لبسَ فيه
        if ($status === 402) return AskFailures::PROVIDER_CREDITS;

        /*
         * ② **‏٤٢٩ ثلاثةُ معانٍ لا معنىً واحد** — ويفرّقها المتنُ لا الرمز:
         *
         *  · «لا نشرَ صالحاً» ⇒ انقطاعُ خدمةٍ خلفَ البوّابة.
         *  · «لا رصيدَ / فوترة» ⇒ **مالٌ نفد، ولا ينقضي بانتظار**.
         *  · وما عداهما ⇒ حدُّ معدّلٍ حقيقيٌّ ينقضي بمهلتِه.
         *
         * **والترتيبُ مقصود:** «لا نشرَ صالحاً» أوّلاً لأنّها جملةُ البوّابةِ
         * نفسِها ولا تحمل مالاً، ثمّ الرصيدُ، ثمّ الافتراضُ الأوسع.
         */
        if ($status === 429) {
            if (self::has($b, self::MARK_NO_DEPLOY))  return AskFailures::PROVIDER_FAILURE;
            if (self::has($b, self::MARK_CREDITS))    return AskFailures::PROVIDER_CREDITS;

            return AskFailures::RATE_LIMITED;
        }

        // ③ تجاوزُ السياقِ يصل ٤٠٠ — فالمتنُ هو ما يفرّقه عن طلبٍ فاسدِ الشكل
        if ($status === 400 && self::has($b, self::MARK_CONTEXT)) return AskFailures::CONTEXT_LIMIT;

        // ④ حجبُ المحتوى نتيجةٌ لا عطل — ولا يُقال للمستخدمِ «ردٌّ غيرُ مفهوم»
        if (self::has($b, self::MARK_POLICY)) return AskFailures::CONTENT_FILTERED;

        return str_contains($b, self::MARK_BEYOND_GATEWAY)
            ? AskFailures::PROVIDER_FAILURE
            : AskFailures::GATEWAY_FAILURE;
    }

    /**
     * **ما يُقرأ من الاستهلاك** — ثلاثةُ أعدادٍ واسمُ نموذجٍ وكلفةٌ من الترويسة.
     *
     * والكلفةُ تعود **مع الردِّ نفسِه** في `x-litellm-response-cost`
     * (`common_request_processing.py:1621`) فلا تُقرَأ من جدولِ إنفاقٍ منفصلٍ
     * قد يتأخّر أو يُصدَّق خطأً.
     *
     * **ولا مفتاحَ يُفترَض وجودُه**: البوّابةُ تُسلسِل بـ`exclude_unset=True`،
     * فالحقلُ غيرُ المضبوطِ **يغيب من JSON** ولا يصل `null`.
     */
    public static function usage(array $json, mixed $costHeader = null): array
    {
        $u    = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $cost = is_numeric($costHeader) ? (float) $costHeader
            : (is_numeric($u['cost'] ?? null) ? (float) $u['cost'] : null);

        $out = [
            'model'      => is_string($json['model'] ?? null) ? $json['model'] : null,
            'prompt'     => isset($u['prompt_tokens']) ? (int) $u['prompt_tokens'] : null,
            'completion' => isset($u['completion_tokens']) ? (int) $u['completion_tokens'] : null,
            'tokens'     => isset($u['total_tokens']) ? (int) $u['total_tokens'] : null,
            /*
             * **ورموزُ التفكيرِ تُقرأ ولا تُبتلَع** — العقدُ المقيسُ يضعها في
             * `usage.completion_tokens_details.reasoning_tokens`. وهي **رموزُ
             * مخرَجٍ تُدفَع** ولا يراها المستخدمُ نصّاً، فإغفالُها يجعل طلباً
             * أنفق ألفاً يبدو وكأنّه أنفق عشرة.
             */
            'reasoning'  => isset($u['completion_tokens_details']['reasoning_tokens'])
                ? (int) $u['completion_tokens_details']['reasoning_tokens'] : null,
        ];
        if ($cost !== null) $out['cost'] = $cost;

        return array_filter($out, static fn ($v) => $v !== null);
    }

    /**
     * **أفكّر النموذجُ في هذا الردّ؟ — تعريفٌ واحدٌ للمنصّةِ كلِّها.**
     *
     * ── **ولمَ دليلان لا واحد؟** ──
     *
     * العقدُ المقيسُ يجعل `reasoning_content` **حقلاً اختياريّاً يُحذَف حين
     * لا يُستعمَل**، وأكثرُ النماذجِ التفكيريّةِ **لا تُعيد متنَ تفكيرِها
     * أصلاً**: تُبلِغ عددَ رموزِه في `usage.completion_tokens_details` وتُخفي
     * ما فكّرت فيه. فمن يقرأ المتنَ وحدَه يرى نموذجاً أنفق سقفَه كلَّه
     * تفكيراً **ويظنّه لم يفكّر**.
     *
     * **وكان التعريفُ مزدوجاً في المستودع**: `AiProbes::verdict` تقرأ
     * الدليلين، و`LiteLlmAskGenerator::read` تقرأ المتنَ وحدَه — فالفاحصُ
     * أدقُّ من مسارِ الإنتاج (قبولُ الإنتاج `92dbd557`). فصار التعريفُ هنا،
     * في الطبقةِ التي تقرأ العقدَ أصلاً، ويقرؤه الاثنان.
     */
    public static function reasoned(array $json): bool
    {
        $choice  = (array) ((($json['choices'] ?? [])[0] ?? []) ?: []);
        $message = (array) (($choice['message'] ?? []) ?: []);

        if (is_string($message['reasoning_content'] ?? null)
            && trim($message['reasoning_content']) !== '') {
            return true;
        }

        return self::reasoningTokens($json) > 0;
    }

    /** **عددُ رموزِ التفكيرِ كما أبلغه العقد** — صفرٌ حين لا يُبلَّغ */
    public static function reasoningTokens(array $json): int
    {
        $u = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $n = $u['completion_tokens_details']['reasoning_tokens'] ?? null;

        return is_numeric($n) ? max(0, (int) $n) : 0;
    }

    /**
     * **شكلُ الردِّ للتشخيصِ — أرقامٌ وتصنيفٌ لا محتوى.**
     *
     * وهذه هي البياناتُ التي احتجناها في ثلاثِ محاولاتِ قبولٍ مدفوعةٍ ولم
     * نجدها، فخُمِّن السببُ بدل أن يُقرأ. **ولا نصَّ فيها ولا وسائطَ أداة**:
     * سببُ انتهاءٍ، وعددُ نداءاتِ أدوات، واسمُ أوّلِها من مفرداتٍ مغلقة.
     *
     * @return array{finish: ?string, calls: int, tool: ?string, reasoning: int}
     */
    public static function shape(array $json): array
    {
        $choice  = (array) ((($json['choices'] ?? [])[0] ?? []) ?: []);
        $message = (array) (($choice['message'] ?? []) ?: []);
        $calls   = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        $name    = (string) ((($calls[0] ?? [])['function'] ?? [])['name'] ?? '');

        return [
            'finish'    => is_string($choice['finish_reason'] ?? null)
                ? $choice['finish_reason'] : null,
            'calls'     => count($calls),
            // **الاسمُ من مفرداتٍ مغلقةٍ فقط** — وما ليس منها لا يُسجَّل
            'tool'      => in_array($name, AskTools::names(), true) ? $name : null,
            'reasoning' => self::reasoningTokens($json),
        ];
    }

    // ── الداخل ────────────────────────────────────────────────────────

    private static function has(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) return true;
        }

        return false;
    }

    /**
     * لم يُفتَح اتّصالٌ أصلاً (اسمٌ لا يُحلّ، أو اتّصالٌ مرفوض، أو مهلةُ الوصلِ نفسِها) — لم يغادرنا شيء، فلا كلفة.
     * ومهلةُ الجواب رسالتُها «Operation timed out»: أُرسل الطلبُ وقد يكون عُولج.
     */
    private static function neverConnected(string $why): bool
    {
        return preg_match('/cURL error (?:[5-7]\b|28: (?:Resolving|Connection|Failed to connect)\b)/', $why) === 1;
    }

    private static function looksTimeout(string $why): bool
    {
        $w = mb_strtolower($why);

        return str_contains($w, 'timed out') || str_contains($w, 'timeout');
    }

    /**
     * @param  bool  $sent  **أغادر الطلبُ الخادمَ؟** — والافتراضُ `true` هو
     *   الجانبُ المُحافظ: ما قد يكون وصل يُحاسَب، وما ثبت أنّه لم يُرسَل وحدَه
     *   يُفرَج عنه.
     */
    private static function fail(string $failure, string $cause, ?int $status,
                                 string $error, float $t0, bool $sent = true): array
    {
        return [
            'ok'          => false,
            'status'      => $status,
            'failure'     => $failure,
            'cause'       => $cause,
            'data'        => null,
            'error'       => $error,
            'retry_after' => null,
            'usage'       => [],
            'ms'          => (int) round((microtime(true) - $t0) * 1000),
            'sent'        => $sent,
            'call_id'     => null,
        ];
    }
}
