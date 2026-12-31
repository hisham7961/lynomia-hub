<?php

namespace App\Support\Connect\Hooks;

use App\Casts\Moment;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Messages;
use App\Support\Connect\Runs\MayRead;
use App\Support\Fabric\Intake\Intake;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * **أين يطرق مزوّد**: وراء بابِ Hub القائم للرسائل الواردة ({@see \App\Http\Controllers\Web\InboundHookController}).
 *
 * من يقف خارجَه يعرف شيئاً واحداً: دخلت، أو لا شيءَ هنا. عنوانٌ غيرُ موجود، وآخرُ مغلق، وتوقيعٌ خاطئ، ورسالةٌ قديمة: جوابٌ
 * واحدٌ بعد عملٍ واحد. ولمن الرسالةُ يقوله العنوانُ لا الرسالة. وفي الداخل تُوضع في مكانها فقط، وما تعنيه يُعمل به بعدها
 * ({@see MessageWork}).
 *
 * الأصل: premier-dash bcbd06372 backend/app/{Domain/Connect/Hooks/Door,Http/Controllers/Api/V1/Hooks/KnockController}.php
 */
final readonly class Door
{
    /** أكبرُ رسالةٍ بالبايت. وما زاد يُردّ قبل أن يُنظر فيه */
    public const MOST_BYTES = 1_048_576;

    /** كم رسالةً في الدقيقة عند عنوانٍ واحد، وكم من خادمٍ واحدٍ عند العناوين كلِّها. وما زاد يعيده المزوّدُ بعد حين */
    public const OF_A_DOOR = 600;

    public const OF_AN_ADDRESS = 1_800;

    /** الكلامُ نفسُه برقمٍ آخرَ يُعمل به مرّةً في هذه المدّة */
    public const SAME_WORDS_SECONDS = 300;

    private const LETTERS = 32;

    /** نوعٌ لم يصفه أحدٌ ولا يصلح أن يُكتب */
    private const OTHER = 'other';

    public function __construct(private Manifests $manifests, private SaysWhetherToRead $switch) {}

    public static function newName(): string
    {
        return Str::random(self::LETTERS);
    }

    /** بهذه يُبحث عن العنوان. واسمُه نفسُه لا يُحفظ في مكان */
    public static function digest(#[SensitiveParameter] string $name): string
    {
        return hash('sha256', 'door:'.$name);
    }

    /** أيكون هذا اسمَ عنوانٍ من هنا؟ بشكله وحدَه، ولا يقول إنّه موجود */
    public static function isAName(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9]{'.self::LETTERS.'}$/D', $token) === 1;
    }

    /** بماذا يُجاب. الحجمُ والنوعُ يُقاسان أوّلاً، سواءٌ أكان العنوانُ موجوداً أم لا، ثمّ جوابٌ لما دخل وآخرُ لكلِّ ما سواه */
    public function answer(Request $r, #[SensitiveParameter] string $name): int
    {
        // ما يقوله عن حجمه يُسأل قبل المتن، والمتنُ يوزن في كلِّ حال
        if ((int) $r->headers->get('Content-Length', '0') > self::MOST_BYTES) return 413;
        $body = (string) $r->getContent();
        if (strlen($body) > self::MOST_BYTES) return 413;
        if (preg_match('/^application\/([a-z0-9.+-]+\+)?json(\s*;|$)/iD', trim((string) $r->headers->get('Content-Type'))) !== 1) return 415;

        return $this->knock($name, array_map(static fn (array $values): string => substr((string) ($values[0] ?? ''), 0, 4_096), $r->headers->all()), $body) ? 200 : 404;
    }

    /**
     * @param  array<string, string>  $headers  باسمها بحروفٍ صغيرة
     * @return bool هل دخلت، الآن أو من قبل
     */
    public function knock(#[SensitiveParameter] string $name, array $headers, string $body): bool
    {
        // نسخةٌ لم تُرحَّل قاعدتُها بعد
        $hook = SchemaCache::hasTable('connect_hooks') ? ConnectHook::firstWhere('door', self::digest($name)) : null;
        $source = $hook === null ? null : ConnectSource::query()->find($hook->connect_source_id);
        $sends = $hook === null || $source === null ? null : $this->whatItSends($hook, $source);
        if ($hook === null || $source === null || $sends === null) {
            Signature::judgeNothing($body);

            return false;
        }

        [$told, $secrets] = $sends;
        $now = CarbonImmutable::now();
        $judged = Signature::judge($told, $headers, $body, $secrets, $now);
        $said = $judged->why === null ? Told::read($body, $headers) : null;

        if ($said === null || $this->isOff($source)) {
            $this->turnedAway($hook, $judged->why ?? ($said === null ? ConnectHookRefusal::NOT_READABLE : ConnectHookRefusal::TURNED_OFF), $judged->offBy, $now);

            return false;
        }
        $this->putAway($hook, $source, $told, $said, $body, $judged->saidAt, $now);

        return true;
    }

    /**
     * ما يقوله الموصلُ عن رسائله وبمَ تُوقَّع، أو null حيث لا يُؤخذ هنا شيءٌ الآن.
     *
     * @return array{Messages, list<string>}|null
     */
    private function whatItSends(ConnectHook $hook, ConnectSource $source): ?array
    {
        if ($hook->state !== ConnectHook::OPEN || $source->state !== ConnectSource::GIVEN) return null;
        $account = ConnectAccount::query()->find($source->connect_account_id);
        if ($account === null || $account->isOver()) return null;

        try {
            $told = Messages::of($this->manifests->of($account), (array) $account->settings);
            $secrets = array_values(array_filter([$hook->sealed, $hook->before_until?->isFuture() === true ? $hook->sealed_before : null], is_string(...)));

            return $told === null || $secrets === [] ? null : [$told, $secrets];
        } catch (Refused|DecryptException) {
            // ومنه سرٌّ خُتم بمفتاحٍ لم يعد عند هذا التنصيب: لا يثبت شيئاً
            return null;
        }
    }

    /** القدرةُ مطفأةٌ للشركة أو لمن يملك الحساب: لا يُؤخذ شيء، ويُعدّ أنّها جاءت ({@see Silence}) */
    private function isOff(ConnectSource $source): bool
    {
        foreach (array_unique([(string) $source->company_id, (string) $source->held_by]) as $company) if ($this->switch->whyNot($company) === MayRead::OFF) return true;

        return false;
    }

    /** سطرٌ واحدٌ لكلِّ يومٍ وسبب، مهما تكرّر. ولا يُحفظ شيءٌ ممّا جاء */
    private function turnedAway(ConnectHook $hook, string $why, ?int $offBy, CarbonImmutable $now): void
    {
        $at = Moment::of($now);
        ConnectHookRefusal::query()->upsert(
            [['company_id' => $hook->company_id, 'connect_hook_id' => $hook->id, 'on_day' => $now->utc()->toDateString(), 'why' => $why, 'times' => 1, 'off_by' => $offBy, 'first_at' => $at, 'last_at' => $at]],
            ['connect_hook_id', 'on_day', 'why'], ['times' => DB::raw('connect_hook_refusals.times + 1'), 'off_by', 'last_at'],
        );
    }

    /** بلا معاملة: كلُّ خطوةٍ منها تصحّ وحدَها، والفريدُ في القاعدة يقول أجاءت من قبل */
    private function putAway(ConnectHook $hook, ConnectSource $source, Messages $told, Told $said, string $body, ?CarbonImmutable $saidAt, CarbonImmutable $now): void
    {
        $number = $said->word($told->once);
        $digest = hash('sha256', $body);
        $kind = $said->word($told->of) ?? self::OTHER;
        $means = $told->means[$kind] ?? null;
        $kind = $means !== null || preg_match('/^[\w.\/:-]{1,120}$/D', $kind) === 1 ? mb_substr($kind, 0, 120) : self::OTHER;
        $key = $means === null ? null : Intake::keyOf($said->word($means['key']) ?? '');
        // رقمٌ واحدٌ فوق شيئين ليس رقمَ أيٍّ منهما وحدَه. وحيث لا رقمَ فالكلامُ رقمُها، ما دام الكلامُ نفسُه يُعمل به مرّة
        $once = hash('sha256', implode("\n", $number === null ? ['words', $digest, $kind, $saidAt?->getTimestamp() ?? intdiv($now->getTimestamp(), self::SAME_WORDS_SECONDS)] : ['number', $number, $kind, $key]));
        $whyNot = match (true) {
            $means === null => 'kind_not_read',
            $told->source !== null && $said->word($told->source) !== ($told->host ?? $source->source_key) => 'of_another_source',
            $key === null => 'key_missing',
            default => null,
        };
        $isForUs = $whyNot === null;

        // الرقمُ لا يُوقَّع عند كلِّهم. وبرقمٍ جديدٍ لا يُعمل بالكلام نفسِه إلا بعد حين، ولا يُعمل به أصلاً ما دام الأوّلُ ينتظر
        $same = $isForUs ? ConnectDelivery::where('connect_hook_id', $hook->id)->where('digest', $digest)->where('kind', $kind)->where('once', '<>', $once)
            ->where('received_at', '>', Moment::of($now->subSeconds(self::SAME_WORDS_SECONDS)))->orderByDesc('received_at')->orderByDesc('id')->first(['id', 'state']) : null;
        if ($same?->state === ConnectDelivery::WAITING) {
            ConnectDelivery::whereKey($same->id)->increment('times');

            return;
        }

        $row = new ConnectDelivery([
            'company_id' => $hook->company_id, 'connect_hook_id' => $hook->id, 'connect_source_id' => $hook->connect_source_id, 'once' => $once, 'digest' => $digest, 'kind' => $kind,
            // ما يُعاد طلبُه من مصدره يكفيه رقمُه، فلا يُحفظ غيرُه
            'sealed' => $isForUs && $told->takes ? $body : null, 'bytes' => strlen($body), 'said_at' => $saidAt, 'received_at' => $now,
            'state' => $isForUs ? ConnectDelivery::WAITING : ConnectDelivery::NOT_FOR_US, 'why' => $whyNot, 'due_at' => $same === null ? $now : $now->addSeconds(self::SAME_WORDS_SECONDS),
            'worked_at' => $isForUs ? null : $now, 'dataset' => $means['dataset'] ?? null, 'key' => $key,
        ]);
        if (ConnectDelivery::query()->insertOrIgnore($row->getAttributes()) === 0) ConnectDelivery::where('connect_hook_id', $hook->id)->where('once', $once)->increment('times');
    }
}
