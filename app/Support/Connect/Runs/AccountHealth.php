<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Way\Breakers;
use App\Support\Connect\Way\Pace;
use App\Support\Fabric\Contracts\Covered;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * كيف حالُ حساب. أنّه أدخل أحداً أو أجاب ليس سبباً ليُقال إنّه بخير: لا يقول ذلك إلا قراءةٌ بلغت آخرَها، ومن كلِّ نوعٍ
 * اختير واحدة.
 *
 * يُقال عن المصادر التي في شركات القارئ وحدَها. وأن يكون في الحساب غيرُها، لشركاتٍ لا يراها، لا يُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Health.php
 */
final readonly class AccountHealth
{
    /** ما تقف له قراءةٌ حتى يفعل شخصٌ شيئاً، وما هو. ولا تنفعها قراءةٌ أخرى */
    private const FOR_A_PERSON = ['storage_not_approved' => 'decide_storage', 'costs_without_a_budget' => 'set_budget', 'costs_used_up' => 'set_budget', 'costs_without_a_price' => 'look_at_the_run'];

    public function __construct(private Coverage $coverage, private Its $its, private Manifests $manifests) {}

    /** @param  list<string>  $companies  التي يراها القارئ */
    public function of(ConnectAccount $account, array $companies): AccountState
    {
        return $this->ofAll(new Collection([$account]), $companies)[(string) $account->id];
    }

    /**
     * حساباتٌ كثيرةٌ معاً، لصفحةٍ تقول عنها كلِّها. ومنها ما تملكه شركةٌ لا يراها القارئُ وأُسند إليه مصدرٌ منها: لا يُقال
     * حينها شيءٌ عن حقّه.
     *
     * @param  Collection<int, ConnectAccount>  $accounts
     * @param  list<string>  $companies  التي يراها القارئ
     * @return array<string, AccountState> بمعرّف الحساب
     */
    public function ofAll(Collection $accounts, array $companies): array
    {
        return array_map(static fn (array $its): AccountState => $its[''], $this->states($accounts, $companies, static fn (string $company): string => ''));
    }

    /**
     * لكلِّ شركةٍ حالُها وحدَها: حسابٌ واحدٌ قد يكون بخيرٍ لشركةٍ وينقص لأخرى. وعددُ الأسئلة لا يزيد بعدد الشركات.
     *
     * @param  Collection<int, ConnectAccount>  $accounts
     * @param  list<string>  $companies  التي يراها القارئ
     * @return array<string, array<string, AccountState>> بمعرّف الحساب ثمّ الشركة، حيث يملكه أو له مصدرٌ منه
     */
    public function ofEach(Collection $accounts, array $companies): array
    {
        return $this->states($accounts, $companies, static fn (string $company): string => $company);
    }

    /**
     * @param  Collection<int, ConnectAccount>  $accounts
     * @param  list<string>  $companies
     * @param  Closure(string): string  $at  أيُّ خانةٍ تُقال فيها شركة
     * @return array<string, array<string, AccountState>>
     */
    private function states(Collection $accounts, array $companies, Closure $at): array
    {
        /** @var Collection<string, ConnectAccount> $accounts */
        $accounts = $accounts->keyBy('id');
        $given = ConnectSource::query()->where(static fn ($its) => $its->whereIn('connect_account_id', $accounts->keys()))->where('state', ConnectSource::GIVEN)->get()->keyBy('id');
        /** @var Collection<string, ConnectSource> $sources */
        $sources = $given->filter(static fn (ConnectSource $one): bool => in_array((string) $one->company_id, $companies, true));
        $streams = ConnectStream::query()->where(static fn ($its) => $its->whereIn('connect_source_id', $sources->keys()))->where('is_on', true)->oldest('id')->get()->keyBy('id');
        $halts = $this->its->halts(array_values(array_unique([...$accounts->pluck('company_id')->map(strval(...)), ...$sources->pluck('company_id')->map(strval(...))])));
        $covered = $this->coverage->ofStreams($accounts, $sources, $streams, $halts);
        $ends = self::rightsEndAt($accounts->filter(static fn (ConnectAccount $one): bool => in_array((string) $one->company_id, $companies, true)));
        $waits = self::forAPerson($streams);
        $its = $streams->groupBy(static fn (ConnectStream $one): string => $sources[$one->connect_source_id]->connect_account_id.'|'.$at((string) $sources[$one->connect_source_id]->company_id));
        $here = $sources->groupBy('connect_account_id')->map(static fn (Collection $of): array => $of->map(static fn (ConnectSource $one): string => $at((string) $one->company_id))->unique()->values()->all())->all();
        $isGiven = array_flip($given->pluck('connect_account_id')->all());
        $told = [];

        foreach ($accounts as $id => $account) {
            $own = in_array((string) $account->company_id, $companies, true) ? [$at((string) $account->company_id)] : [];
            foreach (array_unique([...$own, ...($here[$id] ?? ($own === [] ? [$at((string) $account->company_id)] : []))]) as $where) {
                $streamsOfIt = $its->get("{$id}|{$where}") ?? new Collection;
                $told[$id][$where] = $this->told(
                    $account, $streamsOfIt, array_intersect_key($covered, array_flip($streamsOfIt->modelKeys())), in_array($where, $own, true) ? $ends[$id] ?? null : null, $halts($account, (string) $account->company_id),
                    isset($isGiven[$id]) && ! in_array($where, $here[$id] ?? [], true), Arr::first($streamsOfIt->map(static fn (ConnectStream $one): ?string => $waits[$one->id] ?? null), static fn (?string $why): bool => $why !== null),
                );
            }
        }

        return $told;
    }

    /**
     * @param  Collection<int, ConnectStream>  $streams
     * @param  array<int, Covered>  $covered  برقم النوع
     */
    private function told(ConnectAccount $account, Collection $streams, array $covered, ?CarbonImmutable $rightEndsAt, ?string $off, bool $isElsewhere, ?string $waitsFor): AccountState
    {
        $of = static fn (string ...$states): array => array_values(array_filter($covered, static fn (Covered $one): bool => in_array($one->state, $states, true)));
        $broken = array_values(array_filter($covered, static fn (Covered $one): bool => $one->state === Covered::PARTIAL || ($one->state === Covered::NEVER && $one->why !== null)));
        // لا أحدَ يأذن بقراءتها مهما كان من قبل: المصدرُ ممسوك، أو أوقفته شركتُه
        $halted = $of(Covered::HALTED);
        // لم يأتِ منه شيءٌ بعد: في طريقه، أو طال حتى تأخّر
        $never = $streams->filter(static fn (ConnectStream $one): bool => $covered[$one->id]->state === Covered::NEVER && $covered[$one->id]->why === null);
        $neverAndLate = $never->filter(static fn (ConnectStream $one): bool => Rhythm::isLate($one, null))->count();
        $aDay = $this->aDay($account);
        $evidence = [
            'asked_at' => $account->asked_at, 'answered_at' => $account->answered_at, 'whole_at' => $streams->max('whole_at'), 'failing_since' => $account->failing_since, 'resting_until' => Breakers::of($account)->retryAt(),
            'streams' => $streams->count(), 'well' => count($of(Covered::WHOLE)), 'late' => count($of(Covered::LATE)) + $neverAndLate, 'broken' => count($broken), 'never' => $never->count(), 'with_holes' => count($of(Covered::HOLES)), 'halted' => count($halted), 'is_elsewhere' => $isElsewhere,
            'kept_aside' => (int) array_sum(array_map(static fn (Covered $one): int => $one->keptAside, $covered)), 'asked_today' => $aDay === null ? null : Pace::usedToday((string) $account->id), 'a_day' => $aDay, 'right_ends_at' => $rightEndsAt,
        ];
        [$state, $why, $next] = self::concluded($account, $off, $evidence, ($broken[0] ?? null)?->why, ($halted[0] ?? null)?->why, $isElsewhere, $waitsFor);

        // ما ينتظر أوّلَ قراءةٍ لا ينتظر أحداً، وحقُّه ينتظر. وكذلك ما يُقرأ لغيرهم
        if ($state === AccountState::UNKNOWN && ($next === 'wait' || $why === 'not_here') && self::endsSoon($evidence)) [$why, $next] = ['right_ends_soon', 'renew_the_right'];

        return new AccountState($state, $why, $next, $evidence, array_values($covered), $off !== null ? ! $this->its->isStoppedForAll($account) : in_array($next, AccountState::OF_THE_ACCOUNT, true));
    }

    /**
     * ما يقف في الطريق قبل ما ينقص، وذاك قبل ما تأخّر وحسب.
     *
     * @param  array<string, mixed>  $its
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private static function concluded(ConnectAccount $account, ?string $off, array $its, ?string $why, ?string $halted, bool $isElsewhere, ?string $waitsFor): array
    {
        $goesOn = static fn (string $code): string => match ($code) {
            MayRead::OFF => 'turn_on',
            'source_held_back' => 'look_into_the_account',
            default => 'let_go_on',
        };

        return match (true) {
            $off !== null => [AccountState::HALTED, $off, $goesOn($off)],
            $account->state === ConnectAccount::NEEDS_AUTHORITY => [AccountState::FAILING, 'state_needs_authority', 'renew_the_right'],
            in_array($account->state, [ConnectAccount::PAUSED, ...ConnectAccount::OVER], true) => [AccountState::HALTED, 'state_'.$account->state, $account->state === ConnectAccount::PAUSED ? 'resume' : null],
            $account->state !== ConnectAccount::ACTIVE => [AccountState::UNKNOWN, 'state_'.$account->state, 'finish_connecting'],
            $its['failing_since'] !== null => [AccountState::FAILING, (string) $account->failing_why, match ($account->failing_why) {
                Refused::AUTHORITY_ENDED => 'renew_the_right',
                Refused::NOT_ALLOWED => 'widen_the_right',
                Refused::BAD_QUESTION, Refused::ERROR_INSIDE, Refused::NOT_AN_ANSWER => 'look_at_the_run',
                default => 'wait',
            }],
            $isElsewhere => [AccountState::UNKNOWN, 'not_here', null],
            $its['streams'] === 0 => [AccountState::UNKNOWN, 'nothing_chosen', 'choose_what_is_read'],
            // لا يُقرأ شيءٌ ممّا اختير، أو جزءٌ منه: ما قُرئ من قبلُ ليس سبباً ليُقال إنّه بخير
            $halted !== null && $its['halted'] === $its['streams'] => [AccountState::HALTED, $halted, $goesOn($halted)],
            $waitsFor !== null => [AccountState::DEGRADED, $waitsFor, self::FOR_A_PERSON[$waitsFor]],
            $halted !== null => [$its['whole_at'] === null ? AccountState::UNKNOWN : AccountState::DEGRADED, $halted, $goesOn($halted)],
            $its['broken'] > 0 => [AccountState::DEGRADED, $why ?? 'partial', 'look_at_the_run'],
            $its['whole_at'] === null => [AccountState::UNKNOWN, 'never', 'wait'],
            $its['late'] > 0 => [AccountState::DEGRADED, 'late', 'read_now'],
            $its['with_holes'] > 0 => [AccountState::DEGRADED, 'holes', 'read_the_days'],
            // قُرئ بعضُه كاملاً، وبعضُه لم يأتِ دورُه بعد
            $its['never'] > 0 => [AccountState::UNKNOWN, 'not_all_yet', 'wait'],
            $its['kept_aside'] > 0 => [AccountState::DEGRADED, 'kept_aside', 'look_at_what_was_refused'],
            self::endsSoon($its) => [AccountState::HEALTHY, 'right_ends_soon', 'renew_the_right'],
            default => [AccountState::HEALTHY, null, null],
        };
    }

    /**
     * لماذا تنتظر قراءةٌ من حسابٍ شخصاً. ومتى قال أحدُهم «نعم» لمخزنٍ لا تنتظر إلا الساعة، كما في {@see Due}.
     *
     * @param  Collection<int, ConnectStream>  $streams
     * @return array<int, string> برقم النوع
     */
    private static function forAPerson(Collection $streams): array
    {
        return ConnectRun::query()->whereIn('connect_stream_id', $streams->modelKeys())->where('state', ConnectRun::STOPPED)->whereIn('why', array_keys(self::FOR_A_PERSON))
            ->where(static fn ($either) => $either->where('why', '<>', 'storage_not_approved')->orWhereNotExists(static fn ($yes) => $yes->from('connect_storages')
                ->whereColumn('connect_storages.connect_account_id', 'connect_runs.connect_account_id')->where('connect_storages.state', ConnectStorage::APPROVED)->whereColumn('connect_storages.decided_at', '>=', 'connect_runs.updated_at')))
            ->orderByDesc('id')->pluck('why', 'connect_stream_id')->all();
    }

    /** @param  array<string, mixed>  $its */
    private static function endsSoon(array $its): bool
    {
        return $its['right_ends_at']?->lessThan(now()->addDays(7)) === true;
    }

    private function aDay(ConnectAccount $account): ?int
    {
        try {
            $aDay = $account->origin === ConnectAccount::FILE ? null : $this->manifests->of($account)->limits['a_day'] ?? null;
        } catch (Refused) {
            $aDay = null;
        }

        return $aDay === null ? null : (int) $aDay;
    }

    /**
     * حقٌّ قصيرٌ يُبدَّل وحدَه ليس نهايةً يلزم أن يعرفها أحد.
     *
     * @param  Collection<string, ConnectAccount>  $accounts
     * @return array<string, CarbonImmutable>
     */
    private static function rightsEndAt(Collection $accounts): array
    {
        $ends = ConnectSecret::query()->whereIn('connect_account_id', $accounts->modelKeys())->whereNull('ended_at')->whereNotNull('ends_at')->where('key', '<>', ConnectSecret::SHORT)
            ->groupBy('connect_account_id')->selectRaw('connect_account_id, min(ends_at) as ends')->toBase()->pluck('ends', 'connect_account_id')->all();

        return array_map(static fn (string $one): CarbonImmutable => CarbonImmutable::parse($one, config('app.timezone')), $ends);
    }
}
