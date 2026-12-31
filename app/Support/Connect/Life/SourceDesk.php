<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Reading\FirstLook;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Connect\Said;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **لمن متجرٌ أو حسابُ إعلانٍ أو حسابُ بنك.** لا يقوله إلا شخص، ولشركةٍ يدير حساباتِها.
 *
 * متى قُرئت حقائقُ من صفٍّ لا تتغيّر شركتُه: أُسند إلى أخرى فينتهي ويبدأ آخر، وما قُرئ يبقى لمن قُرئ له. وإن أُسند إلى شركةٍ
 * كان عندها من قبل عاد صفُّه الذي قُرئ فيه حينها، ولو كان من حسابٍ انتهى: المتجرُ نفسُه مرّتين مالٌ يُعدّ مرّتين. وإن أُسند
 * إلى التي هو عندها فهو قولٌ إنّه ما زال هو: هذا ما ينتظره حقٌّ جديدٌ حيث لا يقول المزوّدُ لمن الحساب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/SourceDesk.php
 */
final readonly class SourceDesk
{
    public const AUDIT = 'إسناد مصدر';

    public const AUDIT_ENDED = 'إنهاء إسناد مصدر';

    public function __construct(private Manifests $manifests, private HookDesk $hooks, private StreamDesk $streams) {}

    /**
     * @param  string  $company  الشركةُ التي يُسند إليها
     * @param  string  $zone  بها تُحسب أيّامُه. يؤكّدها شخص، فعليها يقوم رقمُ كلِّ يوم
     * @param  ?string  $currency  حيث لا يقولها المزوّد
     * @param  bool  $isAnother  رأى الشخصُ ما يشبهه وقال إنّه غيرُه
     * @param  ?string  $goesOnFrom  الذي قُرئ من قبلُ وهو هذا نفسُه، بقول الشخص
     *
     * @throws NotSo
     */
    public function give(ConnectSource $source, string $company, string $zone, ?string $currency, User $by, bool $isAnother = false, ?string $goesOnFrom = null): ConnectSource
    {
        if (! FirstLook::isAZone($zone)) throw NotSo::because('zone_missing');
        if ($currency !== null && preg_match('/^[A-Z]{3}$/D', $currency) !== 1) throw NotSo::because('setting_unfit:currency');
        $this->isInReach($by, (string) $source->company_id, $company);

        return $this->inTurn($source, function (ConnectSource $now, ConnectAccount $account) use ($company, $zone, $currency, $by, $isAnother, $goesOnFrom): ConnectSource {
            $was = (string) $now->company_id;
            $isGiven = $now->state === ConnectSource::GIVEN;
            $isSaidAgain = $now->held_back_why === ConnectSource::WHOSE_NOT_TOLD;
            if ($isSaidAgain) $now->update(['held_back_at' => null, 'held_back_why' => null]);

            if ($isGiven && $was === $company) {
                if (! $isSaidAgain) throw NotSo::because('same_company');
                $this->written($now, 'source_given', $by, ['source' => (string) $now->id, 'again' => true]);
                $this->told(self::AUDIT, $now, [$company, (string) $now->held_by], $by);

                return $now;
            }

            // ما قاله المزوّدُ لا يُكتب فوقه. وما كتبه شخصٌ من قبلُ يصحّحه شخص
            $currency = $now->told['currency'] ?? $currency ?? $now->currency;
            $before = $this->isReadOnce($now, $account, $company, $currency, $isAnother, $goesOnFrom);
            $given = ['zone' => $zone, 'currency' => $currency, 'state' => ConnectSource::GIVEN, 'given_at' => now(), 'given_by' => (string) $by->id];
            if ($isGiven) $this->end($now, 'given_elsewhere', $by);

            if ($before !== null) {
                $row = $this->again($before, $now, $given, $by);
            } elseif ($isGiven) {
                $row = ConnectSource::query()->create([...self::same($now), ...$given, 'company_id' => $company, 'live_key' => $now->source_key]);
            } else {
                // صفٌّ لم يُقرأ منه شيءٌ يُقال لمن هو في مكانه
                $now->update([...$given, 'company_id' => $company]);
                $row = $now;
            }

            // حسابٌ كان ينتظر هذا وحدَه لا ينتظر بعده
            ConnectAccount::query()->whereKey($account->id)->where('state_why', 'needs_a_source')->toBase()->update(['state_why' => null]);
            $this->written($row, 'source_given', $by, ['source' => (string) $row->id, 'before' => $row->is($now) ? null : (string) $now->id]);
            $this->told(self::AUDIT, $row, [$company, $was, (string) $row->held_by], $by);

            return $row;
        });
    }

    /** لا يُقرأ منه شيءٌ بعد. ويقف من جديدٍ عند من يملك الحساب، ليُسند إلى من يشاء */
    public function takeBack(ConnectSource $source, User $by): ConnectSource
    {
        $this->isInReach($by, (string) $source->company_id);

        return $this->inTurn($source, function (ConnectSource $now) use ($by): ConnectSource {
            if ($now->state !== ConnectSource::GIVEN) throw NotSo::because('source_is_over');
            $this->end($now, 'given_back', $by);
            ConnectSource::query()->create([...self::same($now), 'company_id' => $now->held_by, 'state' => ConnectSource::FOUND, 'live_key' => $now->source_key]);
            $this->written($now, 'source_given_back', $by, ['source' => (string) $now->id]);
            $this->told(self::AUDIT_ENDED, $now, [(string) $now->company_id, (string) $now->held_by], $by);

            return $now;
        });
    }

    /**
     * قيدٌ في سجلِّ كلِّ شركةٍ يمسّها: لمن هو الآن، ولمن كان، ومن يملك الحساب. ولا يسمّي قيدٌ منها الشركاتِ الأخرى.
     *
     * @internal
     *
     * @param  list<string>  $companies
     */
    public function told(string $action, ConnectSource $source, array $companies, ?User $by): void
    {
        foreach (array_unique($companies) as $company) {
            hub_audit($action, Keepers::MODULE, null, $source->name, [
                'user_id' => $by === null ? null : (string) $by->id, 'company_id' => $company,
                'after' => ['source' => (string) $source->id, 'kind' => Said::of('kind', $source->kind), 'state' => Said::of('source', $source->state), 'key' => $source->source_key],
            ]);
        }
    }

    private function isInReach(User $by, string ...$companies): void
    {
        $companies = array_values(array_unique($companies));
        if (count(Keepers::companies($by, $companies)) !== count($companies)) throw NotSo::because('company_out_of_reach');
    }

    /**
     * حساباتُ المزوّد تُقفل أوّلاً ثمّ المصدر: اثنان يسندان في اللحظة نفسِها يأخذان دورَيهما، فيجد الثاني ما أسنده الأوّل.
     * ومن يغيّر حساباً يقفل بالترتيب نفسِه.
     *
     * @param  Closure(ConnectSource, ConnectAccount): ConnectSource  $do
     */
    private function inTurn(ConnectSource $source, Closure $do): ConnectSource
    {
        // قبل المعاملة: قراءةٌ عاديّةٌ فيها تُثبّت ما يُرى بعدها على MySQL
        $provider = ConnectAccount::query()->whereKey($source->connect_account_id)->value('provider');

        return DB::transaction(static function () use ($source, $provider, $do): ConnectSource {
            $accounts = ConnectAccount::where('provider', $provider)->orderBy('id')->lockForUpdate()->get();
            // مُسنَداً إلى غيرها في هذه الأثناء: ليس ما رآه هذا الشخص
            $now = ConnectSource::where('company_id', $source->company_id)->whereKey($source->id)->lockForUpdate()->first();
            $account = $accounts->firstWhere('id', $source->connect_account_id);
            if ($now === null || $account === null || $now->state === ConnectSource::ENDED) throw NotSo::because('source_is_over');

            return $do($now, $account);
        }, 3);
    }

    /**
     * الشيءُ الواحدُ يُقرأ من حسابٍ واحد: من ثانٍ يكون كلُّ طلبٍ فيه مرّتين. فحيث يسمّي مفتاحُ المزوّد شيئاً واحداً أيّاً كان
     * السائلُ لا يُسنَد الثاني، وحيث لا يفعل يُعرض أوّلاً ما يحمل اسمَه ويُحسب بعملته.
     *
     * @return ?ConnectSource صفُّه حين كان عند هذه الشركة آخرَ مرّة، بكلِّ ما قُرئ منه
     */
    private function isReadOnce(ConnectSource $source, ConnectAccount $account, string $company, ?string $currency, bool $isAnother, ?string $goesOnFrom): ?ConnectSource
    {
        try {
            $isOneEverywhere = $account->origin !== ConnectAccount::FILE && $this->manifests->of($account)->isOneEverywhere() === true;
        } catch (Refused) {
            $isOneEverywhere = false;
        }

        // في الشركات كلِّها: المفتاحُ عند المزوّد واحدٌ لها جميعاً. وما يُسمّى للقارئ يُفحص حيث يُعرض
        $others = ConnectSource::where('state', ConnectSource::GIVEN)->where('kind', $source->kind)->where('connect_account_id', '<>', $account->id)
            ->whereIn('connect_account_id', ConnectAccount::query()->select('id')->where('provider', $account->provider))->orderBy('given_at')->orderBy('id')->get();
        $isTheSame = static fn (ConnectSource $one): bool => $one->source_key === $source->source_key;
        $isAlike = static fn (ConnectSource $one): bool => mb_strtolower(trim($one->name)) === mb_strtolower(trim($source->name)) && ($one->currency === $currency || $one->currency === null || $currency === null);
        if ($isOneEverywhere) self::unless($others->filter($isTheSame), 'read_already');
        elseif (! $isAnother) self::unless($others->filter($isAlike), 'looks_like_one');

        $before = $this->before($source, $account, $company);
        // حيث يسمّيه المفتاحُ أينما سُئل: صفُّه الذي قُرئ، ولو من حسابٍ آخر، وإلا فصفُّه من هذا الحساب
        if ($isOneEverywhere) return $before->first($isTheSame);

        $isOfThis = static fn (ConnectSource $one): bool => (string) $one->connect_account_id === (string) $account->id;
        $its = $before->first(static fn (ConnectSource $one): bool => $isOfThis($one) && $isTheSame($one));
        if ($isAnother || $its?->getAttribute('read_at') !== null) return $its;

        // لم يُقرأ منه شيءٌ من هذا الحساب. فهل هو الذي قُرئ من حسابٍ آخر؟ لا يعرفه إلا شخص
        $was = $before->filter(static fn (ConnectSource $one): bool => ! $isOfThis($one) && ($isTheSame($one) || $isAlike($one)));
        $chosen = $goesOnFrom === null ? null : $was->first(static fn (ConnectSource $one): bool => (string) $one->id === $goesOnFrom);
        if ($chosen === null) self::unless($was, 'was_read_before');

        return $chosen ?? $its;
    }

    /** @param  Collection<int, ConnectSource>  $those */
    private static function unless(Collection $those, string $problem): void
    {
        if ($those->isNotEmpty()) throw new NotSo([$problem], array_values($those->map(static fn (ConnectSource $one): string => (string) $one->id)->all()));
    }

    /**
     * ما كان عند هذه الشركة من هذا المزوّد ولم يعد: من الحساب نفسِه كلُّه، ومن غيره ما قُرئ منه شيء.
     *
     * والذي قُرئ آخراً أوّلاً، ثمّ الذي أُسند آخراً. ولا قرعةَ بين صفّين قُرئا للشيء الواحد: الذي قُرئ هو الذي يستمرّ
     * دائماً فلا يصيران اثنين، والمعرّفُ في آخر الترتيب ليثبت ما يُعرض على شخصٍ لا ليختار.
     *
     * @return Collection<int, ConnectSource>
     */
    private function before(ConnectSource $now, ConnectAccount $account, string $company): Collection
    {
        $read = ConnectStream::query()->selectRaw('max(asked_at)')->whereColumn('connect_streams.connect_source_id', 'connect_sources.id');

        return ConnectSource::where('company_id', $company)->where('kind', $now->kind)->where('state', ConnectSource::ENDED)->where('given_at', '<>', null)
            ->whereIn('connect_account_id', ConnectAccount::query()->select('id')->where('provider', $account->provider)->where('origin', $account->origin))
            ->where(static fn ($either) => $either->where('connect_account_id', $account->id)
                ->orWhereExists(static fn ($asked) => $asked->from('connect_streams')->whereColumn('connect_streams.connect_source_id', 'connect_sources.id')->where('asked_at', '<>', null)))
            ->select('connect_sources.*')->selectSub($read, 'read_at')
            ->orderByDesc('read_at')->orderByDesc('given_at')->orderByDesc('id')->lockForUpdate()->get();
    }

    /**
     * يستمرّ من حيث انتهى، بالحساب الذي يُقرأ به الآن. وحيث تُقال أيّامُه أو عملتُه أو ضريبتُه الآن بغير ما كانت يُقرأ كلُّه
     * من جديدٍ ويُصحَّح به القائم: يختار شخصٌ ثانيةً ما يُقرأ.
     *
     * @param  array<string, mixed>  $given
     */
    private function again(ConnectSource $before, ConnectSource $now, array $given, User $by): ConnectSource
    {
        if ($now->state !== ConnectSource::ENDED) $this->end($now, 'given_again', $by);
        // الكلمةُ التي كان ينتظرها هي إسنادُه
        $free = $before->held_back_why === ConnectSource::WHOSE_NOT_TOLD ? ['held_back_at' => null, 'held_back_why' => null] : [];
        $before->update([...self::same($now), ...$given, 'live_key' => $now->source_key, 'currency' => $given['currency'] ?? $before->currency, 'is_tax_inside' => $now->is_tax_inside ?? $before->is_tax_inside,
            'held_before' => [...(array) $before->held_before, ['from' => (string) $before->given_at?->toIso8601String(), 'until' => (string) $before->ended_at?->toIso8601String()]],
            'ended_at' => null, 'ended_by' => null, 'ended_why' => null, ...$free]);

        if ($before->wasChanged(['zone', 'currency', 'is_tax_inside'])) $this->streams->startAnew($before);

        return $before;
    }

    private function end(ConnectSource $source, string $why, User $by): void
    {
        $source->update(['state' => ConnectSource::ENDED, 'live_key' => null, 'ended_at' => now(), 'ended_by' => (string) $by->id, 'ended_why' => $why]);
        $this->hooks->endWith([(string) $source->id], $by);
    }

    /** @return array<string, mixed> ما هو نفسُه أينما وقف. وسجلُّ Hub الذي يمثّله يخصّ شركتَه فلا ينتقل */
    private static function same(ConnectSource $source): array
    {
        return $source->only(['connect_account_id', 'held_by', 'kind', 'source_key', 'name', 'currency', 'zone', 'is_tax_inside', 'told', 'seen_at', 'held_back_at', 'held_back_why']);
    }

    /**
     * السطرُ يقف مع الحساب، فشركتُه التي تملكه، ولا يسمّي غيرَها.
     *
     * @param  array<string, mixed>  $facts
     */
    private function written(ConnectSource $source, string $what, User $by, array $facts): void
    {
        $state = (string) ConnectAccount::query()->whereKey($source->connect_account_id)->value('state');
        ConnectChange::query()->create(['company_id' => (string) $source->held_by, 'connect_account_id' => (string) $source->connect_account_id, 'what' => $what, 'state_before' => $state, 'state_after' => $state, 'facts' => array_filter($facts), 'by' => (string) $by->id, 'at' => now()]);
    }
}
