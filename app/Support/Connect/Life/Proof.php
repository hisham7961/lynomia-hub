<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectEvidence;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Way\Signing;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * **ما يُثبت أنّ الموصلَ يقرأ ما يقول**: صفحةٌ من الحساب نفسِه تُعرض ولا تُحفظ، ثمّ كلمةُ شخصٍ إنّ ما جاء صحيح. والأخيرةُ
 * وحدَها تُكتب إثباتاً، ولا يقولها أحدٌ عن صفحةٍ لم تأتِ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/Proof.php (بلا نسخٍ أخرى من البيان: A-048)
 */
final readonly class Proof
{
    /** كم بعد مجيء الصفحة يجوز أن يُقال إنّها كانت صحيحة */
    public const HOURS = 24;

    /** ما يُسمّى به إعدادٌ حيث يفصل المزوّدُ التجربةَ عن الحقيقيّ */
    private const TRIAL = '/^(?:sandbox|test|testing|trial|staging|demo)$/iD';

    public function __construct(private AccountDesk $desk, private OrderedReport $ordered, private ShownPage $page, private ReadsASource $reader) {}

    /**
     * صفحةٌ واحدةٌ كما يُقرأ الحساب. وحيث يكتب المزوّدُ تقريراً أوّلاً لم يأتِ شيءٌ بعد ولا يُثبت شيء: يُحفظ أين يقف
     * التقرير، فمن جرّب ثانيةً سأل عنه ولم يطلب آخر.
     *
     * @return array<string, mixed> كما يقولها {@see ShownPage}، ومعها مصدرُها
     *
     * @throws Refused
     */
    public function onePage(ConnectAccount $account, ?ConnectSource $source, ?string $dataset): array
    {
        $manifest = $this->desk->manifestOf($account);
        $source ??= $this->sourceOf($account);
        if ($source?->state !== ConnectSource::GIVEN) throw NotSo::because('needs_a_source');
        if ($source->held_back_at !== null) throw NotSo::because($source->held_back_why === ConnectSource::WHOSE_NOT_TOLD ? 'say_whose_it_is' : 'look_for_sources_first');
        $dataset ??= $this->datasetOf($source, $manifest);
        if (! isset($manifest->datasets[$dataset])) throw NotSo::because('no_such_dataset');

        $its = [(string) $account->id, (string) $source->id, $dataset, $manifest->digest(), Signing::rightOf($account)];
        $cursor = $this->ordered->take(...$its);
        $page = null;

        try {
            foreach ($this->reader->pages($source, $dataset, new Wanted('incremental', since: self::since($manifest, $dataset), cursor: $cursor)) as $page) break;
        } catch (Refused $refused) {
            // حيث لم يُسأل المخزن، أو ليس بعد، ما زال التقريرُ هناك
            if ($refused->mayPass() || $refused->why === Refused::NOT_ASKED) $this->ordered->keep(...[...$its, $cursor]);

            throw $refused;
        }

        if ($page === null) throw new Refused(Refused::NOT_AN_ANSWER, 'ended_without_an_end');
        if ($page->isWaiting) {
            $this->ordered->keep(...[...$its, $page->cursor]);

            throw new Refused(Refused::TOO_FAST, 'report_not_ready');
        }

        return $this->page->of($manifest, $dataset, $page, $source) + ['source' => (string) $source->id];
    }

    /** هل تُعرض صفوفُ صفحةٍ على شخص: حيث المصدرُ للشركة التي تملك الحساب، وهو يقرأ مجالَ هذا النوع فيها */
    public function isShownTo(User $reader, ConnectAccount $account, string $source, string $dataset): bool
    {
        $company = (string) $account->company_id;

        return ConnectSource::query()->where('company_id', $company)->whereKey($source)->exists()
            && FactScope::companies(Datasets::get($dataset)->area, $reader, [$company]) !== [];
    }

    /** لماذا لا يقول أحدٌ بعد الآن إنّ صفحةً كانت صحيحة، أو null: جاءت بنسخةٍ أخرى، أو من زمن، أو من حسابٍ كان حينها غيرَه */
    public function whyOver(ConnectAccount $account, ConnectChange $tested): ?string
    {
        $facts = (array) $tested->facts;

        return match (true) {
            $tested->what !== 'tested' || (string) $tested->connect_account_id !== (string) $account->id => 'nothing_was_read',
            ($facts['manifest'] ?? null) !== $this->desk->manifestOf($account)->digest() => 'read_by_another_version',
            $tested->at === null || $tested->at->lessThanOrEqualTo(now()->subHours(self::HOURS)) => 'page_is_old',
            $this->desk->isAnotherSince($tested) => 'changed_since_it_came',
            default => null,
        };
    }

    /** لماذا لا يقولها هذا الشخص، أو null. من طلبها ورأى صفوفَها يقولها وحده */
    public function whyNotSaidBy(User $by, ConnectAccount $account, ConnectChange $tested): ?string
    {
        $facts = (array) $tested->facts;

        return $this->whyOver($account, $tested) ?? match (true) {
            ($facts['rows'] ?? 0) <= 0 => 'nothing_to_confirm',
            (string) $tested->by !== (string) $by->id || ($facts['is_shown'] ?? false) !== true => 'page_not_seen',
            default => null,
        };
    }

    /** نظر شخصٌ فيما جاء وقال إنّه صحيح. وهو إثباتٌ لهذه النسخة بعينها لا لغيرها */
    public function confirm(ConnectAccount $account, ConnectChange $tested, bool $isTrial, User $by): ConnectEvidence
    {
        $facts = (array) $tested->facts;
        // حسابٌ قال عن نفسه حين جاءت الصفحةُ إنّه تجربةٌ لا تجعله كلمةُ أحدٍ حقيقيّاً
        $kind = $isTrial || ($facts['is_trial'] ?? true) ? ConnectEvidence::SANDBOX : ConnectEvidence::LIVE;
        $evidence = null;

        $this->desk->move($account, null, function (ConnectAccount $now) use ($facts, $tested, $kind, $by, &$evidence): void {
            $why = $this->whyNotSaidBy($by, $now, $tested);
            if ($why !== null) throw NotSo::because($why);
            $manifest = $this->desk->manifestOf($now);
            $evidence = ConnectEvidence::query()->firstOrCreate(
                ['company_id' => (string) $now->company_id, 'connect_account_id' => (string) $now->id, 'manifest_digest' => $manifest->digest(), 'kind' => $kind, 'dataset' => $facts['dataset']],
                ['provider' => $now->provider, 'manifest_version' => $manifest->version, 'rows' => $facts['rows'], 'seen_at' => $tested->at, 'confirmed_by' => (string) $by->id, 'confirmed_at' => now()],
            );
            if ($evidence->wasRecentlyCreated) $this->desk->written($now, 'proof_confirmed', $now->state, $by, ['dataset' => $facts['dataset'], 'kind' => $kind, 'version' => $manifest->version]);
        });

        return $evidence ?? throw NotSo::because('nothing_was_read');
    }

    public static function isATrial(ConnectAccount $account): bool
    {
        return Arr::some((array) $account->settings, static fn (mixed $one): bool => is_string($one) && preg_match(self::TRIAL, $one) === 1);
    }

    /** إلى أيِّ يومٍ تُسأل صفحةُ التجربة: أسبوعٌ، أو أقلُّ حيث لا يعطي المزوّدُ أسبوعاً */
    public static function since(Manifest $manifest, string $dataset): CarbonImmutable
    {
        return CarbonImmutable::now()->subDays(max(0, min(7, $manifest->dataset($dataset)->daysBack - 1)));
    }

    /** ما أُسند إلى شركةٍ وليس ممسوكاً، وشركةُ الحساب أوّلاً: من يجرّبه يجوز أن يرى ما هو لها */
    private function sourceOf(ConnectAccount $account): ?ConnectSource
    {
        $all = $this->desk->sourcesOf($account)->where('state', ConnectSource::GIVEN)->oldest('given_at')->oldest('id')->get();

        return $all->where('held_back_at', null)->sortBy(static fn (ConnectSource $one): int => (string) $one->company_id === (string) $account->company_id ? 0 : 1)->first() ?? $all->first();
    }

    /** ما يُقرأ من قبل، وإلا أوّلُ ما لا كلفةَ لسؤاله ولا يلزمه رقمٌ يُسأل عنه */
    private function datasetOf(ConnectSource $source, Manifest $manifest): string
    {
        $on = ConnectStream::query()->where('connect_source_id', $source->id)->where('is_on', true)->orderBy('id')->pluck('dataset')->all();
        $all = array_keys($manifest->datasets);
        $free = array_filter($all, static fn (string $one): bool => $manifest->costsOf($one) === null && ($manifest->datasets[$one]->by['kind'] ?? null) !== 'numbers');

        return Arr::first(array_intersect($on, $free)) ?? Arr::first($free) ?? $all[0];
    }
}
