<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\AsksAProvider;
use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\CountsWhatAskingCosts;
use App\Support\Connect\Contracts\FetchesWhatWasMade;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Reply;
use App\Support\Connect\Contracts\SaysWhetherItMayCost;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Manifest\Asked;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Runs\Stops;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * المخرجُ الوحيد إلى مزوّد.
 *
 * كلُّ سؤالٍ يُحكم عليه من جديد: القدرةُ مفعَّلةٌ للشركة ولا إيقافَ قائم، وحالُ الحساب الآن لا حين وُضع العمل، وأنّ
 * البيانَ القائمَ يسمّي هذا السؤالَ بعينه، وأنّ مضيفَه معتمد، وكلفتُه، ودورُه، وهل يرتاح الحساب. ثم يُحلّ الاسمُ ويُحكم
 * عليه ويُثبَّت، ويوضع الحقُّ لذلك المضيف وحده.
 *
 * وما يعود يُحكم عليه قبل أن يراه أحد. ويُكتب حالُ الحساب، وسطرٌ واحدٌ بما سُئل بلا قيمةٍ من الاستعلام وبلا الحقّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Gate.php
 */
final class Gate implements AsksAProvider, FetchesWhatWasMade
{
    /** في هذه للحساب حقٌّ أعطاه شخصٌ ولم يوقفه أحد. */
    private const ASKED_IN = [ConnectAccount::AUTHORISED, ConnectAccount::TESTED, ConnectAccount::ACTIVE];

    public function __construct(
        private readonly SaysWhetherToRead $switch,
        private readonly SaysWhetherItMayCost $costs,
        private readonly Manifests $manifests,
        private readonly Destinations $destinations,
        private readonly Pace $pace,
        private readonly Signing $signing,
        private readonly Line $line,
        private readonly Cache $cache,
        private readonly Stops $stops,
        private readonly Storehouse $storehouse,
    ) {}

    public function ask(ConnectAccount $account, Call $call): Reply
    {
        $now = self::now($account);
        [$manifest, $asked] = $this->mayBeAsked($now, $call);

        return $this->asked($now, $manifest, $asked, $call);
    }

    /** ما صُنع يُجلب ما دام الحسابُ يُقرأ، ببيانه القائم. وجوابُ المخزن لا يقول شيئاً عن حقّ الحساب، فلا يُكتب من صحّته شيء. */
    public function fetch(ConnectAccount $account, string $dataset, #[SensitiveParameter] string $address, string $into): void
    {
        $now = self::now($account);
        $this->unlessHeld($now);
        $made = $this->manifests->of($now)->dataset($dataset)->made ?? throw new Refused(Refused::NOT_ASKED, 'question_not_named');
        $call = new Call("{$dataset}.lies_at", 'GET', '', '');
        $raw = null;

        try {
            $this->storehouse->holdsFor($now, $made, $address);
            $raw = $this->line->fetch($address, $into, $made->mostPacked);
            Judged::fetched($raw, $into, $made->packed);
        } catch (Refused $refused) {
            self::line($now, $call, $raw, $refused->why, $refused->detail);

            throw $refused;
        }

        self::line($now, $call, $raw, 'answered');
    }

    /**
     * يؤخذ حقٌّ من المزوّد بكلمة صفحة موافقته. يُسأل قبل أن يكون حقّ، ويلزمه ما يلزم كلَّ سؤال: الإيقافُ والحالُ والراحةُ
     * والدور.
     *
     * @param  array<string, mixed>  $ask
     * @param  array<string, scalar|null>  $words
     * @param  array<string, string>  $gives
     * @return array{told: array<string, string>, scopes: list<string>|null, lasts: ?int}
     */
    public function exchange(ConnectAccount $account, Manifest $manifest, array $ask, array $words, array $gives): array
    {
        $now = $this->mayGetARight($account);
        $breaker = self::breakerOf($now, $this->cache);
        $this->pace->take((string) $now->id, $manifest->limits);

        try {
            $got = $this->signing->exchange($now, $manifest, $ask, $words, $gives);
        } catch (Refused $refused) {
            if ($refused->why === Refused::TOO_FAST) {
                $this->pace->hold((string) $now->id, $refused->againAfter ?? 60);
            }

            // كلمةٌ رُفضت لا تقول شيئاً عن الحقّ الذي يقرأ به الحساب.
            if (in_array($refused->why, [Refused::THEIR_FAULT, Refused::NOT_AN_ANSWER], true)) {
                $breaker->recordFailure();
            } elseif ($refused->status !== null) {
                $breaker->recordSuccess();
            }

            throw $refused;
        }

        $breaker->recordSuccess();

        return $got;
    }

    /** هل يجوز أن يؤخذ حقٌّ لهذا الحساب الآن: قبل إرسال شخصٍ إلى صفحة المزوّد، وعند عودته. */
    public function mayGetARight(ConnectAccount $account): ConnectAccount
    {
        $now = self::now($account);
        $why = $this->switch->whyNot((string) $now->company_id) ?? ($this->stops->holds($now) ? 'stopped' : null) ?? ($now->isOver() ? 'account_is_over' : null);

        if ($why !== null) {
            throw new Refused(Refused::NOT_ASKED, $why);
        }

        self::unlessItRests(self::breakerOf($now, $this->cache));

        return $now;
    }

    /** الحسابُ كما هو الآن في شركته، لا كما كان حين وُضع العمل. */
    private static function now(ConnectAccount $account): ConnectAccount
    {
        return ConnectAccount::query()->where('company_id', $account->company_id)->find($account->id) ?? throw new Refused(Refused::NOT_ASKED, 'account_gone');
    }

    private static function unlessItRests(Breaker $breaker): void
    {
        if ($breaker->state() === Breaker::OPEN) {
            throw new Refused(Refused::THEIR_FAULT, 'resting', againAfter: max(1, $breaker->secondsLeft()));
        }
    }

    /** @return array{0: Manifest, 1: Asked} */
    private function mayBeAsked(ConnectAccount $account, Call $call): array
    {
        $this->unlessHeld($account);
        $manifest = $this->manifests->of($account);
        $asked = $manifest->ask($call->of);
        $why = $call->host !== $this->destinations->host($account, $manifest, $asked->host) ? 'host_not_named' : $asked->whyNot($call, Destinations::settings($account, $manifest));

        if ($why !== null) {
            throw new Refused(Refused::NOT_ASKED, $why);
        }

        // حيث يكلّف نوعٌ واحدٌ لا ينتظر غيرُه ميزانيّتَه.
        if ($manifest->costsOf($call->of) !== null && ($why = $this->whyNotPaidFor($account, $manifest, $call)) !== null) {
            throw new Refused(Refused::NOT_ASKED, $why);
        }

        return [$manifest, $asked];
    }

    /** هل يجوز سؤالُ هذا الحساب عن شيءٍ أصلاً الآن. */
    private function unlessHeld(ConnectAccount $account): void
    {
        $off = $this->switch->whyNot((string) $account->company_id);

        if ($off !== null) {
            throw new Refused(Refused::NOT_ASKED, $off);
        }

        if ($this->stops->holds($account)) {
            throw new Refused(Refused::NOT_ASKED, 'stopped');
        }

        if (! in_array($account->state, self::ASKED_IN, true)) {
            throw new Refused(Refused::NOT_ASKED, 'state_'.$account->state);
        }
    }

    /** لا بدّ من حقٍّ قبل أن يُصرف شيء، فهذا ينظر ولا يعدّ. */
    private function whyNotPaidFor(ConnectAccount $account, Manifest $manifest, Call $call): ?string
    {
        return $this->costs instanceof CountsWhatAskingCosts ? $this->costs->whyNot($account, $manifest->costsOf($call->of)) : ($this->costs->mayAsk($account) ? null : 'costs_without_a_budget');
    }

    /** في آخر لحظةٍ قبل الخروج، وفي كلِّ مرّة: ما سُئل مرّتين كلّف مرّتين. */
    private function countWhatItCosts(ConnectAccount $account, Manifest $manifest, Call $call): void
    {
        $costs = $manifest->costsOf($call->of);
        $why = $costs !== null && $this->costs instanceof CountsWhatAskingCosts ? $this->costs->count($account, $costs) : null;

        if ($why !== null) {
            throw new Refused(Refused::NOT_ASKED, $why);
        }
    }

    private function asked(ConnectAccount $account, Manifest $manifest, Asked $asked, Call $call): Reply
    {
        $breaker = self::breakerOf($account, $this->cache);
        self::unlessItRests($breaker);
        $spent = null;

        while (true) {
            $this->pace->take((string) $account->id, $manifest->limits);
            $raw = null;
            // يُقرأ قبل أن يُستعمل: إن بُدّل بينهما حُسب الجوابُ على القديم وسُئل من جديد.
            $right = Signing::rightOf($account);

            try {
                $signed = $this->signing->on($account, $manifest, $asked, $call, $spent);
                $this->countWhatItCosts($account, $manifest, $call);
                $raw = $this->line->ask(
                    strtoupper($call->method), Written::address($call, $signed['query']), [...self::headersOf($asked, $call), ...$signed['headers']],
                    $call->body === null ? null : Written::body($call->body, $asked->bodyAs), min($call->ceiling, $asked->ceiling),
                );
                $this->pace->hear((string) $account->id, $manifest->limits, $raw);
                $reply = Judged::of($manifest, $asked, $raw);
            } catch (Refused $refused) {
                // حقٌّ قصيرٌ سحبه المزوّدُ قبل وقته يُبدَّل مرّةً واحدةً لا غير.
                if ($raw !== null && $refused->why === Refused::AUTHORITY_ENDED && $spent === null && ($signed['short'] ?? null) !== null) {
                    $spent = $signed['short'];

                    continue;
                }

                $refused->right = $right;
                $this->wentWrong($account, $call, $refused, $raw, $breaker);

                throw $refused;
            }

            $breaker->recordSuccess();
            $this->wrote($account, ['answered_at' => now(), 'failing_since' => null, 'failing_why' => null], $right);
            self::line($account, $call, $raw, 'answered');

            return $reply;
        }
    }

    /** قاطعُ حسابٍ واحد. وحسابٌ آخرُ عند المزوّد نفسِه له قاطعُه. */
    public static function breakerOf(ConnectAccount $account, ?Cache $cache = null): Breaker
    {
        return Breakers::of($account, $cache);
    }

    private function wentWrong(ConnectAccount $account, Call $call, Refused $refused, ?Raw $raw, Breaker $breaker): void
    {
        self::line($account, $call, $raw, $refused->why, $refused->detail);

        if ($refused->why === Refused::TOO_FAST || ($refused->status === 503 && $refused->againAfter !== null)) {
            $this->pace->hold((string) $account->id, $refused->againAfter ?? 60);
        }

        if (in_array($refused->why, [Refused::THEIR_FAULT, Refused::NOT_AN_ANSWER], true)) {
            $breaker->recordFailure();
        } elseif ($raw !== null) {
            // أجاب. وما قاله شأنٌ آخر.
            $breaker->recordSuccess();
        }

        // ما لم يُسأل لم يفشل، والسرعةُ شأنُنا، وشيءٌ ذهب لا يقول شيئاً عن الحساب.
        if (in_array($refused->why, [Refused::NOT_ASKED, Refused::TOO_FAST, Refused::GONE], true)) {
            if ($raw !== null) {
                $this->wrote($account, []);
            }

            return;
        }

        $this->wrote($account, ['failing_since' => $account->failing_since ?? now(), 'failing_why' => $refused->why], (array) $refused->right);
    }

    /**
     * كيف سارت، بجانب ما يحمله نموذجُ الحساب: لا يُعدّ تغييراً له. وما قيل لحقٍّ بُدّل أو سُحب أثناءها ليس حالَ الحساب.
     *
     * @param  array<string, mixed>  $how
     * @param  list<int>  $right  أرقامُ صفوف الحقّ الذي سُئل به
     */
    private function wrote(ConnectAccount $account, array $how, array $right = []): void
    {
        ConnectAccount::query()->whereKey($account->id)->toBase()
            ->whereNotExists(static fn (QueryBuilder $over): QueryBuilder => $over->from('connect_secrets')->where('company_id', $account->company_id)->whereIn('id', $right)->whereNotNull('ended_at'))
            ->update(['asked_at' => now(), ...$how]);
    }

    /** @return array<string, string> */
    private static function headersOf(Asked $asked, Call $call): array
    {
        $accept = ['json' => 'application/json', 'csv' => 'text/csv, text/plain;q=0.8', 'xml' => 'application/xml, text/xml;q=0.9'][$asked->answer] ?? '*/*';

        return ['Accept' => $accept, ...($asked->method === 'POST' ? ['Content-Type' => $asked->bodyAs === 'form' ? 'application/x-www-form-urlencoded' : $asked->content] : []), ...array_map(static fn (string $one): string => str_replace('{once}', bin2hex(random_bytes(16)), $one), $asked->headersOf($call))];
    }

    /** سطرٌ واحدٌ بما سُئل. وتبديلُ الحقّ يكتب سطراً أيضاً. */
    public static function line(ConnectAccount $account, Call $call, ?Raw $raw, string $outcome, ?string $detail = null): void
    {
        Log::info('connect.asked', array_filter([
            'account' => $account->id, 'company' => $account->company_id, 'provider' => $account->provider, 'version' => $account->manifest_version,
            'question' => $call->of, 'method' => $call->method, 'words' => array_map(strval(...), array_keys($call->query)),
            'outcome' => $outcome, 'detail' => $detail, 'status' => $raw?->status, 'ms' => $raw?->ms, 'bytes' => $raw?->body === null ? null : strlen($raw->body),
        ], static fn (mixed $one): bool => $one !== null));
    }
}
