<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ما يراه من يقول أهما واحد: الطرفان، وما يقف مع الرابط وما يقف ضدّه، وما قُرّر من قبل. ومن لا يرى طرفاً يعرف أنه هناك
 * ولا يقرّر فيه.
 *
 * والقرارُ على ما عُرض: `seen` بصمةُ ما رآه القارئ، فإن تغيّر شيءٌ منه قبل أن يجيب رُدّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Things/ReviewDesk.php
 */
final class Desk
{
    public const PAGE = 10;

    /** أجزاءٌ من شيءٍ واحدٍ تُعرض */
    private const PARTS = 12;

    public function __construct(private readonly Sides $sides, private readonly Things $things) {}

    /** لماذا لا يراجع هذا الحسابُ ما بين المصادر؟ null = يراجعه في شركاته */
    public static function denied(?User $u): ?string
    {
        return FactScope::denied('selling', $u);
    }

    /** أنواعُ الأشياء التي يقرؤها في هذه الشركة: ما لا يقرؤه لا يُذكر له ولا يُعدّ @return list<string> */
    public static function kinds(?User $u, string $company): array
    {
        $areas = [];
        foreach (array_unique(array_merge(...array_values(FabricEntity::AREAS))) as $area) $areas[$area] = FactScope::companies($area, $u, [$company]) !== [];

        return array_keys(array_filter(FabricEntity::AREAS, static fn (array $its): bool => array_filter($its, static fn (string $area): bool => ! $areas[$area]) === []));
    }

    /** أيقرّر في هذه الشركة؟ من يعدّل المستنداتِ الماليّةَ بلا موافقةِ غيره */
    public static function mayDecide(?User $u, string $company): bool
    {
        return $u !== null && FactScope::companies('selling', $u, [$company]) !== [] && hub_can($u, 'fin', 'e') && ! hub_needs_approval($u, 'fin', 'e');
    }

    /** @return array<string, int> كم سؤالاً ينتظر، بالنوع الذي يقرؤه */
    public static function counts(?User $reader, string $company): array
    {
        $kinds = self::kinds($reader, $company);
        $open = $kinds === [] ? [] : self::open($company, $kinds)->toBase()->groupBy('kind')->selectRaw('kind, count(*) as n')->pluck('n', 'kind');

        return array_map(static fn (string $kind): int => (int) ($open[$kind] ?? 0), array_combine($kinds, $kinds));
    }

    /** كم سؤالاً ينتظر عن مفتاحٍ بعينه: هو المسؤولُ عنه، أو الشيءُ الذي يقوم عليه */
    public static function asksAbout(User $reader, string $company, string $kind, string $ref): int
    {
        if (! in_array($kind, self::kinds($reader, $company), true)) return 0;
        [$origin, $key] = Said::parts($ref);
        $thing = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->where('live_key', $key)->value('fabric_entity_id');

        return self::open($company, [$kind])->tap(static fn ($q) => $q->where(static fn ($w) => $w->where(static fn ($its) => $its->where('origin', $origin)->where('key', $key))->when($thing !== null, static fn ($its) => $its->orWhere('fabric_entity_id', (int) $thing))))->count();
    }

    /**
     * الأسئلةُ المفتوحة، الأوثقُ ثم الأثقلُ مالاً.
     *
     * @return array{all: int, page: int, pages: int, rows: list<array<string, mixed>>}
     */
    public function questions(User $reader, string $company, ?string $kind = null, int $page = 1, int $size = self::PAGE): array
    {
        $kinds = self::kinds($reader, $company);
        if ($kind !== null) $kinds = array_values(array_intersect($kinds, [$kind]));
        if ($kinds === []) return ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []];
        $open = self::open($company, $kinds);
        $all = (clone $open)->count();
        [$page, $pages] = self::pages($page, $size, $all);
        $rows = $open->tap(static fn ($q) => $q->orderByRaw("case sureness when 'certain' then 0 when 'likely' then 1 else 2 end")->orderByRaw('case when worth is null then 1 else 0 end')->orderByDesc('worth')->orderBy('id')->forPage($page, $size))->get()->values()->all();

        return ['all' => $all, 'page' => $page, 'pages' => $pages, 'rows' => $this->told($reader, $company, $rows)];
    }

    /** سؤالٌ واحد، أو null إن لم يكن هنا @return ?array<string, mixed> */
    public function question(User $reader, string $company, int $id): ?array
    {
        $kinds = self::kinds($reader, $company);
        $one = $kinds === [] ? null : self::open($company, $kinds)->whereKey($id)->first();

        return $one === null ? null : $this->told($reader, $company, [$one])[0];
    }

    /**
     * ما رُبط بين أكثرَ من أصل، الأحدثُ أوّلاً. ويُبحث فيه برقم الطلب أو رمز الصنف أو اسمه.
     *
     * @return array{all: int, page: int, pages: int, rows: list<array<string, mixed>>}
     */
    public function linked(User $reader, string $company, string $kind, ?string $search = null, int $page = 1, int $size = self::PAGE): array
    {
        if (! in_array($kind, self::kinds($reader, $company), true)) return ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []];
        $its = FabricEntityLink::query()->where('company_id', $company)->where('kind', $kind)->whereNotNull('live_key');
        if (trim((string) $search) !== '') $its->whereIn('fabric_entity_id', $this->found($company, $kind, trim((string) $search)));
        $its = $its->toBase()->groupBy('fabric_entity_id')->havingRaw('count(*) > 1');
        $all = DB::query()->fromSub((clone $its)->select('fabric_entity_id'), 'x')->count();
        [$page, $pages] = self::pages($page, $size, $all);
        $ids = $its->orderByDesc('fabric_entity_id')->forPage($page, $size)->pluck('fabric_entity_id')->map(intval(...))->all();

        return ['all' => $all, 'page' => $page, 'pages' => $pages, 'rows' => $this->whole($reader, $company, $kind, $ids)];
    }

    /** شيءٌ واحدٌ بأجزائه، أو null @return ?array<string, mixed> */
    public function thing(User $reader, string $company, int $id): ?array
    {
        $thing = FabricEntity::query()->where('company_id', $company)->whereKey($id)->first();

        return $thing === null || ! in_array($thing->kind, self::kinds($reader, $company), true) ? null : $this->whole($reader, $company, $thing->kind, [$id])[0] ?? null;
    }

    /** الشيءُ الذي يقوم عليه مفتاحُ مصدر، بأجزائه. null = لا رابطَ له @return ?array<string, mixed> */
    public function thingOf(User $reader, string $company, string $kind, string $ref): ?array
    {
        [$origin, $key] = Said::parts($ref);
        $id = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->where('live_key', $key)->value('fabric_entity_id');
        $thing = $id === null ? null : $this->thing($reader, $company, (int) $id);

        return $thing === null || count($thing['parts']) < 2 ? null : $thing;
    }

    /**
     * ما قُرّر، الأحدثُ أوّلاً: قراراتُ الناس، وما جمعته قاعدةٌ من شيئين قائمين.
     *
     * @return array{all: int, page: int, pages: int, rows: list<array<string, mixed>>}
     */
    public function decided(User $reader, string $company, int $page = 1, int $size = self::PAGE): array
    {
        $kinds = self::kinds($reader, $company);
        if ($kinds === []) return ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []];
        $its = FabricEntityChange::query()->with('madeBy:id,name')->where('company_id', $company)->tap(static fn ($q) => $q->whereIn('kind', $kinds));
        $all = (clone $its)->count();
        [$page, $pages] = self::pages($page, $size, $all);
        $rows = $its->tap(static fn ($q) => $q->orderByDesc('id')->forPage($page, $size))->get();
        $locks = FabricEntity::query()->where('company_id', $company)->whereIn('id', $rows->pluck('fabric_entity_id'))->pluck('lock_version', 'id');
        // ما مسّه كلُّ قرار، ومن قيل إنه هو أو ليس هو، بأيِّ حالٍ هو الآن
        $links = FabricEntityLink::query()->where('company_id', $company)->whereKey($rows->flatMap(static fn (FabricEntityChange $one): array => [...$one->begun, ...$one->ended])->unique()->take(500)->values()->all())->get()->keyBy('id');
        $on = $this->parts($company, $rows->pluck('fabric_entity_id')->all());
        $refs = [];
        foreach ($rows as $one) {
            $its = array_filter(array_map(static fn (int $id): ?FabricEntityLink => $links->get($id), [...$one->begun, ...$one->ended]));
            $moved = array_values(array_unique(array_map(static fn (FabricEntityLink $link): string => $link->ref(), $its)));
            $with = array_values(array_diff(array_unique(array_merge([], ...array_map(static fn (FabricEntityLink $link): array => array_map(strval(...), array_keys($link->told)), array_values($its)))), $moved));
            $refs[$one->id] = [array_slice($moved, 0, self::PARTS), array_slice($with !== [] ? $with : array_values(array_diff(array_keys($on[$one->fabric_entity_id] ?? []), $moved)), 0, self::PARTS)];
        }
        $said = [];
        foreach ($rows->groupBy('kind') as $kind => $some) $said[$kind] = $this->sides->of($company, (string) $kind, array_merge([], ...$some->map(static fn (FabricEntityChange $one): array => array_merge(...$refs[$one->id]))->all()), $reader);
        $mayDecide = self::mayDecide($reader, $company);
        $seesCustomers = MirrorScope::seesCustomers($reader);

        return ['all' => $all, 'page' => $page, 'pages' => $pages, 'rows' => $rows->map(static function (FabricEntityChange $one) use ($locks, $refs, $said, $mayDecide, $seesCustomers): array {
            [$parts, $with] = array_map(static fn (array $some): array => array_values(array_intersect_key($said[$one->kind], array_flip($some))), $refs[$one->id]);

            return [
                'id' => $one->id, 'kind' => $one->kind, 'kind_label' => FabricEntity::KINDS[$one->kind], 'act' => $one->act, 'act_label' => Sentences::ACTS[$one->act] ?? $one->act,
                'why' => $one->made_by === null ? (Sentences::RULES[substr($one->why, 5)] ?? 'قاعدة') : ($one->kind === 'customer' && ! $seesCustomers ? 'سببه لا يظهر لدورك، فقد يذكر اسم العميل' : $one->why), 'by' => $one->made_by === null ? 'قاعدة' : ($one->madeBy->name ?? 'حساب محذوف'), 'at' => self::moment($one->made_at),
                'parts' => $parts, 'with' => $with, 'is_undone' => $one->undone_by_id !== null, 'lock' => (int) ($locks[$one->fabric_entity_id] ?? 0),
                'may_undo' => $one->undone_by_id === null && $one->act !== FabricEntityChange::UNDO && $mayDecide && array_filter([...$parts, ...$with], static fn (array $part): bool => $part['hidden'] !== null) === [],
            ];
        })->values()->all()];
    }

    // ── القرار، على ما عُرض ──

    /** نعم أو لا لسؤالٍ واحد */
    public function answer(User $by, string $company, int $question, bool $isYes, string $why, string $seen): FabricEntityChange
    {
        [$link, $lock] = $this->asShown($by, $company, $question, $seen);
        $decision = new Decision($by, $why, $lock);

        return $isYes ? $this->things->link($link, $decision) : $this->things->reject($link, $decision);
    }

    /**
     * جوابٌ واحدٌ لأسئلةٍ متشابهة.
     *
     * @param  array<int, string>  $questions  رقمُ السؤال ⇒ ما عُرض منه
     * @return list<FabricEntityChange>
     */
    public function answerSeveral(User $by, string $company, array $questions, bool $isYes, string $why): array
    {
        $its = [];
        foreach ($questions as $id => $seen) {
            [$link, $lock] = $this->asShown($by, $company, (int) $id, (string) $seen);
            $its[] = ['question' => $link, 'lock' => $lock];
        }
        if ($its === []) throw new DecisionRefused('not_alike');

        return $this->things->several($its, $isYes, $why, $by);
    }

    /** @param list<int> $links ما يُفصل من أجزائه */
    public function split(User $by, string $company, int $thing, array $links, string $why, string $seen): FabricEntityChange
    {
        $shown = $this->mustDecide($by, $company, $this->thing($by, $company, $thing), $seen);

        return $this->things->split(FabricEntity::query()->where('company_id', $company)->findOrFail($thing), $links, new Decision($by, $why, $shown['lock']));
    }

    public function undo(User $by, string $company, int $change, string $why, int $lock): FabricEntityChange
    {
        if (! self::mayDecide($by, $company)) throw new DecisionRefused('hidden_side', 403);
        $change = FabricEntityChange::query()->where('company_id', $company)->whereKey($change)->first();
        if ($change === null || ! in_array($change->kind, self::kinds($by, $company), true)) throw new DecisionRefused('is_unknown', 404);
        $refs = FabricEntityLink::query()->where('company_id', $company)->whereKey([...$change->begun, ...$change->ended])->get()->map(static fn (FabricEntityLink $one): string => $one->ref())->all();
        $refs = [...$refs, ...array_keys($this->parts($company, [$change->fabric_entity_id])[$change->fabric_entity_id] ?? [])];
        foreach ($this->sides->of($company, $change->kind, $refs, $by) as $part) if ($part['hidden'] !== null) throw new DecisionRefused('hidden_side', 403);

        return $this->things->undo($change, new Decision($by, $why, $lock));
    }

    /** @return array{0: FabricEntityLink, 1: int} السؤالُ والحالُ التي عُرض عليها */
    private function asShown(User $by, string $company, int $question, string $seen): array
    {
        $isThere = FabricEntityLink::query()->where('company_id', $company)->whereKey($question)->first();
        if ($isThere === null || ! in_array($isThere->kind, self::kinds($by, $company), true)) throw new DecisionRefused('is_unknown', 404);
        if ($isThere->state !== FabricEntityLink::PROPOSED || $isThere->valid_to !== null) throw new DecisionRefused('answered_already', 409);
        $shown = $this->mustDecide($by, $company, $this->question($by, $company, $question), $seen);

        return [$isThere, $shown['lock']];
    }

    /** @param ?array<string, mixed> $shown @return array<string, mixed> */
    private function mustDecide(User $by, string $company, ?array $shown, string $seen): array
    {
        if ($shown === null) throw new DecisionRefused('is_unknown', 404);
        if (! $shown['may_decide']) throw new DecisionRefused('hidden_side', 403);
        if (! hash_equals($shown['seen'], $seen)) throw new DecisionRefused('changed_meanwhile', 409);

        return $shown;
    }

    // ── ما يُعرض ──

    /**
     * @param  list<FabricEntityLink>  $questions
     * @return list<array<string, mixed>>
     */
    private function told(User $reader, string $company, array $questions): array
    {
        if ($questions === []) return [];
        // الشيءُ الذي يقوم عليه مفتاحُ السؤال إن كان
        $held = [];
        foreach ($questions as $one) $held[$one->origin][] = $one->key;
        $on = [];
        foreach ($held as $origin => $keys) foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('origin', $origin)->whereIn('live_key', $keys)->get(['kind', 'key', 'fabric_entity_id']) as $row) $on["{$row->kind}|{$origin}|{$row->key}"] = (int) $row->fabric_entity_id;
        $parts = $this->parts($company, [...array_map(static fn (FabricEntityLink $one): int => $one->fabric_entity_id, $questions), ...array_values($on)]);
        $locks = FabricEntity::query()->where('company_id', $company)->whereIn('id', array_map(static fn (FabricEntityLink $one): int => $one->fabric_entity_id, $questions))->pluck('lock_version', 'id');

        $refs = [];
        foreach ($questions as $one) {
            $theirs = $parts[$on["{$one->kind}|{$one->ref()}"] ?? 0] ?? [];
            $refs[$one->id] = [array_keys($parts[$one->fabric_entity_id] ?? []), $theirs === [] ? [$one->ref()] : array_keys($theirs)];
        }
        $said = [];
        foreach (array_unique(array_map(static fn (FabricEntityLink $one): string => $one->kind, $questions)) as $kind) {
            $its = array_filter($questions, static fn (FabricEntityLink $one): bool => $one->kind === $kind);
            $said[$kind] = $this->sides->of($company, $kind, array_merge([], ...array_map(static fn (FabricEntityLink $one): array => array_merge(...$refs[$one->id]), array_values($its))), $reader);
        }
        $mayDecide = self::mayDecide($reader, $company);

        return array_map(static function (FabricEntityLink $one) use ($refs, $said, $locks, $mayDecide): array {
            [$ours, $theirs] = array_map(static fn (array $some): array => array_values(array_intersect_key($said[$one->kind], array_flip($some))), $refs[$one->id]);
            $isWhole = array_filter([...$ours, ...$theirs], static fn (array $part): bool => $part['hidden'] !== null) === [];
            $its = [
                'id' => $one->id, 'kind' => $one->kind, 'kind_label' => FabricEntity::KINDS[$one->kind], 'rule' => $one->rule, 'rule_label' => Sentences::RULES[$one->rule] ?? $one->rule,
                'sureness' => $one->sureness, 'sureness_label' => Sentences::SURENESS[$one->sureness] ?? $one->sureness,
                'worth' => $one->worth === null || $one->currency === null ? null : Money::of((string) $one->worth, $one->currency)->forHumans() . ' ' . CurrencyCode::label($one->currency),
                'asked_at' => self::moment($one->valid_from), 'lock' => (int) ($locks[$one->fabric_entity_id] ?? 0), 'may_decide' => $mayDecide && $isWhole, 'is_whole' => $isWhole,
                'ours' => array_slice($ours, 0, self::PARTS), 'theirs' => array_slice($theirs, 0, self::PARTS), 'more' => max(0, count($ours) - self::PARTS) + max(0, count($theirs) - self::PARTS),
                'for' => Sentences::of($one->evidence, $isWhole), 'against' => Sentences::of($one->against, $isWhole),
            ];

            return $its + ['seen' => self::seen([$its['id'], $its['lock'], $ours, $theirs, $one->rule, $one->sureness, $its['for'], $its['against']])];
        }, $questions);
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function whole(User $reader, string $company, string $kind, array $ids): array
    {
        if ($ids === []) return [];
        $parts = $this->parts($company, $ids);
        $things = FabricEntity::query()->where('company_id', $company)->whereIn('id', $ids)->get()->keyBy('id');
        $said = $this->sides->of($company, $kind, array_merge([], ...array_map(static fn (array $its): array => array_keys($its), array_values($parts))), $reader);
        $mayDecide = self::mayDecide($reader, $company);

        return array_values(array_filter(array_map(static function (int $id) use ($parts, $things, $said, $kind, $mayDecide): ?array {
            if (! isset($things[$id])) return null;
            $its = [];
            foreach (array_slice($parts[$id] ?? [], 0, self::PARTS, true) as $ref => $link) {
                $its[] = $said[$ref] + ['link' => $link->id, 'rule_label' => Sentences::RULES[$link->rule] ?? $link->rule, 'since' => self::moment($link->valid_from), 'by' => $link->decided_by === null ? null : ($link->decidedBy->name ?? 'حساب محذوف')];
            }

            return [
                'id' => $id, 'kind' => $kind, 'kind_label' => FabricEntity::KINDS[$kind], 'lock' => $things[$id]->lock_version, 'parts' => $its, 'more' => max(0, count($parts[$id] ?? []) - self::PARTS),
                'may_decide' => $mayDecide && count($its) > 1 && array_filter($its, static fn (array $part): bool => $part['hidden'] !== null) === [], 'seen' => self::seen([$id, $things[$id]->lock_version, $its]),
            ];
        }, $ids)));
    }

    /** @param list<int> $things @return array<int, array<string, FabricEntityLink>> ما يقوم على كلٍّ منها، بمفتاحه */
    private function parts(string $company, array $things): array
    {
        $of = [];
        foreach (FabricEntityLink::query()->with('decidedBy:id,name')->where('company_id', $company)->tap(static fn ($q) => $q->whereIn('fabric_entity_id', array_unique($things))->whereNotNull('live_key')->orderBy('id'))->get() as $one) $of[$one->fabric_entity_id][$one->ref()] = $one;

        return $of;
    }

    /** أشياءُ يحمل أحدُ أجزائها هذا الرقمَ أو الرمزَ أو الاسم @return list<int> */
    private function found(string $company, string $kind, string $search): array
    {
        $refs = $kind === 'transfer' ? app(Transfers::class)->named($company, $search) : app(Told::class)->named($company, $kind, $search);
        $ids = [];
        foreach ($refs as $origin => $keys) foreach (array_chunk($keys, 500) as $some) {
            array_push($ids, ...DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->whereIn('live_key', $some)->pluck('fabric_entity_id')->map(intval(...))->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $kinds
     * @return Builder<FabricEntityLink>
     */
    private static function open(string $company, array $kinds): Builder
    {
        return FabricEntityLink::query()->where('company_id', $company)->where('state', FabricEntityLink::PROPOSED)->where('valid_to', null)->tap(static fn ($q) => $q->whereIn('kind', $kinds));
    }

    /** @param array<mixed> $what */
    private static function seen(array $what): string
    {
        return substr(hash('sha256', (string) json_encode($what, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 32);
    }

    /** @return array{0: int, 1: int} */
    private static function pages(int $page, int $size, int $all): array
    {
        $pages = max(1, (int) ceil($all / $size));

        return [max(1, min($page, $pages)), $pages];
    }

    private static function moment(string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at, 'UTC')->setTimezone((string) config('app.timezone'));
    }
}
