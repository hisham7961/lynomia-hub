<?php

namespace App\Support\Ai\Voice;

use App\Models\AiBudgetPeriod;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Workforce\Money;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\UploadedFile;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Voice/Recordings.php
 *
 * سؤالٌ يُقال فيصير نصّاً في مربّع السؤال (C-027). ثلاثٌ لا تتغيّر:
 *  · التسجيلُ يُقرأ إلى الذاكرة ويُمحى من القرص **قبل** أن يخرج النداء: عمليّةٌ تُقتل في وسطه لا تترك ملفّاً. وما مات طلبُه قبل
 *    ذلك يمحوه `VoiceLeftovers`. ولا يُكتب اسمُه ولا نصُّه في سجلّ.
 *  · الكلماتُ تعود إلى من قالها ليقرأها، ولا يُسأل بها شيءٌ من نفسها.
 *  · لا يُرسَل قبل أن يُقرأ طولُه من الملف نفسِه، ويُحجز له ثمنُ أطولِ سؤال، أو أطولِ ما يمكن أن يتّسع له حجمُه إن كان أطول.
 */
final class VoiceQuestion
{
    /** رايتُه وحدَها: من يسأل كتابةً لا يسأل صوتاً حتى تُمنح له */
    public const FLAG = 'askVoice';

    public const FEATURE = 'ask.voice';

    public const PROFILE = 'transcribe';

    public const THROTTLE = '6,1,ask-voice';

    public const MAX_SECONDS = 120;

    /** دقيقتان بلا ضغطٍ من ميكروفون واحد */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** دونها ميكروفونٌ لم يُؤذن له */
    private const LEAST_BYTES = 256;

    public const TYPES = ['webm', 'ogg', 'oga', 'opus', 'mp4', 'm4a', 'wav'];

    /** محفظةُ الشهر: عدّادٌ واحدٌ للصوت كلِّه */
    private const PURSE = '5f0c3a52-7c1e-4b7f-9b1c-a5c027000001';

    // رموزُ الردّ، والجوالُ يفرّع عليها
    public const NOT_AVAILABLE = 'VOICE_NOT_AVAILABLE';
    public const NO_SOUND = 'VOICE_NO_SOUND';
    public const TOO_LONG = 'VOICE_TOO_LONG';
    public const TOO_BIG = 'VOICE_TOO_BIG';
    public const KIND = 'VOICE_KIND';
    public const NOT_ARRIVED = 'VOICE_NOT_ARRIVED';

    private const SAID = [
        self::NO_SOUND => 'لم يُسمع كلامٌ في التسجيل. تأكد أن الميكروفون مسموح، وتكلّم بعد أن يبدأ العدّاد.',
        self::TOO_LONG => 'السؤال المنطوق دقيقتان على الأكثر، فلم يُرسل التسجيل. قله أقصر أو اكتبه.',
        self::TOO_BIG => 'التسجيل أكبر من الحد، فلم يُرسل. قل سؤالاً أقصر أو اكتبه.',
        self::KIND => 'لم يُقرأ هذا التسجيل: يُقبل WebM وOgg وM4A وWAV. لم يُرسل إلى أحد.',
        self::NOT_ARRIVED => 'لم يصل التسجيل كاملاً. سجّله مرة أخرى.',
    ];

    public const LABELS = ['recording' => 'التسجيل', 'seconds' => 'طول التسجيل', 'language' => 'اللغة'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        // لا قاعدةَ `file`: تسجيلٌ قطعه الخادمُ لحجمه يصل برمزِه لا «فشل الرفع»
        return ['recording' => ['required', function (string $name, mixed $file, \Closure $fail) {
            if (! $file instanceof UploadedFile) $fail('أرسل التسجيل نفسه في الحقل recording (multipart/form-data).');
        }], 'seconds' => ['nullable', 'numeric', 'min:0'], 'language' => ['nullable', 'in:ar,en']];
    }

    public static function may(?User $u): bool
    {
        return $u !== null && AskPolicy::canAsk($u) && (hub_is_owner($u) || hub_flag($u, self::FLAG));
    }

    /** أيُعرض الزرّ؟ */
    public static function ready(?User $u): bool
    {
        return self::may($u) && self::whyNot($u) === null;
    }

    /** أمُفعَّلٌ لشركةٍ له؟ وما دام مُطفأً لا يُقال عنه شيء */
    public static function enabledFor(User $u): bool
    {
        $own = hub_company_ids($u);

        return CompanyFeatures::onlyEnabled(self::FEATURE, $own === null ? null : array_values(array_map('strval', $own))) !== [];
    }

    /** ما ينقصه ليعمل، أو `null`. والصلاحيةُ تُسأل قبله (`may`) */
    public static function whyNot(User $u): ?string
    {
        if (! self::enabledFor($u)) return 'السؤال بالصوت غير مفعّل لشركتك.';
        if (self::budget() <= 0) return 'لم تُكتب للسؤال بالصوت ميزانيةُ شهر. تُكتب من الإعدادات.';
        // تسجيلٌ لا تُخفى فيه أسماء: من طلب إخفاءها لا يُرسل صوتُه من باب آخر
        if (Minimiser::level() !== Minimiser::OFF) return 'إخفاء الأسماء قبل الإرسال مفعّل، والاسم في التسجيل لا يُخفى. اكتب سؤالك.';
        if (! AiGateway::enabled() || ! AiGateway::probePassed()) return (string) (AiGateway::whyNotReady() ?? 'بوابة النماذج غير جاهزة');
        $p = self::profile();
        $chain = $p === null ? collect() : AiProfiles::chain($p, AiPurposes::TRANSCRIBE);
        if ($chain->isEmpty()) return 'لم يُختر نموذجٌ يحوّل الصوت إلى نص. يُربط بغرض «تحويل الصوت» في مركز الذكاء.';
        if (! OutboundPolicy::carried($chain, Classification::RESTRICTED)) return 'لا مزوّد في غرض «تحويل الصوت» يُسمح له بما درجته «مقيد»، والتسجيل لا يُعرف ما فيه قبل إرساله.';
        if ($chain->every(fn (AiModel $m) => AiCost::perSecond((array) $m->pricing) === null)) return 'سعر الثانية غير معروف للنموذج المختار، وما لا يُعرف سعره لا يُرسل تحت ميزانية.';

        return null;
    }

    /** سقفُ الشهر بالميكرو. الفارغُ وما لا يُقرأ صفر، أي مُطفأ */
    public static function budget(): int
    {
        $v = trim((string) setting('ask.voice_monthly', '0'));
        if (preg_match('/^\d{1,6}(\.\d{1,6})?$/', $v) !== 1) return 0;

        return BigDecimal::of($v)->multipliedBy(AiCost::SCALE)->toScale(0, RoundingMode::DOWN)->toInt();
    }

    public static function maxKb(): int
    {
        return min(intdiv(self::MAX_BYTES, 1024), (int) hub_upload_cap()['kb']);
    }

    /** ما يقرؤه التطبيقُ قبل أن يعرض الزرّ @return array{available: bool, why: ?string, max_seconds: int, max_kb: int, types: list<string>} */
    public static function card(User $u): array
    {
        $why = self::may($u) ? self::whyNot($u) : 'السؤال بالصوت يحتاج صلاحيته.';

        return ['available' => $why === null, 'why' => $why, 'max_seconds' => self::MAX_SECONDS, 'max_kb' => self::maxKb(), 'types' => self::TYPES];
    }

    /**
     * التسجيلُ نصّاً، ثم لا تسجيل. يُنادى بعد `may`.
     *
     * @return array{ok: true, text: string, cut: bool}|array{ok: false, code: string, message: string}
     */
    public static function hear(UploadedFile $file, User $u, ?float $said = null, string $language = 'ar'): array
    {
        try {
            if (($why = self::whyNot($u)) !== null) return self::no(self::NOT_AVAILABLE, $why);
            [$bad, $sound, $most, $long] = self::take($file, $said);
            if ($bad !== null) return self::no($bad, self::SAID[$bad]);

            $gc = self::door($u);
            if ($gc instanceof GovernedCompletion) {
                // لا يُعرف ما في الصوت قبل أن يُسمع، فهو بأعلى درجة
                $res = $gc->carrying(Classification::RESTRICTED)->transcribe($sound, self::name($file), $most, $language, $long);
            } else {
                $res = ['ok' => false, 'code' => $gc];
            }
            if (! $res['ok']) return self::no((string) $res['code'], self::failure((string) $res['code'], $long, $most));

            $text = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', mb_scrub(hub_str($res['data']['text'] ?? ''))));
            if ($text === '') return self::no(self::NO_SOUND, self::SAID[self::NO_SOUND]);

            return ['ok' => true, 'text' => mb_substr($text, 0, AskPolicy::MAX_QUESTION_CHARS), 'cut' => mb_strlen($text) > AskPolicy::MAX_QUESTION_CHARS];
        } finally {
            self::discard($file);
        }
    }

    /** يُمحى الآن، ولا يُنتظر به آخرُ الطلب */
    public static function discard(mixed $file): void
    {
        $path = $file instanceof UploadedFile ? (string) $file->getPathname() : '';
        if ($path !== '' && is_file($path)) @unlink($path);
    }

    private static function profile(): ?AiProfile
    {
        return AiProfile::query()->where('key', self::PROFILE)->where('enabled', true)->first();
    }

    /** ما يُعرف قبل أن يُرسل شيءٌ أو يُحجز مال. والمقبولُ في الذاكرة وحدَها @return array{0: ?string, 1: string, 2: int, 3: float} والثالثُ ثواني ما يُحجز له، والرابعُ طولُه كما قسناه */
    private static function take(UploadedFile $file, ?float $said): array
    {
        if (($bad = self::refuses($file, $said)) !== null) return [$bad, '', 0, 0.0];
        $sound = (string) @file_get_contents((string) $file->getRealPath());
        self::discard($file);
        $long = SoundLength::in($sound);

        return [$long === null ? self::KIND : ($long > self::MAX_SECONDS ? self::TOO_LONG : null), $sound, max(self::MAX_SECONDS, (int) ceil(SoundLength::most($sound) ?? 0)), (float) $long];
    }

    private static function refuses(UploadedFile $file, ?float $said): ?string
    {
        if (! $file->isValid()) return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? self::TOO_BIG : self::NOT_ARRIVED;
        if ((int) $file->getSize() > self::maxKb() * 1024) return self::TOO_BIG;
        if ($said !== null && $said > self::MAX_SECONDS) return self::TOO_LONG;
        if ((int) $file->getSize() < self::LEAST_BYTES) return self::NO_SOUND;

        return in_array(self::kind($file), self::TYPES, true) ? null : self::KIND;
    }

    private static function kind(UploadedFile $file): string
    {
        return mb_strtolower($file->getClientOriginalExtension());
    }

    /** لا يغادرنا اسمُ الملف كما سمّاه صاحبُه */
    private static function name(UploadedFile $file): string
    {
        return 'question.' . self::kind($file);
    }

    private static function door(User $u): GovernedCompletion|string
    {
        $p = self::profile();
        if ($p === null) return AskFailures::UNAVAILABLE;
        $auth = GovernedCompletion::authorize($u, $p, AiPurposes::TRANSCRIBE);
        if (! $auth['ok']) return (string) $auth['code'];
        $gov = $auth['gov'];
        // يُحجز على سقف الشهر بالجملة الذرّية نفسِها، ومعه سقوفُ الذكاء كلُّها
        $gov['purses'] = [AiBudgets::purse(self::PURSE, BusinessDate::now()->format('Y-m'), 'ميزانية السؤال بالصوت لهذا الشهر', self::budget(), self::spent(), 'monthly')];

        return GovernedCompletion::open($p, $gov, ['feature' => AiPurposes::TRANSCRIBE, 'max_calls' => 2, 'max_output' => 1, 'may' => fn (): bool => self::may($u->fresh())]);
    }

    /** ما أُنفق في الشهر قبل أن يُفتح عدّادُه، وما جُهلت كلفتُه بتقديره */
    public static function spent(): int
    {
        if (! SchemaCache::hasTable('ai_usage_events')) return 0;

        return Money::counted(AiUsageEvent::query()->where('feature', AiPurposes::TRANSCRIBE)->where('created_at', '>=', Money::monthStart()));
    }

    private static function failure(string $code, float $long, int $most): string
    {
        return ($code === AskFailures::BUDGET_EXCEEDED ? self::tooDear($long, $most) : null) ?? AskFailures::message($code) . ' لم يُحفظ التسجيل. يمكنك كتابة سؤالك.';
    }

    /**
     * أميزانيةُ الصوت هي التي لا تسعه؟ تسجيلٌ أطولُ مما بقي غيرُ ميزانيةٍ بُلغت، فيُقال كم يسع. و`null` إن ردّه سقفٌ آخر.
     * ما يسعه بقدر طوله: ما يُحجز لتسجيلٍ يكبر مع طوله، وأقلُّه دقيقتان.
     */
    private static function tooDear(float $long, int $most): ?string
    {
        $p = self::profile();
        $price = $p === null ? null : AiCost::ofSeconds((array) AiProfiles::chain($p, AiPurposes::TRANSCRIBE)->values()->get(0)?->pricing, 3600);
        $row = AiBudgetPeriod::query()->where('budget_id', self::PURSE)->where('period_key', BusinessDate::now()->format('Y-m'))->orderBy('id')->first();
        if ($price === null || $price <= 0 || $row === null) return null;
        $gone = $row->spent_micro + $row->reserved_micro;
        $fits = intdiv(max(0, self::budget() - $gone) * 3600, $price);   // ثواني ما يُحجز
        if ($fits >= $most) return null;
        $end = ' لم يُرسل التسجيل. يمكنك كتابة سؤالك.';
        if ($fits < self::MAX_SECONDS) return ($gone > 0 ? 'بلغ السؤال بالصوت ميزانيته لهذا الشهر.' : 'ميزانية السؤال بالصوت لهذا الشهر أقلُّ من ثمن سؤالٍ واحد.') . $end;
        $seconds = max(1, (int) floor($long * $fits / $most));

        return ($gone > 0 ? 'تسجيلك أطول مما بقي من ميزانية الصوت لهذا الشهر.' : 'تسجيلك أطول مما تسمح به ميزانية الصوت لهذا الشهر.') . ' يسع مثلُه نحو ' . Counted::of($seconds, 'second') . '.' . $end;
    }

    /** @return array{ok: false, code: string, message: string} */
    private static function no(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
