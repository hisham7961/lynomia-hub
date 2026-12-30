<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectEvidence;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\User;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\HostDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\Moves;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Proof;
use App\Support\Connect\Life\Spending;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Runs\AccountHealth;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Words;
use Brick\Math\BigDecimal;

/**
 * صفحةُ حسابٍ واحد لمن يراها: الطريقُ إليه، وكيف يُقرأ، وما فيه ولمن، والحقُّ الذي يحمله (يُقال إنّه موجودٌ ومتى ينتهي،
 * ولا يُقال ما هو)، وما يجوز فعلُه به الآن. والجوازُ يُسأل ثانيةً حين يُفعل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Resources/Enterprise/{ConnectAccountResource,LifeOfAnAccount}.php
 */
final readonly class AccountPage
{
    /** حقٌّ ينتهي في هذه الأيّام يُقال، وما زال تجديدُه لا يفوّت يوماً */
    public const SOON = 30;

    public function __construct(private AccountDesk $desk, private Moves $moves, private Proof $proof, private Spending $spending, private HostDesk $hosts, private Steps $steps, private AccountHealth $health) {}

    /** @return array<string, mixed> */
    public function of(ConnectAccount $account, User $reader): array
    {
        $manifest = $this->manifestOf($account);
        $mayManage = Keepers::holds($reader, (string) $account->company_id);
        $secrets = ConnectSecret::where('connect_account_id', $account->id)->where('ended_at', null)->get();
        $changes = ConnectChange::where('connect_account_id', $account->id)->latest('id')->limit(20)->get();
        $proofs = ConnectEvidence::where('connect_account_id', $account->id)->latest('id')->limit(20)->get();
        $storages = $mayManage ? ConnectStorage::where('connect_account_id', $account->id)->latest('id')->get() : collect();
        $budgets = ConnectBudget::where('connect_account_id', $account->id)->latest('id')->limit(10)->get();
        $hosts = $manifest === null ? [] : $this->hosts->of($account, $manifest);
        $people = People::of([...array_column($hosts, 'asked_by'), ...$secrets->pluck('given_by'), ...$changes->pluck('by'), ...$proofs->pluck('confirmed_by'), ...$storages->pluck('decided_by'), ...$budgets->pluck('proposed_by'), ...$budgets->pluck('decided_by'), $account->created_by]);
        $may = $mayManage ? $this->may($account, $manifest, $secrets->isNotEmpty()) : [];
        $sources = $this->sources($account, $reader, $mayManage);
        $tested = $mayManage && $manifest !== null && ! $account->isOver() ? $this->tested($account, $reader) : null;
        $retired = $this->desk->retired($account);
        $steps = $this->steps->of($account, $manifest);
        $its = $account->isOver() ? null : $this->health->of($account, [(string) $account->company_id]);

        return [
            'account' => $account, 'manifest' => $manifest, 'provider' => $manifest?->names['ar'] ?? $account->provider, 'company' => (string) Company::query()->whereKey($account->company_id)->value('name_ar'),
            'state' => Said::of('account', $account->state), 'tone' => Tone::ofAccount($account->state), 'state_why' => self::why($account),
            'steps' => $steps, 'now' => $account->isOver() ? null : Steps::now($steps), 'health' => $its, 'said' => $its?->said(),
            'sources' => $sources, 'secrets' => $this->secrets($manifest, $secrets->keyBy('key'), $people),
            'may' => $may, 'may_manage' => $mayManage, 'beyond' => $mayManage ? $this->moves->beyond($account) : [],
            'tested' => $tested, 'proofs' => $proofs->map(static fn (ConnectEvidence $one): array => ['kind' => Said::of('evidence', $one->kind), 'dataset' => Words::dataset($one->dataset), 'rows' => $one->rows, 'at' => $one->seen_at, 'by' => $people[$one->confirmed_by] ?? null, 'is_of_this' => $one->manifest_digest === $manifest?->digest()])->all(),
            'storages' => $storages->map(static fn (ConnectStorage $one): array => ['id' => $one->id, 'host' => $one->host, 'state' => $one->state, 'said' => Said::of('storage', $one->state), 'seen_at' => $one->seen_at, 'by' => $people[(string) $one->decided_by] ?? null])->all(),
            'hosts' => $manifest === null ? [] : array_map(fn (ConnectHost $one): array => WaitingHosts::told($one, $people, $reader), $hosts), 'budget' => $this->budget($account, $manifest, $budgets->all(), $people, $reader),
            'retired' => $retired === null ? null : ['why' => $retired->told['retired']['ar'] ?? null, 'to' => $retired->leadsTo()],
            'aside' => $this->aside($sources), 'gaps' => array_values((array) ($manifest?->told['gaps']['ar'] ?? [])), 'untold' => $manifest === null ? [] : Catalogue::untold($manifest),
            'asks' => $manifest === null ? null : Catalogue::connect($manifest), 'reads' => $manifest === null ? [] : self::reads($manifest),
            'unasked' => $manifest === null || ! $mayManage || $account->state === ConnectAccount::DRAFT ? [] : $this->hosts->notAsked($account, $manifest),
            'changes' => $changes->map(static fn (ConnectChange $one): array => ['said' => Said::of('changes', $one->what), 'by' => $people[(string) $one->by] ?? null, 'at' => $one->at, 'why' => self::toldBy($one->facts['why'] ?? null)])->all(),
        ];
    }

    /**
     * ما يجوز فعلُه به حيث هو، لمن يديره. ويُسأل مرّةً أخرى والصفُّ مقفولٌ حين يُفعل.
     *
     * @return list<string>
     */
    public function may(ConnectAccount $account, ?Manifest $manifest, bool $hasASecret): array
    {
        $isOver = $account->isOver();
        $isGiven = in_array($account->state, [ConnectAccount::AUTHORISED, ConnectAccount::TESTED, ConnectAccount::ACTIVE], true);
        $isTyped = $manifest !== null && $manifest->secrets() !== [];
        $isDescribed = $account->state !== ConnectAccount::DRAFT;

        return array_keys(array_filter([
            'change' => ! $isOver && $manifest !== null,
            'give_right' => ! $isOver && $isDescribed && $isTyped,
            'consent' => ! $isOver && $isDescribed && isset($manifest?->auth['consent']),
            'take_back_right' => ! $isOver && $hasASecret,
            'look' => $isGiven && $manifest !== null,
            'test' => $isGiven && $manifest !== null,
            'activate' => $account->state === ConnectAccount::TESTED && $account->proven_at !== null,
            'pause' => in_array($account->state, [ConnectAccount::TESTED, ConnectAccount::ACTIVE], true),
            'resume' => $account->state === ConnectAccount::PAUSED,
            'allow' => $account->state === ConnectAccount::NEEDS_AUTHORITY && $account->state_why === 'right_beyond',
            // ما لا يُعرف سعرُه لا يُحدَّد له مبلغ
            'set_budget' => ! $isOver && isset($manifest?->costs()['each']),
            'disconnect' => ! $isOver,
            'retire' => ! $isOver && $this->desk->retired($account) !== null,
        ]));
    }

    /** أُعطي حقٌّ جديدٌ وانتهى الأوّل، أو يحلّ محلَّ قائم، أو هو الأوّل: أيُّ مكتبٍ يأخذه */
    public static function wayOfARight(ConnectAccount $account): string
    {
        return match (true) {
            $account->state === ConnectAccount::NEEDS_AUTHORITY => 'renew',
            in_array($account->state, [ConnectAccount::AUTHORISED, ConnectAccount::TESTED, ConnectAccount::ACTIVE, ConnectAccount::PAUSED], true) => 'rotate',
            default => 'give',
        };
    }

    /** @return array<string, string> أنواعُ ما يُقرأ بأسمائها */
    private static function reads(Manifest $manifest): array
    {
        $all = [];
        foreach ($manifest->datasets as $one) $all[$one->dataset] = Words::dataset($one->dataset);

        return $all;
    }

    /** لماذا تغيّر: رمزٌ من رموزنا جملتُه، وما كتبه شخصٌ كما كتبه */
    private static function toldBy(mixed $why): ?string
    {
        return ! is_string($why) || $why === '' ? null : (preg_match('/^[a-z_]+$/D', $why) === 1 ? Said::why($why) : $why);
    }

    /** لماذا هو في حالِه، إن كان لذلك سبب */
    private static function why(ConnectAccount $account): ?string
    {
        return $account->state_why === null ? null : Said::problem(NotSo::word($account->state_why));
    }

    /**
     * ما في الحساب، بحسب ما يراه القارئ: شركةٌ لا يراها لا تُسمّى له.
     *
     * @return list<array<string, mixed>>
     */
    private function sources(ConnectAccount $account, User $reader, bool $mayManage): array
    {
        $rows = $this->desk->sourcesOf($account)->get()->sortBy([static fn (ConnectSource $one, ConnectSource $other): int => [$one->state !== ConnectSource::FOUND, $one->name, $one->id] <=> [$other->state !== ConnectSource::FOUND, $other->name, $other->id]])->values();
        $seen = Keepers::readers($reader, array_values(array_unique($rows->pluck('company_id')->map(strval(...))->all())));
        $names = Company::query()->whereIn('id', $seen)->pluck('name_ar', 'id')->all();

        return array_values($rows->map(static function (ConnectSource $one) use ($seen, $names, $mayManage, $reader): array {
            $isGiven = $one->state === ConnectSource::GIVEN;
            $isSeen = in_array((string) $one->company_id, $seen, true);

            return [
                'source' => $one, 'kind' => Said::of('kind', $one->kind), 'is_given' => $isGiven, 'is_seen' => $isSeen, 'company' => $isGiven ? ($isSeen ? (string) $names[(string) $one->company_id] : 'شركة أخرى') : null,
                'held_back' => $one->held_back_at === null ? null : Said::of('held_back', $one->held_back_why),
                // يُسنده من يدير شركتَه الآن وشركتَه القادمة
                'may_give' => $isGiven ? $isSeen && Keepers::holds($reader, (string) $one->company_id) : $mayManage,
            ];
        })->all());
    }

    /**
     * ما لم يُدخَل من مصادره ولماذا، بأكثرها. ولا يُقال عن مصدرٍ لشركةٍ لا يراها القارئ.
     *
     * @param  list<array<string, mixed>>  $sources
     * @return list<array{source: string, name: string, dataset: string, why: string, count: int}>
     */
    private function aside(array $sources): array
    {
        $names = [];
        foreach ($sources as $one) if ($one['is_seen']) $names[(string) $one['source']->id] = $one['source']->name;
        $rows = $names === [] ? [] : ConnectRefused::query()->whereIn('connect_source_id', array_keys($names))->where('state', ConnectRefused::OPEN)->groupBy('connect_source_id', 'dataset', 'why')
            ->selectRaw('connect_source_id, dataset, why, count(*) as many')->orderByDesc('many')->orderBy('connect_source_id')->orderBy('dataset')->orderBy('why')->limit(12)->toBase()->get()->all();

        return array_values(array_map(static fn (object $one): array => ['source' => (string) $one->connect_source_id, 'name' => $names[$one->connect_source_id], 'dataset' => Words::dataset((string) $one->dataset), 'why' => Said::why($one->why), 'count' => (int) $one->many], $rows));
    }

    /**
     * من السرّ أنّه موجود، ومن أعطاه ومتى وإلى متى. ولا حرفَ منه.
     *
     * @param  \Illuminate\Support\Collection<array-key, ConnectSecret>  $held
     * @param  array<string, string>  $people
     * @return list<array<string, mixed>>
     */
    private function secrets(?Manifest $manifest, $held, array $people): array
    {
        return array_values(array_map(static function (array $asked) use ($held, $people): array {
            $one = $held->get($asked['key']);

            return [
                'key' => $asked['key'], 'name' => $asked['names']['ar'], 'says' => $asked['says']['ar'] ?? null, 'is_optional' => (bool) ($asked['optional'] ?? false), 'is_there' => $one !== null,
                'since' => $one?->given_at, 'until' => $one?->ends_at, 'is_over' => $one?->isOver() ?? false, 'ends_soon' => $one?->ends_at !== null && ! $one->isOver() && $one->ends_at->lessThan(now()->addDays(self::SOON)),
                'by' => $people[(string) $one?->given_by] ?? null,
                // فارغٌ: لم يقله المزوّد، وليس معناه أنّه لا شيء
                'scopes' => $one?->scopes,
            ];
        }, (array) ($manifest?->auth['secrets'] ?? [])));
    }

    /** آخرُ صفحةٍ طلبها شخصٌ من الحساب كما هو الآن، ما دام يجوز أن يُقال إنّها كانت صحيحة. @return array<string, mixed>|null */
    private function tested(ConnectAccount $account, User $reader): ?array
    {
        $last = ConnectChange::where('connect_account_id', $account->id)->where('what', 'tested')->latest('id')->first();
        if ($last === null || $this->proof->whyOver($account, $last) !== null) return null;
        $why = $this->proof->whyNotSaidBy($reader, $account, $last);

        return ['change' => $last->id, 'at' => $last->at, 'dataset' => Words::dataset((string) ($last->facts['dataset'] ?? '')), 'rows' => (int) ($last->facts['rows'] ?? 0), 'why_not' => $why === null ? null : Said::problem($why), 'is_trial' => (bool) ($last->facts['is_trial'] ?? true)];
    }

    /**
     * ما يكلّفه السؤال، حيث له كلفة. يُحسب هنا من سعر السؤال، وليس ما يطلبه المزوّد في فاتورته.
     *
     * @param  array<int, ConnectBudget>  $all  الأحدثُ أوّلاً
     * @param  array<string, string>  $people
     * @return array<string, mixed>|null
     */
    private function budget(ConnectAccount $account, ?Manifest $manifest, array $all, array $people, User $reader): ?array
    {
        $costs = $manifest?->costs() ?? [];
        if ($costs === [] && $all === []) return null;
        $now = $this->spending->inForce($account);
        $currency = $costs['each']['currency'] ?? ($now === null ? null : trim($now->currency));
        $month = $currency === null ? null : $this->spending->thisMonth($account, $currency);
        $told = static fn (ConnectBudget $one): array => ['id' => $one->id, 'state' => $one->state, 'said' => Said::of('budget', $one->state), 'amount' => self::asWritten($one->amount), 'currency' => trim($one->currency), 'why' => $one->why, 'by' => $people[$one->proposed_by] ?? null, 'is_yours' => $one->proposed_by === (string) $reader->id, 'decided_by' => $people[(string) $one->decided_by] ?? null, 'at' => $one->decided_at ?? $one->proposed_at];

        return [
            'says' => $costs['ar'] ?? null, 'price' => isset($costs['each']) ? self::asWritten($costs['each']['amount']) : null, 'currency' => $currency, 'in_force' => $now === null ? null : $told($now),
            'all' => array_map($told, $all), 'questions' => (int) ($month->questions ?? 0), 'spent' => self::asWritten($month->amount ?? '0'), 'left' => $now === null ? null : self::asWritten((string) BigDecimal::of($now->amount)->minus($month->amount ?? '0')),
        ];
    }

    /** قد يكلّف السؤالُ جزءاً من فلس: تُكتب خاناتُه كلُّها، واثنتان على الأقلّ */
    private static function asWritten(string $amount): string
    {
        $bare = BigDecimal::of($amount)->strippedOfTrailingZeros();

        return (string) $bare->toScale(max(2, $bare->getScale()));
    }

    /** حسابٌ ذهب موصلُه يلزم أن يُنهيه أحد */
    private function manifestOf(ConnectAccount $account): ?Manifest
    {
        try {
            return $this->desk->manifestOf($account);
        } catch (NotSo) {
            return null;
        }
    }
}
