<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Reading\FirstLook;
use App\Support\Connect\Reading\FoundSource;
use App\Support\Connect\Said;
use App\Support\Connect\Way\Breakers;
use App\Support\Connect\Way\Consent;
use App\Support\Connect\Way\Rights;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * **الحسابُ من أوّل كلمةٍ عنه إلى حقِّ قراءته**: يوصف، ويُعطى حقَّه، ويُنظر فيما فيه. أمّا تجربتُه وتشغيلُه وإيقافُه
 * وفصلُه ففي {@see Moves}، وكلُّها تمرّ من {@see self::move()}.
 *
 * ما يُسأل عنه المزوّدُ يُسأل قبل أن يُقفل صفّ: لا ينتظر أحدٌ وراء قفلٍ حتى يجيب.
 * ومن يناديه يسأل {@see Keepers} أوّلاً: لا يفحص هنا حقَّ الشخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/AccountDesk.php
 */
final readonly class AccountDesk
{
    /** ما تغيّر بعينه في `after.what` */
    public const AUDIT = 'تغيير حساب مصدر';

    public const AUDIT_RIGHT = 'صلاحية حساب مصدر';

    private const OF_THE_RIGHT = ['secret_given', 'secret_taken_back', 'right_ended', 'right_too_wide', 'right_beyond', 'rights_allowed', 'right_renewed'];

    public function __construct(private Manifests $manifests, private FirstLook $look, private Consent $consent, private HostDesk $hosts) {}

    /** @param  array<array-key, mixed>  $settings */
    public function draft(string $company, string $provider, string $name, array $settings, User $by, string $origin = ConnectAccount::SHIPPED): ConnectAccount
    {
        $manifest = $this->manifests->newest($origin, $provider, $company);
        if ($manifest === null || $manifest->whyRetired() !== null) throw NotSo::because('unknown_provider');

        $settings = WhatWasTyped::withoutTheEmpty($manifest, $settings);
        self::held(WhatWasTyped::unfit($manifest, $settings));
        $state = WhatWasTyped::missing($manifest, $settings) === [] ? ConnectAccount::VALIDATED : ConnectAccount::DRAFT;

        return DB::transaction(function () use ($company, $manifest, $origin, $name, $settings, $state, $by): ConnectAccount {
            $account = ConnectAccount::query()->create([
                'company_id' => $company, 'provider' => $manifest->key, 'origin' => $origin, 'manifest_version' => $manifest->version, 'name' => self::nameOf($name),
                'settings' => $settings, 'state' => $state, 'state_at' => now(), 'state_by' => (string) $by->id, 'created_by' => (string) $by->id,
            ]);
            $this->written($account, 'drafted', null, $by, ['settings' => array_map(strval(...), array_keys($settings))]);
            if ($state !== ConnectAccount::DRAFT) $this->hosts->askForThoseOf($account, $manifest, $by);

            return $account;
        });
    }

    /**
     * اسمُه وما كُتب له. الحقُّ أُعطي للمكان الذي كُتب: بمتجرٍ آخر أو خادمٍ آخر ينتهي، وإلا رآه من يقف هناك. وما وُجد في
     * الأوّل لا يُعرف أنّه في الثاني، فلا يُقرأ منه شيءٌ حتى يُرى.
     *
     * @param  array<array-key, mixed>|null  $settings  كلُّها، وnull حيث تبقى
     */
    public function change(ConnectAccount $account, ?string $name, ?array $settings, int $seen, User $by): ConnectAccount
    {
        $manifest = $this->manifestOf($account);
        if ($settings !== null) {
            $settings = WhatWasTyped::withoutTheEmpty($manifest, $settings);
            self::held(WhatWasTyped::unfit($manifest, $settings));
        }

        return $this->move($account, $seen, function (ConnectAccount $now) use ($manifest, $name, $settings, $by): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            $before = $now->state;
            $was = (array) $now->settings;
            $now->name = $name === null ? $now->name : self::nameOf($name);

            // ترتيبُ المفاتيح ليس تغييراً
            if ($settings === null || $settings == $was) {
                if ($now->isDirty('name')) $this->written($now, 'renamed', $before, $by);

                return;
            }

            $now->settings = $settings;
            $ended = $this->endSecrets($now, 'settings_changed', $by);
            $this->holdBack($now);
            $isWhole = WhatWasTyped::missing($manifest, $settings) === [];
            $this->into($now, $isWhole ? ConnectAccount::VALIDATED : ConnectAccount::DRAFT, null, $by);
            [$now->failing_since, $now->failing_why, $now->answered_at, $now->proven_at] = [null, null, null, null];
            $changed = array_keys(array_filter($settings + $was, static fn (mixed $_, string $key): bool => ($settings[$key] ?? null) !== ($was[$key] ?? null), ARRAY_FILTER_USE_BOTH));
            $this->written($now, 'settings_changed', $before, $by, ['settings' => $changed, 'secrets_ended' => $ended]);
            if ($isWhole) $this->hosts->askForThoseOf($now, $manifest, $by);
        });
    }

    /**
     * حقُّ القراءة كما أُلصق. يدخل ولا يعود.
     *
     * @param  array<array-key, mixed>  $secrets  بالمفتاح الذي يسمّيه البيان، وما تُرك يبقى كما هو
     */
    public function giveSecrets(ConnectAccount $account, #[SensitiveParameter] array $secrets, ?CarbonImmutable $endsAt, int $seen, User $by): ConnectAccount
    {
        $manifest = $this->manifestOf($account);
        $given = [];
        foreach ($secrets as $key => $value) {
            if (! in_array($key, $manifest->secrets(), true)) throw NotSo::because('no_such_secret');
            $value = is_string($value) ? trim($value) : '';
            if (! WhatWasTyped::isASecret($value)) throw NotSo::because("secret_unfit:{$key}");
            $given[$key] = $value;
        }
        if ($given === []) throw NotSo::because('secret_unfit');
        if ($endsAt?->isPast() === true) throw NotSo::because('ends_in_the_past');

        return $this->kept($account, $manifest, $given, null, null, $endsAt, $seen, $by);
    }

    /** الصفحةُ التي يعود إليها كلُّ مزوّد، كما تُكتب عنده */
    public static function wayBack(): string
    {
        return Consent::wayBack();
    }

    /** إلى أين يذهب شخصٌ ليعطي الحقَّ على صفحة المزوّد نفسِه */
    public function consentPage(ConnectAccount $account, User $by): string
    {
        $manifest = $this->manifestOf($account);
        self::held($account->isOver() ? ['account_is_over'] : WhatWasTyped::missing($manifest, (array) $account->settings));

        try {
            return $this->consent->begin($account, $manifest, $by);
        } catch (Refused $refused) {
            // لا ينقص هنا إلا رقمُ التطبيق وسرُّه
            throw $refused->detail === 'no_right' ? NotSo::because('secrets_of_the_application_first') : NotSo::of($refused);
        }
    }

    /** عاد منها */
    public function consented(ConnectAccount $account, string $state, #[SensitiveParameter] ?string $code, User $by): ConnectAccount
    {
        $manifest = $this->manifestOf($account);
        try {
            $got = $this->consent->end($account, $manifest, $by, $state, $code);
        } catch (Refused $refused) {
            throw NotSo::of($refused);
        }
        $short = $got['told']['token'] ?? null;
        $given = array_intersect_key($got['told'], array_flip($manifest->secrets()));
        if ($given === [] && $short === null) throw NotSo::because('consent_gave_nothing');

        return $this->kept($account, $manifest, $given, $short === null ? null : [$short, CarbonImmutable::now()->addSeconds($got['lasts'] ?? 3_000)], $got['scopes'], null, null, $by);
    }

    /** لا يُقرأ به شيءٌ من هذه اللحظة، وختمُه يُمحى ولا يُشطب فقط */
    public function takeBackSecrets(ConnectAccount $account, User $by): ConnectAccount
    {
        return $this->move($account, null, function (ConnectAccount $now) use ($by): void {
            $before = $now->state;
            $ended = $this->endSecrets($now, 'taken_back', $by);
            if ($ended === []) return;
            if (! in_array($now->state, [ConnectAccount::DRAFT, ...ConnectAccount::OVER], true)) $this->into($now, ConnectAccount::NEEDS_AUTHORITY, 'taken_back', $by);
            $this->written($now, 'secret_taken_back', $before, $by, ['secrets' => $ended]);
        });
    }

    /**
     * ما في الحساب، يُسأل الآن. وأوّلُه إلى أين يبلغ الحقُّ حيث يقول المزوّد: حقٌّ يستطيع أن يكتب يوقف الحسابَ حتى
     * يُضيَّق، ولو لم يكن هنا ما يكتب به.
     *
     * وما وُجد يخصّ الإعداداتِ والحقَّ اللذين سُئل بهما: إن تغيّرا والمزوّدُ يجيب فلا يقول شيئاً.
     *
     * @return array{account: ConnectAccount, name: ?string, reach: array{told: list<string>|null, missing: list<string>, too_wide: list<string>}, found: int, elsewhere: int}
     */
    public function findSources(ConnectAccount $account, User $by): array
    {
        $manifest = $this->manifestOf($account);
        $asked = ConnectAccount::query()->find($account->id) ?? throw NotSo::because('account_gone');
        if ($asked->isOver()) throw NotSo::because('account_is_over');

        try {
            $told = $this->withoutARight($asked, $this->look->rights($asked));
            $tooWide = Rights::tooWide($manifest, $told);
            $name = $tooWide === [] ? $this->look->name($asked) : null;
            $sources = $tooWide === [] ? $this->look->sources($asked) : [];
            // بعضُهم لا يقول إلى أين يبلغ الحقُّ إلا حين يعطيه
            $isToldNow = $told !== null;
            $told ??= $this->toldWithIt($asked);
            $tooWide = Rights::tooWide($manifest, $told);
        } catch (Refused $refused) {
            throw NotSo::of($refused);
        }

        $elsewhere = 0;
        $now = $this->move($asked, $asked->lock_version, function (ConnectAccount $now) use ($manifest, $told, $isToldNow, $tooWide, $sources, $by, &$elsewhere): void {
            $before = $now->state;
            if ($isToldNow) $this->standing($now)->update(['scopes' => json_encode($told)]);

            if ($tooWide !== []) {
                $this->into($now, ConnectAccount::NEEDS_AUTHORITY, 'right_too_wide', null);
                $this->written($now, 'right_too_wide', $before, $by, ['rights' => $tooWide]);

                return;
            }
            if ($this->stopsFor($now, $manifest, $told, $before, $by)) return;

            $elsewhere = $this->seen($now, $sources, $manifest->tellsWhoseItIs(), $by);
            $this->written($now, 'sources_looked_for', $before, $by, ['found' => count($sources)]);
        });

        return ['account' => $now, 'name' => $name, 'reach' => ['told' => $told, 'missing' => Rights::missing($manifest, $told), 'too_wide' => $tooWide], 'found' => count($sources), 'elsewhere' => $elsewhere];
    }

    /** قال المزوّدُ إنّ الحقَّ انتهى. يقوله من يقرأ، ولا يعطي غيرَه إلا شخص */
    public function rightEnded(ConnectAccount $account, string $why = Refused::AUTHORITY_ENDED): ConnectAccount
    {
        return $this->move($account, null, function (ConnectAccount $now) use ($why): void {
            if (! in_array($now->state, [ConnectAccount::AUTHORISED, ConnectAccount::TESTED, ConnectAccount::ACTIVE], true)) return;
            $before = $now->state;
            $this->into($now, ConnectAccount::NEEDS_AUTHORITY, $why, null);
            $this->written($now, 'right_ended', $before, null, ['why' => $why]);
        });
    }

    /** هل جاءت بعد هذا السطر إعداداتٌ أخرى أو حقٌّ آخر: ما رُئي قبلها لا يقول شيئاً عمّا بعدها */
    public function isAnotherSince(ConnectChange $line): bool
    {
        return ConnectChange::query()->where('connect_account_id', $line->connect_account_id)->where('id', '>', $line->id)->whereIn('what', ['settings_changed', 'secret_given'])->exists();
    }

    /**
     * تغييرٌ واحدٌ لحسابٍ واحد: صفُّه مقفل، والنسخةُ التي رآها الشخصُ تُقارَن، والتاليةُ تُكتب.
     *
     * @param  ?int  $seen  null حيث لم يُكتب شيءٌ فوق ما رُئي من قبل
     * @param  Closure(ConnectAccount): void  $change
     */
    public function move(ConnectAccount $account, ?int $seen, Closure $change): ConnectAccount
    {
        return DB::transaction(static function () use ($account, $seen, $change): ConnectAccount {
            $now = ConnectAccount::whereKey($account->id)->lockForUpdate()->first() ?? throw NotSo::because('account_gone');
            if ($seen !== null && $seen !== $now->lock_version) throw NotSo::because('changed_meanwhile');

            $change($now);

            if (in_array($now->getOriginal('state'), ConnectAccount::OVER, true) && ! $now->isOver()) throw NotSo::because('account_is_over');
            if ($now->isDirty()) {
                if (! $now->isDirty('lock_version')) $now->lock_version++;
                $now->save();
            }

            return $now;
        });
    }

    /**
     * @internal لمن يغيّر حساباً داخل {@see self::move()}
     *
     * @param  list<string>|null  $keys  null لها كلِّها
     * @return list<string> ما كان أعطاه شخص
     */
    public function endSecrets(ConnectAccount $account, string $why, User $by, ?array $keys = null): array
    {
        $ended = [];
        foreach ($this->standing($account)->oldest('id')->get() as $one) {
            if ($keys !== null && ! in_array($one->key, $keys, true)) continue;
            $one->update(['sealed' => null, 'ended_at' => now(), 'ended_by' => (string) $by->id, 'ended_why' => $why]);
            if ($one->key !== ConnectSecret::SHORT) $ended[] = (string) $one->key;
        }

        return $ended;
    }

    /**
     * ما في الحساب الآن، ومنه ما أُسند إلى شركةٍ أخرى: من يملك الحسابَ يقرّر هنا.
     *
     * @internal
     *
     * @return Builder<ConnectSource>
     */
    public function sourcesOf(ConnectAccount $account): Builder
    {
        return ConnectSource::query()->where('held_by', $account->company_id)->where('connect_account_id', $account->id)->where('state', '<>', ConnectSource::ENDED);
    }

    /** @internal داخل {@see self::move()} */
    public function into(ConnectAccount $account, string $state, ?string $why, ?User $by): void
    {
        $account->fill(['state' => $state, 'state_why' => $why, 'state_at' => now(), 'state_by' => $by === null ? null : (string) $by->id]);
    }

    /**
     * سطرٌ في تاريخ الحساب، وقيدٌ في سجلِّ التدقيق. رموزٌ وأعدادٌ وأسماءُ حقول، ولا سرَّ.
     *
     * @internal داخل {@see self::move()}
     *
     * @param  array<string, mixed>  $facts
     */
    public function written(ConnectAccount $account, string $what, ?string $before, ?User $by, array $facts = []): ConnectChange
    {
        hub_audit(in_array($what, self::OF_THE_RIGHT, true) ? self::AUDIT_RIGHT : self::AUDIT, Keepers::MODULE, null, $account->name, [
            'user_id' => $by === null ? null : (string) $by->id, 'company_id' => (string) $account->company_id,
            'after' => ['what' => Said::of('changes', $what), 'account' => (string) $account->id, 'provider' => $account->provider, 'state' => $account->state] + $facts,
        ]);

        return ConnectChange::query()->create([
            'company_id' => (string) $account->company_id, 'connect_account_id' => (string) $account->id, 'what' => $what, 'state_before' => $before, 'state_after' => $account->state,
            'facts' => $facts, 'by' => $by === null ? null : (string) $by->id, 'at' => now(),
        ]);
    }

    /** ما يقول إنّ موصلَه لم يعد يُصان، أو null */
    public function retired(ConnectAccount $account): ?Manifest
    {
        return $this->manifests->retired($account);
    }

    public function manifestOf(ConnectAccount $account): Manifest
    {
        try {
            return $this->manifests->of($account);
        } catch (Refused $refused) {
            throw NotSo::of($refused);
        }
    }

    /** @return list<string>|null ما قيل مع الحقّ القائم حين أُعطي، أو null حيث لم يُقل شيء */
    private function toldWithIt(ConnectAccount $account): ?array
    {
        $all = $this->standing($account)->whereNotNull('scopes')->orderBy('id')->get()->pluck('scopes')->all();

        return $all === [] ? null : array_values(array_unique(array_merge(...$all)));
    }

    /**
     * ما يقوله المزوّدُ عن الحقّ يُعرض ويُكتب. فإن أعاد أحدُهم الحقَّ نفسَه تُرك.
     *
     * @param  list<string>|null  $told
     * @return list<string>|null
     */
    private function withoutARight(ConnectAccount $account, ?array $told): ?array
    {
        if ($told === null) return null;
        $held = $this->standing($account)->get()->pluck('sealed')->filter()->all();

        return array_values(array_filter($told, static fn (string $one): bool => ! Arr::some($held, static fn (string $secret): bool => stripos($one, $secret) !== false)));
    }

    /**
     * @param  array<string, string>  $given
     * @param  array{0: string, 1: CarbonImmutable}|null  $short
     * @param  list<string>|null  $scopes
     */
    private function kept(ConnectAccount $account, Manifest $manifest, #[SensitiveParameter] array $given, #[SensitiveParameter] ?array $short, ?array $scopes, ?CarbonImmutable $endsAt, ?int $seen, User $by): ConnectAccount
    {
        $now = $this->move($account, $seen, function (ConnectAccount $now) use ($manifest, $given, $short, $scopes, $endsAt, $by): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            self::held(WhatWasTyped::missing($manifest, (array) $now->settings));
            $before = $now->state;

            // حقٌّ آخرُ قد يكون لحسابٍ آخرَ عند المزوّد نفسِه، والحقُّ نفسُه إن أُعيد ليس كذلك. وحسابٌ أُوقف لسعة حقّه لا
            // يُعرف أضاق الآن، فيُنظر فيه أوّلاً.
            $wasStopped = $before === ConnectAccount::NEEDS_AUTHORITY && in_array($now->state_why, ['right_too_wide', 'right_beyond'], true);
            $was = $this->standing($now)->get()->pluck('sealed', 'key');
            if ($wasStopped || Arr::some($given, static fn (string $value, string $key): bool => $was->get($key) !== $value)) {
                $this->holdBack($now);
                $now->proven_at = null;
            }

            // القصيرُ أُخذ بالقديم فيذهب معه
            $this->endSecrets($now, 'replaced', $by, [...array_keys($given), ConnectSecret::SHORT]);
            foreach ($given as $key => $value) $this->keep($now, $key, $value, $scopes, $endsAt, $by);
            if ($short !== null) $this->keep($now, ConnectSecret::SHORT, $short[0], $scopes, $short[1], $by);

            if (! self::lacksARight($now, $manifest) && in_array($now->state, [ConnectAccount::DRAFT, ConnectAccount::VALIDATED, ConnectAccount::NEEDS_AUTHORITY], true)) {
                $this->into($now, ConnectAccount::AUTHORISED, null, $by);
            }
            // ما فشل لنقص الحقّ لا يُعرف أنّه يفشل بهذا. وكلُّ فشلٍ آخرَ يبقى حتى يقول جوابٌ غيرَه
            if (in_array($now->failing_why, [Refused::AUTHORITY_ENDED, Refused::NOT_ALLOWED], true)) [$now->failing_since, $now->failing_why] = [null, null];

            $this->written($now, 'secret_given', $before, $by, ['secrets' => array_keys($given)]);
            $this->stopsFor($now, $manifest, $scopes, $now->state, $by);
            // شخصان والصفحةُ نفسُها مفتوحة: يُقال للثاني، ولو بدا صفُّ الحساب كما كان
            $now->lock_version++;
        });
        Breakers::of($now)->recordSuccess();

        return $now;
    }

    /** هل ينقصه ممّا يطلبه البيانُ شيء */
    public static function lacksARight(ConnectAccount $account, Manifest $manifest): bool
    {
        $held = ConnectSecret::query()->where('connect_account_id', $account->id)->where('ended_at', null)->pluck('key')->all();
        $needed = array_column(array_filter((array) ($manifest->auth['secrets'] ?? []), static fn (array $one): bool => ! ($one['optional'] ?? false)), 'key');

        return array_diff($needed, $held) !== [];
    }

    /**
     * حقٌّ يبلغ أبعدَ ممّا وافق عليه شخصٌ ليس حقّاً بعد، ولو لم يكن فيه ما يكتب. وما يقوله المزوّدُ أوّلَ مرّةٍ هو ما أعطاه
     * الشخصُ الآن.
     *
     * @param  list<string>|null  $told
     */
    private function stopsFor(ConnectAccount $now, Manifest $manifest, ?array $told, string $before, User $by): bool
    {
        if ($told === null) return false;
        $now->rights_allowed ??= $told;
        $more = Rights::beyond($manifest, $told, $now->rights_allowed);
        if ($more === []) return false;
        $this->into($now, ConnectAccount::NEEDS_AUTHORITY, 'right_beyond', null);
        $this->written($now, 'right_beyond', $before, $by, ['rights' => $more]);

        return true;
    }

    /** @param  list<string>|null  $scopes */
    private function keep(ConnectAccount $account, string $key, #[SensitiveParameter] string $value, ?array $scopes, ?CarbonImmutable $endsAt, User $by): void
    {
        ConnectSecret::query()->create([
            'company_id' => (string) $account->company_id, 'connect_account_id' => (string) $account->id, 'key' => $key, 'sealed' => $value, 'scopes' => $scopes,
            'ends_at' => $endsAt, 'given_at' => now(), 'given_by' => (string) $by->id,
        ]);
    }

    /**
     * ما وُجد يُكتب ولا يُسند إلى أحد، وما كان ممسوكاً يُطلق حيث رُئي من جديد. وما أسنده شخصٌ إلى شركةٍ يحفظ منطقتَه وعملتَه
     * وهل الضريبةُ في مبالغه: بها قُرئت حقائقُه.
     *
     * @param  list<FoundSource>  $found
     * @param  bool  $isProof  هل يقول الجوابُ لمن الحساب. وإلا انتظر الممسوكُ شخصاً
     * @return int كم منها عند شركاتٍ أخرى
     */
    private function seen(ConnectAccount $account, array $found, bool $isProof, User $by): int
    {
        $holder = (string) $account->company_id;
        $its = $this->sourcesOf($account);
        $its->lockForUpdate();
        $mine = $its->get()->keyBy('source_key');
        $elsewhere = 0;

        foreach ($found as $one) {
            $says = array_filter(['currency' => $one->currency, 'zone' => $one->zone, 'is_tax_inside' => $one->isTaxInside], static fn (mixed $value): bool => $value !== null);
            $told = array_diff_key($says, ['zone' => 1]);
            $row = $mine->pull($one->key);

            if ($row === null) {
                // ما أُسند في هذه اللحظة نفسِها يتخطّاه الفريدُ في القاعدة
                $elsewhere += 1 - ConnectSource::query()->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'company_id' => $holder, 'held_by' => $holder, 'connect_account_id' => (string) $account->id, 'kind' => $one->kind, 'source_key' => $one->key, 'live_key' => $one->key,
                    'name' => mb_substr($one->name, 0, 160), 'currency' => $one->currency, 'zone' => $one->zone ?? '', 'is_tax_inside' => $one->isTaxInside, ...(hub_has_col('connect_sources', 'told') ? ['told' => $says === [] ? null : json_encode($says)] : []), 'state' => ConnectSource::FOUND,
                    'seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);

                continue;
            }

            $elsewhere += (string) $row->company_id === $holder ? 0 : 1;
            $isGiven = $row->state === ConnectSource::GIVEN;
            $other = $isGiven ? array_filter($told, static fn (mixed $value, string $field): bool => $row->{$field} !== null && $row->{$field} !== $value, ARRAY_FILTER_USE_BOTH) : [];
            if ($other !== []) $this->written($account, 'source_says_otherwise', $account->state, $by, ['source' => (string) $row->id, 'told' => $other, 'kept' => $row->only(array_keys($other))]);

            // مبالغُه بالأخرى من الآن. لو قُرئت لقيلت بالتي كانت
            $why = match (true) {
                isset($other['currency']) => ConnectSource::IN_ANOTHER_CURRENCY,
                $isGiven && ! $isProof && $row->held_back_at !== null => ConnectSource::WHOSE_NOT_TOLD,
                default => null,
            };
            $row->update([
                'name' => mb_substr($one->name, 0, 160), ...array_diff_key($told, $other), ...(! $isGiven && $one->zone !== null ? ['zone' => $one->zone] : []), 'told' => $says === [] ? null : $says, 'seen_at' => now(),
                'held_back_at' => $why === null ? null : ($row->held_back_at ?? now()), 'held_back_why' => $why,
            ]);
        }

        // عُرض مرّةً ولم يُسنَد ولم يعد هناك: ينتهي. والمُسنَدُ يبقى حتى يُنهيه شخصٌ ولا يُقرأ
        foreach ($mine as $row) {
            $row->update($row->state === ConnectSource::FOUND
                ? ['state' => ConnectSource::ENDED, 'live_key' => null, 'ended_at' => now(), 'ended_why' => ConnectSource::NOT_THERE]
                : ['held_back_at' => $row->held_back_at ?? now(), 'held_back_why' => ConnectSource::NOT_THERE]);
        }

        return $elsewhere;
    }

    /** بإعداداتٍ أخرى أو حقٍّ آخر لا يُعرف أنّ المصدرَ ما زال الذي أسنده شخص */
    private function holdBack(ConnectAccount $account): void
    {
        $this->sourcesOf($account)->update(['held_back_at' => now(), 'held_back_why' => ConnectSource::NOT_SEEN_AGAIN]);
    }

    /** @return Builder<ConnectSecret> حقُّه القائم */
    private function standing(ConnectAccount $account): Builder
    {
        return ConnectSecret::query()->where('connect_account_id', $account->id)->where('ended_at', null);
    }

    private static function nameOf(string $name): string
    {
        $name = trim($name);

        return $name === '' ? throw NotSo::because('name_missing') : hub_fit($name, 160);
    }

    /** @param  list<string>  $problems */
    private static function held(array $problems): void
    {
        if ($problems !== []) throw new NotSo($problems);
    }
}
