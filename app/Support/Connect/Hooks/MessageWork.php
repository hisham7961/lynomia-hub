<?php

namespace App\Support\Connect\Hooks;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Reason;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Messages;
use App\Support\Connect\Reading\RowOfAMessage;
use App\Support\Connect\Runs\EndOfARight;
use App\Support\Connect\Runs\Its;
use App\Support\Connect\Runs\Refusals;
use App\Support\Connect\Runs\Runner;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Intake\Intake;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * **ما يُعمل برسالةٍ دخلت**: يُعاد طلبُ ما تشير إليه من المصدر، بحقِّنا نحن وبسؤال البيان؛ أو، حيث يقول الموصلُ إنّ الرسالةَ
 * هي الصفُّ كلُّه، يدخل منها. وفي الحالين من بابٍ واحد، فالتغييرُ الواحدُ حقيقةٌ واحدةٌ أياً كان ما جاء به أوّلاً: رسالةٌ أو
 * قراءةٌ في موعدها.
 *
 * وهل يجوز أن يُقرأ شيءٌ يُسأل قبلها، ومرّةً أخرى حين يُكتب: قد يُؤخذ المصدرُ بينهما.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Hooks/MessageWork.php
 */
final readonly class MessageWork
{
    public const AUDIT_AGAIN = 'إعادة العمل برسالة مصدر';

    /** ما انتظر أطولَ من هذا يُترك ويُمحى كلامُه: القراءةُ في مواعيدها تجد الشيءَ نفسَه حين يجوز أن تستمرّ */
    public const KEEP_WORDS_DAYS = 14;

    /** ما لا يجوز الآن يُنظر فيه ثانيةً بعد كذا ثانية */
    private const HELD_SECONDS = 300;

    /** قد يُخبر المزوّدُ بالشيء قبل أن يُقرأ عنده بلحظة */
    private const LOOKS_FOR_IT = 3;

    /** كم رسالةً عن الشيء نفسِه يجيب عنها سؤالٌ واحد */
    private const TOGETHER = 500;

    public function __construct(
        private ReadsASource $reader,
        private RowOfAMessage $rows,
        private TakesFactsIn $facts,
        private Manifests $manifests,
        private Its $its,
        private Refusals $refusals,
        private EndOfARight $rights,
    ) {}

    /**
     * رسالةٌ من كلِّ شركةٍ بالدور حتى لا يبقى ما حان أو ينقضي الوقت: سيلٌ عند واحدةٍ لا يقف أمام الأخرى.
     *
     * @param  list<string>  $companies
     * @return int كم مرّةً عُمل بشيء
     */
    public function work(array $companies, float $seconds): int
    {
        // نسخةٌ لم تُرحَّل قاعدتُها بعد
        if ($seconds <= 0 || ! SchemaCache::hasTable('connect_deliveries')) return 0;
        $until = microtime(true) + $seconds;
        $did = 0;

        while (($waiting = self::due()->where(static fn ($its) => $its->whereIn('company_id', $companies))->distinct()->orderBy('company_id')->pluck('company_id')->all()) !== []) {
            foreach ($waiting as $company) {
                if (microtime(true) >= $until) return $did;
                $one = self::claim((string) $company);
                if ($one === null) continue;
                $this->take($one);
                $did++;
            }
        }

        return $did;
    }

    /**
     * وُضعت جانباً، وقال شخصٌ أن يُعمل بها مرّةً أخرى ولماذا.
     *
     * @throws NotSo
     */
    public function again(ConnectDelivery $delivery, string $why, User $by): ConnectDelivery
    {
        $why = Reason::of($why);

        return DB::transaction(static function () use ($delivery, $why, $by): ConnectDelivery {
            $now = ConnectDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($now->state !== ConnectDelivery::SET_ASIDE) throw NotSo::because('message_is_not_set_aside');
            if ($now->key === null) throw NotSo::because('message_names_nothing');
            $now->update(['state' => ConnectDelivery::WAITING, 'why' => null, 'detail' => null, 'tries' => 0, 'due_at' => now(), 'worked_at' => null, 'again_by' => (string) $by->id, 'again_at' => now(), 'again_why' => $why]);
            hub_audit(self::AUDIT_AGAIN, Keepers::MODULE, null, $now->key, [
                'user_id' => (string) $by->id, 'company_id' => $now->company_id, 'after' => ['source' => $now->connect_source_id, 'dataset' => $now->dataset, 'why' => $why],
            ]);

            return $now;
        }, 3);
    }

    /** @return Builder<ConnectDelivery> ما حان دورُه، ومنه ما انقطع حاملُه */
    private static function due(): Builder
    {
        return ConnectDelivery::query()->where(static fn ($its) => $its->whereIn('state', ConnectDelivery::LIVE))->where('due_at', '<=', now());
    }

    private static function claim(string $company): ?ConnectDelivery
    {
        // يُنظر أوّلاً بلا قفل، ثمّ يُسأل عن الصفّ نفسِه وهو مقفل: قد يكون أخذه غيرُنا بين النظرتين
        $id = self::due()->where('company_id', $company)->orderBy('due_at')->orderBy('id')->value('id');

        return $id === null ? null : DB::transaction(static function () use ($id): ?ConnectDelivery {
            $one = ConnectDelivery::whereKey($id)->lockForUpdate()->first();
            if ($one === null || ! in_array($one->state, ConnectDelivery::LIVE, true) || $one->due_at?->isFuture() === true) return null;

            $until = CarbonImmutable::now()->addSeconds(Runner::LEASE_SECONDS);
            $one->update(['tries' => $one->tries + ($one->state === ConnectDelivery::WORKING ? 1 : 0), 'state' => ConnectDelivery::WORKING, 'lease' => (string) Str::uuid(), 'lease_until' => $until, 'due_at' => $until]);

            // ما ينتظر غيرُها عن الشيء نفسِه يجيب عنه السؤالُ نفسُه: كلُّها هنا قبل أن يُسأل
            if ($one->getRawOriginal('sealed') === null) {
                $same = ConnectDelivery::where('connect_source_id', $one->connect_source_id)->where('dataset', $one->dataset)->where('key', $one->key)
                    ->where('state', ConnectDelivery::WAITING)->whereNull('sealed')->orderBy('id')->limit(self::TOGETHER)->lockForUpdate()->pluck('id')->all();
                if ($same !== []) ConnectDelivery::whereKey($same)->update(['state' => ConnectDelivery::WORKING, 'lease' => $one->lease, 'lease_until' => $until, 'due_at' => $until]);
            }

            return $one;
        }, 3);
    }

    /** ما ينكسر في رسالةٍ يخصّها وحدَها: تُعاد بعد حين، والبقيّةُ لا تنتظرها */
    private function take(ConnectDelivery $one): void
    {
        try {
            $source = ConnectSource::query()->findOrFail($one->connect_source_id);
            $account = $this->its->account($source);
            $whyNot = $this->whyNot($one, $source, $account) ?? ($one->tries >= Pause::TRIES ? ['state' => ConnectDelivery::SET_ASIDE, 'why' => 'broke_off_again'] : null);
            if ($whyNot !== null) {
                self::end($one, $whyNot);

                return;
            }

            try {
                $page = $one->getRawOriginal('sealed') === null ? $this->readAgain($source, $one) : $this->rows->of($source, $account, (string) $one->dataset, $this->placeOf($account, $one), (string) $one->sealed);
                $this->takeIn($one, $source, $account, $page);
            } catch (Refused $refused) {
                $this->wentWrong($one, $source, $account, $refused);
            }
        } catch (Throwable $e) {
            report($e);
            self::tryAgain($one, 'it_failed', class_basename($e));
        }
    }

    /** @return array<string, mixed>|null كيف تنتهي بلا أن يُسأل شيء، أو null حيث تمضي */
    private function whyNot(ConnectDelivery $one, ConnectSource $source, ConnectAccount $account): ?array
    {
        $why = $this->its->whyNot($source, $account);

        return match (true) {
            $why === 'source_of_no_company' || $account->isOver() => ['state' => ConnectDelivery::DROPPED, 'why' => 'source_taken_away'],
            ConnectHook::query()->whereKey($one->connect_hook_id)->where('state', ConnectHook::CLOSED)->exists() => ['state' => ConnectDelivery::DROPPED, 'why' => 'door_is_closed'],
            $why !== null && $one->received_at?->lessThan(now()->subDays(self::KEEP_WORDS_DAYS)) === true => ['state' => ConnectDelivery::DROPPED, 'why' => 'waited_too_long'],
            $why !== null => ['state' => ConnectDelivery::HELD_BACK, 'why' => $why, 'due_at' => self::later()],
            ConnectStream::query()->where('connect_source_id', $source->id)->where('dataset', $one->dataset)->where('is_on', true)->exists() => null,
            default => ['state' => ConnectDelivery::NOT_FOR_US, 'why' => 'turned_off'],
        };
    }

    private function readAgain(ConnectSource $source, ConnectDelivery $one): Page
    {
        foreach ($this->reader->pages($source, (string) $one->dataset, new Wanted(Taking::MESSAGE, key: (string) $one->key)) as $page) {
            // من أجاب بصفٍّ غيرِ المطلوب لا يُصدَّق
            foreach ($page->rows as $row) if (Intake::keyOf($row->key) !== $one->key) throw new Refused(Refused::NOT_AN_ANSWER, 'another_row');

            return $page;
        }

        return new Page([], [], null, true);
    }

    private function placeOf(ConnectAccount $account, ConnectDelivery $one): string
    {
        $means = Messages::of($this->manifests->of($account))->means[$one->kind] ?? null;

        return $means !== null && $means['dataset'] === $one->dataset ? $means['row'] : throw new Refused(Refused::NOT_ASKED, 'message_reads_otherwise');
    }

    private function takeIn(ConnectDelivery $one, ConnectSource $source, ConnectAccount $account, Page $page): void
    {
        DB::transaction(function () use ($one, $source, $account, $page): void {
            // ممسوكٌ في مكانه: لا يُسنده أحدٌ إلى غيرها بين هذه النظرة وما يُكتب. والمصدرُ قبل رسائله كما يقفلهما من يُنهيه
            $source = ConnectSource::whereKey($source->id)->sharedLock()->firstOrFail();
            // أما زالت في يدنا؟ تأخّرنا فأخذها غيرُنا، فلا نكتب
            if (ConnectDelivery::whereKey($one->id)->where('lease', $one->lease)->lockForUpdate()->first(['id']) === null) return;

            $whyNot = $this->whyNot($one, $source, $this->its->account($source));
            if ($whyNot !== null) {
                self::end($one, $whyNot);

                return;
            }

            $taken = $this->facts->take(SourceScope::of($source), (string) $one->dataset, $page->rows, new Taking(Taking::MESSAGE, $account->provider, (int) $account->manifest_version));
            $refused = Refusals::of($page, $taken);
            $aside = array_values(array_filter($refused, static fn (array $row): bool => $row['why'] !== Refusals::PAST_KEEPING));
            // يُوضع جانباً حيث يُوضع كلُّ صفٍّ لم يدخل. وليس من قراءة
            $nobodys = new ConnectRun(['company_id' => (string) $source->company_id, 'connect_source_id' => (string) $source->id, 'connect_account_id' => (string) $account->id]);
            if ($aside !== []) $this->refusals->keep($nobodys, (string) $one->dataset, $aside);
            elseif ($refused === []) $this->refusals->cameIn($nobodys, (string) $one->dataset, array_map(static fn (Row $row): string => (string) Intake::keyOf($row->key), $page->rows));

            self::end($one, ['state' => ConnectDelivery::DONE, 'why' => null, 'detail' => null, 'came' => array_filter([
                'fresh' => $taken->fresh, 'changed' => $taken->changed, 'same' => $taken->same, 'older' => $taken->older, 'gone' => $taken->gone, 'refused' => count($aside),
                'left_out' => $page->rows === [] && $refused === [] ? 1 : count($refused) - count($aside),
            ])]);
        }, 3);
    }

    private function wentWrong(ConnectDelivery $one, ConnectSource $source, ConnectAccount $account, Refused $refused): void
    {
        // حقٌّ انتهى يُقال للحساب كلِّه مرّةً واحدة: لا يُسأل لهذه ولا لغيرها حتى يُعطى آخر
        $refused = $this->rights->heard($account, $refused);
        $detail = $refused->detail === null ? null : Refusals::code($refused->detail);
        $held = static fn (string $why, int $seconds): array => ['state' => ConnectDelivery::HELD_BACK, 'why' => $why, 'detail' => null, 'due_at' => now()->addSeconds($seconds)];

        match (true) {
            // أزال حقّاً؟ تقوله القراءةُ التي تقارن كلَّ شيء، لا جوابٌ عن سؤالٍ واحد
            $refused->why === Refused::GONE => $one->tries + 1 < self::LOOKS_FOR_IT ? self::tryAgain($one, $refused->why, $detail) : self::end($one, ['state' => ConnectDelivery::DONE, 'why' => 'not_there', 'detail' => null, 'came' => ['not_there' => 1]]),
            // أن يُقال «انتظر» ليس فشلاً، ولا يُسأل قبل وقته
            $refused->why === Refused::TOO_FAST => self::end($one, $held($refused->why, Pause::after(1, (int) $refused->againAfter))),
            $refused->why === Refused::AUTHORITY_ENDED => self::end($one, $held($refused->why, Pause::after(4))),
            $refused->mayPass(), Refused::mayBeAStumble($refused->why, $refused->detail) => self::tryAgain($one, $refused->why, $detail),
            // وقف شيءٌ عندنا، ويمضي وحدَه حين يزول. وما لا ينفع معه انتظارٌ ينتظر شخصاً
            $refused->why === Refused::NOT_ASKED && ! in_array($refused->detail, [...Runner::NEVER_ASKED, 'message_reads_otherwise'], true) => self::end($one, ['due_at' => self::later()] + $held($detail ?? $refused->why, 0)),
            default => self::end($one, ['state' => ConnectDelivery::SET_ASIDE, 'why' => $refused->why, 'detail' => $detail]),
        };
    }

    private static function later(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds(self::HELD_SECONDS + random_int(0, 60));
    }

    private static function tryAgain(ConnectDelivery $one, string $why, ?string $detail): void
    {
        $tries = $one->tries + 1;
        self::end($one, ['tries' => $tries, 'why' => $why, 'detail' => $detail === null ? null : hub_fit($detail, 64)]
            + ($tries >= Pause::TRIES ? ['state' => ConnectDelivery::SET_ASIDE] : ['state' => ConnectDelivery::WAITING, 'due_at' => now()->addSeconds(Pause::after($tries))]));
    }

    /**
     * لها ولكلِّ ما أُخذ معها، وما دامت في يدنا.
     *
     * @param  array<string, mixed>  $how
     */
    private static function end(ConnectDelivery $one, array $how): void
    {
        $isLive = in_array($how['state'], ConnectDelivery::LIVE, true);
        $keepsItsWords = $isLive || $how['state'] === ConnectDelivery::SET_ASIDE;
        ConnectDelivery::where('lease', $one->lease)->update([
            ...$how, ...(isset($how['came']) ? ['came' => json_encode((object) $how['came'], JSON_THROW_ON_ERROR)] : []), ...($keepsItsWords ? [] : ['sealed' => null]),
            'lease' => null, 'lease_until' => null, 'worked_at' => $isLive ? null : now(),
        ]);
    }
}
