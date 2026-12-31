<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectRunKeys;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Runs\EndOfARight;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

/**
 * **الحسابُ من أوّل صفحةٍ إلى آخر يوم**: يُجرَّب، ويُشغَّل، ويُوقَف مؤقّتاً، ويُستأنَف، ويُعطى حقّاً جديداً، ويُفصَل. لكلِّ خطوةٍ
 * شرطُها وسطرُها في تاريخ الحساب. ولا يتقدّم شيءٌ بجواب مزوّدٍ وحده: صفحةٌ قُرئت تُري أنّه يُشغَّل، ويُشغّله شخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/Moves.php
 */
final readonly class Moves
{
    /** في هذه يحمل الحسابُ حقّاً أعطاه شخص، ويجوز سؤالُه */
    private const ASKED_IN = [ConnectAccount::AUTHORISED, ConnectAccount::TESTED, ConnectAccount::ACTIVE];

    public function __construct(private AccountDesk $desk, private Proof $proof, private EndOfARight $rights, private Budgets $budgets, private SourceDesk $sources, private HookDesk $hooks) {}

    /**
     * صفحةٌ واحدةٌ من الحساب الآن. ما جاء يُعرض ولا يُحفظ.
     *
     * @return array{account: ConnectAccount, page: array<string, mixed>, change: int}
     */
    public function test(ConnectAccount $account, ?ConnectSource $source, ?string $dataset, User $by): array
    {
        $asked = $this->fresh($account);
        if (! in_array($asked->state, self::ASKED_IN, true)) throw NotSo::because(self::whyNotAsked($asked));

        try {
            $page = $this->proof->onePage($asked, $source, $dataset);
        } catch (Refused $refused) {
            // قال المزوّدُ إنّ الحقَّ انتهى: هو كذلك للحساب كلِّه، أيّاً كان من سأل
            throw NotSo::of($this->rights->heard($asked, $refused));
        }

        if ($page['taken'] === 0 && $page['refused_all'] > 0) throw NotSo::because('nothing_fits');
        $change = null;
        // أيَّ حسابٍ كان، ومن رأى الصفوف، يُكتب الآن: لا يقوله أحدٌ لاحقاً عن هذه الصفحة
        $how = ['is_trial' => Proof::isATrial($asked), 'is_shown' => $this->proof->isShownTo($by, $asked, $page['source'], $page['dataset'])];
        $now = $this->desk->move($asked, $asked->lock_version, function (ConnectAccount $now) use ($page, $by, $how, &$change): void {
            $before = $now->state;
            $now->fill(['proven_at' => now()]);
            if ($now->state !== ConnectAccount::ACTIVE && ($now->state !== ConnectAccount::TESTED || $now->state_why !== null)) $this->desk->into($now, ConnectAccount::TESTED, null, $by);
            $change = $this->desk->written($now, 'tested', $before, $by, ['dataset' => $page['dataset'], 'source' => $page['source'], 'rows' => $page['taken'], 'refused' => $page['refused_all'], 'version' => $now->manifest_version, 'manifest' => $this->desk->manifestOf($now)->digest()] + $how);
            // ما كان يُقرأ قبل انتهاء حقّه يُقرأ من جديدٍ حين يُشغَّل، لا بأوّل صفحة
            if ($this->asItWent($now) !== ConnectAccount::ACTIVE) $this->readsAgain($now, $by);
        });

        return ['account' => $now, 'page' => $page, 'change' => (int) $change?->id];
    }

    /** من الآن يُقرأ بإيقاعه. ولا يكون إلا بعد صفحةٍ جاءت بالحقّ الذي يحمله، ومعه مصدرٌ لشركة */
    public function activate(ConnectAccount $account, int $seen, User $by): ConnectAccount
    {
        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($by): void {
            if ($now->state === ConnectAccount::ACTIVE) throw NotSo::because('active_already');
            if ($now->state !== ConnectAccount::TESTED || $now->proven_at === null) throw NotSo::because(in_array($now->state, self::ASKED_IN, true) ? 'test_first' : self::whyNotAsked($now));
            if (! $this->hasASource($now)) throw NotSo::because('needs_a_source');
            $this->goesOn($now, 'activated', $by);
        });
    }

    /** لا يُسأل عن شيءٍ حتى يستأنفه شخص. والحقُّ يبقى، وما قُرئ يبقى */
    public function pause(ConnectAccount $account, string $why, int $seen, User $by): ConnectAccount
    {
        $why = Reason::of($why);

        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($why, $by): void {
            if (! in_array($now->state, [ConnectAccount::TESTED, ConnectAccount::ACTIVE], true)) throw NotSo::because($now->state === ConnectAccount::PAUSED ? 'paused_now' : self::whyNotAsked($now));
            $before = $now->state;
            $this->desk->into($now, ConnectAccount::PAUSED, null, $by);
            $this->desk->written($now, 'paused', $before, $by, ['why' => $why]);
        });
    }

    /**
     * كما كان قبل الإيقاف: ما لم يُشغّله أحدٌ لا يُشغَّل بهذا. وحيث انتهى حقُّه أثناء ذلك، أو صار غيرَ الذي جُرّب، أو لم يعد
     * لشركةٍ مصدرٌ فيه، يقف حيث يلزم إصلاحُ ذلك أوّلاً.
     */
    public function resume(ConnectAccount $account, int $seen, User $by): ConnectAccount
    {
        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($by): void {
            if ($now->state !== ConnectAccount::PAUSED) throw NotSo::because('not_paused');
            $held = ConnectSecret::query()->where('connect_account_id', $now->id)->where('ended_at', null)->where('key', '<>', ConnectSecret::SHORT)->get();
            $isOver = $held->contains(static fn (ConnectSecret $one): bool => $one->isOver()) || AccountDesk::lacksARight($now, $this->desk->manifestOf($now));

            if (! $isOver && $now->proven_at !== null && $this->beforeThePause($now) === ConnectAccount::ACTIVE && $this->hasASource($now)) {
                $this->goesOn($now, 'resumed', $by);

                return;
            }
            match (true) {
                $isOver => $this->desk->into($now, ConnectAccount::NEEDS_AUTHORITY, Refused::AUTHORITY_ENDED, $by),
                $now->proven_at === null => $this->desk->into($now, ConnectAccount::AUTHORISED, 'test_first', $by),
                default => $this->desk->into($now, ConnectAccount::TESTED, $this->hasASource($now) ? null : 'needs_a_source', $by),
            };
            $this->desk->written($now, 'resumed', ConnectAccount::PAUSED, $by);
        });
    }

    /**
     * حقٌّ آخرُ لحسابٍ حقُّه ما زال قائماً. يحلّ محلَّ القديم حالاً، ويُنظر فيه ويُجرَّب، ولا يستمرّ الحسابُ إلا إن جاءت به صفحة.
     *
     * @param  array<array-key, mixed>  $secrets
     * @return array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null}
     */
    public function rotate(ConnectAccount $account, #[SensitiveParameter] array $secrets, ?CarbonImmutable $endsAt, int $seen, User $by): array
    {
        $now = $this->fresh($account);
        if (! in_array($now->state, [...self::ASKED_IN, ConnectAccount::PAUSED], true)) throw NotSo::because($now->state === ConnectAccount::NEEDS_AUTHORITY ? 'renew_instead' : self::whyNotAsked($now));
        $goesTo = match ($now->state) {
            ConnectAccount::ACTIVE => ConnectAccount::ACTIVE,
            ConnectAccount::AUTHORISED => $this->asItWent($now),
            default => ConnectAccount::TESTED,
        };

        return $this->takenUp($this->desk->giveSecrets($now, $secrets, $endsAt, $seen, $by), $goesTo, $by);
    }

    /**
     * حقٌّ جديدٌ لما انتهى: أُلصق هنا، أو أُعطي على صفحة المزوّد قبل لحظة. وما فات يُقرأ من حيث وقف.
     *
     * @param  array<array-key, mixed>|null  $secrets  null حيث جاء من صفحة المزوّد
     * @return array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null}
     */
    public function renew(ConnectAccount $account, #[SensitiveParameter] ?array $secrets, ?CarbonImmutable $endsAt, int $seen, User $by): array
    {
        $now = $this->fresh($account);
        if (! in_array($now->state, [ConnectAccount::NEEDS_AUTHORITY, ConnectAccount::AUTHORISED], true)) throw NotSo::because($now->isOver() ? 'account_is_over' : 'right_holds');
        $goesTo = $this->asItWent($now);

        if ($secrets !== null) return $this->takenUp($this->desk->giveSecrets($now, $secrets, $endsAt, $seen, $by), $goesTo, $by);
        if ($seen !== $now->lock_version) throw NotSo::because('changed_meanwhile');
        if ($now->state !== ConnectAccount::AUTHORISED) throw NotSo::because($now->state_why === 'right_beyond' ? 'right_beyond' : 'not_before_a_right');

        return $this->takenUp($now, $goesTo, $by);
    }

    /**
     * رأى شخصٌ إلى أين يبلغ الحقُّ الآن ووافق. وما يوافق عليه هو القائمةُ التي عُرضت عليه.
     *
     * @param  list<string>  $rights
     */
    public function allow(ConnectAccount $account, array $rights, int $seen, User $by): ConnectAccount
    {
        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($rights, $by): void {
            if ($now->state !== ConnectAccount::NEEDS_AUTHORITY || $now->state_why !== 'right_beyond') throw NotSo::because('nothing_to_allow');
            $more = $this->beyond($now);
            sort($rights);
            if ($rights !== $more) throw NotSo::because('changed_meanwhile');
            $now->rights_allowed = array_values(array_unique([...(array) $now->rights_allowed, ...$more]));
            $this->desk->into($now, ConnectAccount::AUTHORISED, null, $by);
            $this->desk->written($now, 'rights_allowed', ConnectAccount::NEEDS_AUTHORITY, $by, ['rights' => $more]);
        });
    }

    /** @return list<string> ما يبلغه الحقُّ فوق ما وافق عليه شخص */
    public function beyond(ConnectAccount $account): array
    {
        if ($account->state_why !== 'right_beyond') return [];
        $more = array_values((array) ($this->lineOf($account, static fn ($its) => $its->where('what', 'right_beyond'))?->facts['rights'] ?? []));
        sort($more);

        return $more;
    }

    /** انتهى: يُمحى الحقُّ هنا حالاً، وينتهي ما ينتظر دورَه، وما قُرئ يبقى لشركته كما كان */
    public function disconnect(ConnectAccount $account, string $why, int $seen, User $by): ConnectAccount
    {
        $why = Reason::of($why);

        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($why, $by): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            $this->ends($now, ConnectAccount::DISCONNECTED, ['why' => $why], $by);
        });
    }

    /** موصلُه لم يعد يُصان. ينتهي الحساب، ويقول سطرُه أيُّ حسابٍ يقول الشيءَ نفسَه بعده */
    public function retire(ConnectAccount $account, ?ConnectAccount $goesOnWith, int $seen, User $by): ConnectAccount
    {
        return $this->desk->move($account, $seen, function (ConnectAccount $now) use ($goesOnWith, $by): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            if (! $this->isRetired($now)) throw NotSo::because('connector_is_kept_up');
            if ($goesOnWith !== null && ($goesOnWith->is($now) || (string) $goesOnWith->company_id !== (string) $now->company_id || $goesOnWith->isOver())) throw NotSo::because('goes_on_with_none');
            $this->ends($now, ConnectAccount::RETIRED, ['goes_on_with' => $goesOnWith?->id], $by);
        });
    }

    /** @param  array<string, mixed>  $facts */
    private function ends(ConnectAccount $now, string $state, array $facts, User $by): void
    {
        $before = $now->state;
        $secrets = $this->desk->endSecrets($now, $state, $by);
        $this->budgets->ends($now, $by);
        $given = $this->desk->sourcesOf($now)->where('state', ConnectSource::GIVEN)->get();
        $ids = $given->pluck('id')->all();

        // النوعُ قبل قراءته، كما يقفلهما من يحملها. ومهما كثُر ما ينتظر: من يحمل قراءةً منها يجد أنّها لم تعد له
        ConnectStream::query()->whereIn('connect_source_id', $ids)->toBase()->update(['is_on' => false, 'next_at' => null, 'on_since' => null, 'late_since' => null, 'updated_at' => now()]);
        $live = ConnectRun::query()->where('connect_account_id', $now->id)->whereIn('state', ConnectRun::LIVE);
        $live->clone()->toBase()->update(['state' => ConnectRun::FAILED, 'live_lane' => null, 'why' => 'account_is_over', 'detail' => null, 'lease' => null, 'lease_until' => null, 'ended_at' => now(), 'updated_at' => now()]);
        ConnectRunKeys::query()->whereIn('connect_run_id', ConnectRun::query()->where('connect_account_id', $now->id)->select('id'))->delete();
        // ومعها ما وُجد ولم يُسنَد إلى أحد
        $this->desk->sourcesOf($now)->toBase()->update(['state' => ConnectSource::ENDED, 'live_key' => null, 'ended_at' => now(), 'ended_by' => (string) $by->id, 'ended_why' => $state, 'updated_at' => now()]);
        $this->hooks->endWith($ids, $by);
        foreach ($given as $one) {
            if ((string) $one->company_id !== (string) $now->company_id) $this->sources->told(SourceDesk::AUDIT_ENDED, $one->refresh(), [(string) $one->company_id], $by);
        }

        $now->proven_at = null;
        $this->desk->into($now, $state, null, $by);
        $this->desk->written($now, $state, $before, $by, array_filter([...$facts, 'secrets_ended' => $secrets, 'sources' => count($ids)]));
    }

    /**
     * الحقُّ هنا. إلى أين يبلغ، وما في الحساب، وصفحةٌ واحدة، ثمّ يمضي كما كان يمضي. وحيث لا يستقيم واحدٌ منها يبقى الحقُّ
     * وينتظر الحسابُ هناك بسببه. وما كان موقوفاً مؤقّتاً يبقى كذلك: حقٌّ جديدٌ ليس كلمةً بأن يستمرّ.
     *
     * @return array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null}
     */
    private function takenUp(ConnectAccount $account, string $goesTo, User $by): array
    {
        if ($account->state === ConnectAccount::PAUSED) return ['account' => $account, 'stopped' => 'paused_now', 'page' => null];
        if ($account->state === ConnectAccount::NEEDS_AUTHORITY) return ['account' => $account, 'stopped' => $account->state_why ?? 'not_before_a_right', 'page' => null];

        // لم يُشغَّل بالحقّ القديم: على الجديد أن يُري أنّه يقرأ
        $account = $this->desk->move($account, null, function (ConnectAccount $now) use ($by): void {
            if (in_array($now->state, self::ASKED_IN, true)) $this->desk->into($now, ConnectAccount::AUTHORISED, null, $by);
        });
        $page = null;
        $hadEnded = $this->endedUnanswered($account);

        try {
            $account = $this->desk->findSources($account, $by)['account'];
            if ($account->state === ConnectAccount::NEEDS_AUTHORITY) return ['account' => $account, 'stopped' => $account->state_why, 'page' => null];
            ['account' => $account, 'page' => $page] = $this->test($account, null, null, $by);
            if ($goesTo === ConnectAccount::ACTIVE) $account = $this->activate($account, $account->lock_version, $by);
        } catch (NotSo $not) {
            return ['account' => $this->fresh($account), 'stopped' => $not->problems[0], 'page' => $page];
        }

        // حيث كان القديمُ قد انتهى كُتب أنّ الجديد يقرأ لحظةَ قرأ
        if (! $hadEnded || $goesTo === ConnectAccount::PAUSED) {
            $account = $this->desk->move($account, null, function (ConnectAccount $now) use ($goesTo, $by): void {
                $before = $now->state;
                if ($goesTo === ConnectAccount::PAUSED) $this->desk->into($now, ConnectAccount::PAUSED, null, $by);
                $this->desk->written($now, 'right_renewed', $before, $by);
            });
        }

        return ['account' => $account, 'stopped' => $goesTo === ConnectAccount::PAUSED ? 'paused_now' : null, 'page' => $page];
    }

    /** الجديدُ يُسأل عنه في الدقيقة القادمة، وما فات معه */
    private function goesOn(ConnectAccount $now, string $what, User $by): void
    {
        $before = $now->state;
        $this->desk->into($now, ConnectAccount::ACTIVE, null, $by);
        $this->desk->written($now, $what, $before, $by);
        $this->readsAgain($now, $by);
        ConnectStream::query()->whereIn('connect_source_id', $this->desk->sourcesOf($now)->where('state', ConnectSource::GIVEN)->select('id'))->where('is_on', true)->toBase()->update(['next_at' => now(), 'updated_at' => now()]);
    }

    /** كان الحقُّ قد انتهى والحسابُ يقرأ بآخر. يُقال مرّةً لكلِّ انتهاء، من أيِّ طريقٍ جاء الجديد */
    private function readsAgain(ConnectAccount $now, User $by): void
    {
        if ($this->endedUnanswered($now)) $this->desk->written($now, 'right_renewed', $now->state, $by);
    }

    /** انتهى حقُّه ولم يقل أحدٌ بعدُ إنّه يقرأ من جديد */
    private function endedUnanswered(ConnectAccount $account): bool
    {
        return $this->lineOf($account, static fn ($its) => $its->whereIn('what', ['right_ended', 'right_renewed']))?->what === 'right_ended';
    }

    /** هل يجوز أن يُقرأ منه شيء: مصدرٌ لشركةٍ وليس ممسوكاً */
    private function hasASource(ConnectAccount $account): bool
    {
        return $this->desk->sourcesOf($account)->where('state', ConnectSource::GIVEN)->where('held_back_at', null)->exists();
    }

    /** أين يريده من أعطاه حقّاً: يُقرأ حيث كان شخصٌ قد شغّله، وموقوفاً حيث كان آخرُ قولٍ فيه إيقافاً، وإلا مجرَّباً حتى يُشغّله شخص */
    private function asItWent(ConnectAccount $account): string
    {
        $last = $this->lineOf($account, static fn ($its) => $its->whereIn('what', ['paused', 'resumed'])->orWhere('state_before', ConnectAccount::ACTIVE)->orWhere('state_after', ConnectAccount::ACTIVE));

        return match ($last?->what) {
            null => ConnectAccount::TESTED,
            'paused' => ConnectAccount::PAUSED,
            'resumed' => $this->beforeThePause($account),
            default => ConnectAccount::ACTIVE,
        };
    }

    private function beforeThePause(ConnectAccount $account): string
    {
        return $this->lineOf($account, static fn ($its) => $its->where('what', 'paused'))->state_before ?? ConnectAccount::TESTED;
    }

    /** @param  Closure(Builder<ConnectChange>): mixed  $which */
    private function lineOf(ConnectAccount $account, Closure $which): ?ConnectChange
    {
        return ConnectChange::query()->where('connect_account_id', $account->id)->where($which)->latest('id')->first();
    }

    /** يقوله الموصل، أو لم يعد هناك موصلٌ كهذا */
    private function isRetired(ConnectAccount $now): bool
    {
        try {
            $this->desk->manifestOf($now);

            return $this->desk->retired($now) !== null;
        } catch (NotSo) {
            return true;
        }
    }

    private function fresh(ConnectAccount $account): ConnectAccount
    {
        return ConnectAccount::query()->find($account->id) ?? throw NotSo::because('account_gone');
    }

    private static function whyNotAsked(ConnectAccount $account): string
    {
        return match ($account->state) {
            ConnectAccount::PAUSED => 'paused_now',
            ConnectAccount::DISCONNECTED, ConnectAccount::RETIRED => 'account_is_over',
            default => $account->state_why === 'right_beyond' ? 'right_beyond' : 'not_before_a_right',
        };
    }
}
