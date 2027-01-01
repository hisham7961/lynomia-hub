<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Intake\Tables;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * **ما يقرّره الناسُ في أيِّ الأشياء واحد.** قرارُهم أقوى من كلِّ قاعدة: لا تنقضه ولا تعيد السؤالَ عنه، ويُرجَع عنه بقرار.
 *
 * كلُّ قرارٍ معاملةٌ واحدةٌ بسببٍ مكتوب، وعلى الحال التي قرأها صاحبُه. ومن يقرّر ومن يرى الطرفين يحكم به من ينادي
 * (`Sides`): هذه تُنفّذ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Things.php
 */
final class Things
{
    public const AUDIT = [
        FabricEntityChange::LINK => 'تأكيد رابط بين المصادر', FabricEntityChange::REJECT => 'رفض رابط بين المصادر', FabricEntityChange::JOIN => 'ربط يدوي بين المصادر',
        FabricEntityChange::SPLIT => 'فصل رابط بين المصادر', FabricEntityChange::UNDO => 'رجوع عن قرار ربط',
    ];

    public function __construct(private readonly Tables $tables) {}

    /** الشيءُ الذي يقوم عليه هذا المفتاح، أو null حيث لم يربطه أحد */
    public static function linkedTo(string $company, Reference $what): ?FabricEntity
    {
        $id = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $what->kind)->where('origin', $what->origin)->where('live_key', $what->key)->value('fabric_entity_id');

        return $id === null ? null : FabricEntity::query()->where('company_id', $company)->whereKey($id)->first();
    }

    /** نعم: ما سُئل عنه هو هذا الشيء. ويأتي معه كلُّ ما عُرف أنه هو */
    public function link(FabricEntityLink $question, Decision $decision): FabricEntityChange
    {
        return $this->decide($question->company_id, $question->kind, function () use ($question, $decision): FabricEntityChange {
            [$row, $thing, $other] = $this->asked($question, $decision->lock);

            return $this->putTogether($thing, $other ?? $this->alone($row), $row, FabricEntityChange::LINK, $decision, [(int) $row->id]);
        });
    }

    /** لا: هما اثنان. ولا يُسأل عنه ثانيةً حتى يقول أحدُهما عن نفسه غيرَ ما قال */
    public function reject(FabricEntityLink $question, Decision $decision): FabricEntityChange
    {
        return $this->decide($question->company_id, $question->kind, function () use ($question, $decision): FabricEntityChange {
            [$row, $thing, $other] = $this->asked($question, $decision->lock);

            return $this->refuse($row, $thing, $other, $decision);
        });
    }

    /**
     * جوابٌ واحدٌ لأسئلةٍ كثيرة، حيث وجدتها كلَّها قاعدةٌ واحدةٌ بالدليل نفسِه ولا شيءَ يعارض أيّاً منها. كلُّها أو لا شيء.
     *
     * @param  list<array{question: FabricEntityLink, lock: int}>  $questions  من شركةٍ واحدةٍ ونوعٍ واحد
     * @return list<FabricEntityChange>
     */
    public function several(array $questions, bool $isYes, string $why, User $by): array
    {
        $kinds = array_unique(array_map(static fn (array $one): string => implode('|', [$one['question']->company_id, $one['question']->kind, $one['question']->rule, $one['question']->rule_version, $one['question']->sureness, implode(',', array_column($one['question']->evidence, 'code'))]), $questions));
        if (count($kinds) !== 1 || array_filter($questions, static fn (array $one): bool => $one['question']->against !== []) !== []) throw new DecisionRefused('not_alike');
        [$company, $kind] = [$questions[0]['question']->company_id, $questions[0]['question']->kind];

        // جوابان قد يكونان عن شيءٍ واحد، وقد تحرّك بالأوّل: ما قُرئ يُحكم عليه أوّلاً
        return $this->inTurn($company, $kind, function () use ($company, $questions, $isYes, $why, $by): array {
            $locks = FabricEntity::query()->where('company_id', $company)->whereIn('id', array_map(static fn (array $one): int => $one['question']->fabric_entity_id, $questions))->orderBy('id')->lockForUpdate()->pluck('lock_version', 'id');
            foreach ($questions as ['question' => $question, 'lock' => $lock]) if ((int) ($locks[$question->fabric_entity_id] ?? 0) !== $lock) throw new DecisionRefused('changed_meanwhile', 409);

            return array_map(function (array $one) use ($company, $isYes, $why, $by): FabricEntityChange {
                $now = (int) FabricEntity::query()->where('company_id', $company)->whereKey($one['question']->fabric_entity_id)->value('lock_version');

                return $isYes ? $this->link($one['question'], new Decision($by, $why, $now)) : $this->reject($one['question'], new Decision($by, $why, $now));
            }, $questions);
        });
    }

    /**
     * اثنان يعرف شخصٌ أنهما واحدٌ ولم تجدهما قاعدة. الأقدمُ يبقى.
     *
     * @param  Said  $one  كما يقول عن نفسه الآن
     * @param  (Closure(): void)|null  $still  أما زال ما عُرض كما عُرض؟ يُسأل بعد أخذ الدور: قد نُسي الشخصُ أو قُرّر غيرُه وهذا ينتظر
     */
    public function join(string $company, string $kind, Said $one, Said $other, User $by, string $why, ?Closure $still = null): FabricEntityChange
    {
        $why = (new Decision($by, $why, 0))->why;

        return $this->decide($company, $kind, function () use ($company, $kind, $one, $other, $by, $why, $still): FabricEntityChange {
            if ($still !== null) $still();
            $things = array_map(fn (Said $said): int => $this->thingOf($company, $kind, $said), [$one, $other]);
            if ($things[0] === $things[1]) throw new DecisionRefused('is_the_same');
            sort($things);
            [$stays, $goes] = array_map(fn (int $id): FabricEntity => $this->locked($company, $kind, $id), $things);

            return $this->putTogether($stays, $goes, null, FabricEntityChange::JOIN, new Decision($by, $why, $stays->lock_version), []);
        });
    }

    /**
     * بعضُ مفاتيح الشيء شيءٌ آخر: يصير وحدَه، ولا تعيده قاعدة.
     *
     * @param  list<int>  $links
     */
    public function split(FabricEntity $thing, array $links, Decision $decision): FabricEntityChange
    {
        return $this->decide($thing->company_id, $thing->kind, function () use ($thing, $links, $decision): FabricEntityChange {
            [$company, $kind] = [$thing->company_id, $thing->kind];
            $thing = $this->locked($company, $kind, (int) $thing->id, $decision->lock);
            $all = Hands::linked($company, (int) $thing->id);
            $goes = array_values(array_filter($all, static fn (stdClass $row): bool => in_array((int) $row->id, $links, true)));
            $stays = array_values(array_filter($all, static fn (stdClass $row): bool => ! in_array((int) $row->id, $links, true)));
            if ($goes === [] || $stays === [] || count($goes) !== count(array_unique($links))) throw new DecisionRefused('not_these_links');

            $new = Hands::make($company, $kind);
            Hands::end($company, Hands::ids($goes));
            $begun = Hands::begin(array_map(static fn (stdClass $row): array => ['fabric_entity_id' => $new, 'told' => '{}', ...Hands::byHand()] + (array) $row, $goes), $decision->by, $decision->why);
            $before = $this->refusalsOf($company, (int) $thing->id, $goes);
            $begun = [...$begun, ...$this->keepApart($company, $goes, $stays, (int) $thing->id, $decision)];
            Hands::moved($company, [(int) $thing->id]);

            return Hands::remember($company, $kind, (int) $thing->id, $new, FabricEntityChange::SPLIT, [...Hands::ids($goes), ...$before], $begun, $decision->why, $decision->by);
        });
    }

    /**
     * يُرجَع عن قرار: ما أنهاه يقوم ثانية، وما بدأه لا يقوم. وما قُرّر فوقه يُرجَع عنه أوّلاً. وحيث لا سؤالَ مفتوحٌ بينهما بعده
     * فهو قولٌ إنهما ليسا واحداً، وإلا أعادته قاعدة. وما علّقته قاعدةٌ على الشيء بسبب ما يغادره يغادر معه.
     */
    public function undo(FabricEntityChange $change, Decision $decision): FabricEntityChange
    {
        return $this->decide($change->company_id, $change->kind, function () use ($change, $decision): FabricEntityChange {
            $company = $change->company_id;
            $change = FabricEntityChange::query()->where('company_id', $company)->whereKey($change->id)->tap(static fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($change->act === FabricEntityChange::UNDO || $change->undone_by_id !== null) throw new DecisionRefused('undone_already', 409);

            $things = FabricEntity::query()->where('company_id', $company)->whereKey(array_values(array_filter([$change->fabric_entity_id, $change->other_entity_id])))->tap(static fn ($q) => $q->orderBy('id')->lockForUpdate())->get()->keyBy('id');
            if ((int) $things[$change->fabric_entity_id]->lock_version !== $decision->lock) throw new DecisionRefused('changed_meanwhile', 409);

            $isFirm = static fn (stdClass $row): bool => $row->state !== FabricEntityLink::PROPOSED;
            $began = $this->byNumber($company, $change->begun);
            // ما صار بيد قرارٍ بعده انتهى رابطُه
            foreach ($began as $row) if ($isFirm($row) && $row->valid_to !== null) throw new DecisionRefused('decided_on_since', 409);

            $was = $this->byNumber($company, $change->ended);
            $since = $change->act === FabricEntityChange::SPLIT || $change->other_entity_id === null ? [] : $this->hungSince($change, $was);
            Hands::end($company, Hands::ids(array_filter($began, static fn (stdClass $row): bool => $row->valid_to === null)), FabricEntityLink::UNDONE);

            if ($change->act === FabricEntityChange::SPLIT) {
                $this->place($company, (int) $change->other_entity_id, $change->fabric_entity_id);
            } elseif ($change->other_entity_id !== null) {
                $this->place($company, $change->other_entity_id, null);
                $this->comeAlong($company, $change->other_entity_id);
            }

            $plain = static fn (stdClass $row): array => (array) $row;
            $firm = array_values(array_filter($was, $isFirm));
            Hands::end($company, Hands::ids($since));
            $begun = Hands::begin([...array_map($plain, $firm), ...array_map(static fn (stdClass $row): array => ['fabric_entity_id' => $change->other_entity_id] + (array) $row, $since)]);

            if ($change->made_by === null || ($change->act === FabricEntityChange::JOIN && ! $this->isAskedAgain($change, $was))) {
                $begun = [...$begun, ...$this->keepApart($company, [...$firm, ...$since], Hands::linked($company, $change->fabric_entity_id), $change->fabric_entity_id, $decision)];
            }
            if ($change->made_by !== null) $begun = [...$begun, ...Hands::askAgain($company, array_map($plain, array_values(array_filter($was, static fn (stdClass $row): bool => ! $isFirm($row)))))];
            Hands::moved($company, $things->map(static fn (FabricEntity $one): int => (int) $one->id)->values()->all());

            $undone = Hands::remember($company, $change->kind, $change->fabric_entity_id, $change->other_entity_id, FabricEntityChange::UNDO, [...$change->begun, ...Hands::ids($since)], $begun, $decision->why, $decision->by);
            DB::table('fabric_entity_changes')->where('company_id', $company)->where('id', $change->id)->update(['undone_by_id' => $undone->id]);

            return $undone;
        });
    }

    /** @param list<int> $settled */
    private function putTogether(FabricEntity $stays, FabricEntity $goes, ?stdClass $asked, string $act, Decision $decision, array $settled): FabricEntityChange
    {
        $how = $asked === null ? Hands::byHand() : ['way' => $asked->way, 'rule' => $asked->rule, 'rule_version' => $asked->rule_version, 'sureness' => $asked->sureness, 'evidence' => $asked->evidence, 'against' => $asked->against];
        // من قال إنهما واحدٌ رجع عن أنهما اثنان
        $refused = $this->refusalsBetween($stays, $goes);
        Hands::end($stays->company_id, $refused);

        return Hands::join($stays->company_id, $stays->kind, (int) $goes->id, (int) $stays->id, $how, $act, $decision->why, $decision->by, [...$settled, ...$refused]);
    }

    /** ما سُئل عنه ولا يقوم على شيءٍ يصير شيئاً وحدَه أوّلاً: فيُرجَع عن القرار بما كان وما جاء من طريقه بعده */
    private function alone(stdClass $row): FabricEntity
    {
        $thing = Hands::make($row->company_id, $row->kind);
        Hands::begin([['fabric_entity_id' => $thing, 'state' => FabricEntityLink::LINKED, 'way' => 'number', 'rule' => 'first_told', 'rule_version' => Rules::VERSIONS['first_told'], 'sureness' => Pair::CERTAIN,
            'evidence' => '[]', 'against' => '[]', 'told' => '{}', 'worth' => null, 'currency' => null] + (array) $row]);

        return FabricEntity::query()->where('company_id', $row->company_id)->findOrFail($thing);
    }

    /** هما اثنان، بأيِّ مفاتيح الآخر سُئل */
    private function refuse(stdClass $row, FabricEntity $thing, ?FabricEntity $other, Decision $decision): FabricEntityChange
    {
        $company = $thing->company_id;
        $beside = $other === null ? [] : array_values(array_filter(Hands::linked($company, (int) $other->id), static fn (stdClass $one): bool => Hands::ref($one) !== Hands::ref($row)));
        $before = $this->refusalsOf($company, (int) $thing->id, [$row, ...$beside]);
        Hands::end($company, [(int) $row->id, ...$before]);
        $as = ['fabric_entity_id' => $thing->id, 'state' => FabricEntityLink::REJECTED, 'told' => Hands::toldBy(Hands::linked($company, (int) $thing->id))]
            + array_intersect_key((array) $row, array_flip(['way', 'rule', 'rule_version', 'sureness', 'evidence', 'against']));
        $begun = Hands::begin([$as + (array) $row, ...array_map(static fn (stdClass $one): array => $as + (array) $one, $beside)], $decision->by, $decision->why);
        Hands::moved($company, [(int) $thing->id]);

        return Hands::remember($company, $thing->kind, (int) $thing->id, null, FabricEntityChange::REJECT, [(int) $row->id, ...$before], $begun, $decision->why, $decision->by);
    }

    /**
     * لا أحدَ من هؤلاء هو أحدُ أولئك، مهما وجدت قاعدة.
     *
     * @param  list<stdClass>  $these
     * @param  list<stdClass>  $those
     * @return list<int>
     */
    private function keepApart(string $company, array $these, array $those, int $from, Decision $decision): array
    {
        $told = Hands::toldBy($those);
        Hands::end($company, $this->refusalsOf($company, $from, $these));

        return Hands::begin(array_map(static fn (stdClass $row): array => ['fabric_entity_id' => $from, 'state' => FabricEntityLink::REJECTED, 'told' => $told, ...Hands::byHand()] + (array) $row, $these), $decision->by, $decision->why);
    }

    /** ما رُفض من هذه المفاتيح على شيءٍ ويقوم رفضُه @param list<stdClass> $these @return list<int> */
    private function refusalsOf(string $company, int $thing, array $these): array
    {
        $refs = array_flip(array_map(Hands::ref(...), $these));

        return Hands::ids(array_values(array_filter(Hands::rows($company, static fn (Builder $q) => $q->where('fabric_entity_id', $thing)->where('state', FabricEntityLink::REJECTED)), static fn (stdClass $row): bool => isset($refs[Hands::ref($row)]))));
    }

    /** ما يقول من الرفض إن هذين اثنان @return list<int> */
    private function refusalsBetween(FabricEntity $stays, FabricEntity $goes): array
    {
        [$ours, $theirs] = array_map(static fn (FabricEntity $one): array => array_flip(array_map(Hands::ref(...), Hands::linked($one->company_id, (int) $one->id))), [$stays, $goes]);

        return Hands::ids(array_values(array_filter(Hands::rows($stays->company_id, static fn (Builder $q) => $q->where('kind', $stays->kind)->where('state', FabricEntityLink::REJECTED)), static function (stdClass $row) use ($ours, $theirs): bool {
            [$ref, $told] = [Hands::ref($row), (array) json_decode($row->told, true)];

            return (isset($ours[$ref]) && array_intersect_key($told, $theirs) !== []) || (isset($theirs[$ref]) && array_intersect_key($told, $ours) !== []);
        })));
    }

    /**
     * السؤالُ كما هو الآن، والشيءُ الذي عليه، والذي يقوم عليه مفتاحُه إن كان.
     *
     * @return array{0: stdClass, 1: FabricEntity, 2: ?FabricEntity}
     */
    private function asked(FabricEntityLink $question, int $lock): array
    {
        $row = DB::table('fabric_entity_links')->where('company_id', $question->company_id)->where('id', $question->id)->lockForUpdate()->first();
        if ($row === null || $row->state !== FabricEntityLink::PROPOSED || $row->valid_to !== null) throw new DecisionRefused('answered_already', 409);
        $held = DB::table('fabric_entity_links')->where('company_id', $row->company_id)->where('kind', $row->kind)->where('origin', $row->origin)->where('live_key', $row->key)->value('fabric_entity_id');
        $thing = $this->locked($row->company_id, $row->kind, (int) $row->fabric_entity_id, $lock);

        return [$row, $thing, $held === null || (int) $held === (int) $thing->id ? null : $this->locked($row->company_id, $row->kind, (int) $held)];
    }

    private function locked(string $company, string $kind, int $id, ?int $asRead = null): FabricEntity
    {
        $thing = FabricEntity::query()->where('company_id', $company)->where('kind', $kind)->whereKey($id)->tap(static fn ($q) => $q->lockForUpdate())->first();
        if ($thing === null || $thing->state !== FabricEntity::STANDS || ($asRead !== null && $thing->lock_version !== $asRead)) throw new DecisionRefused('changed_meanwhile', 409);

        return $thing;
    }

    /** الشيءُ الذي يقوم عليه، أو شيءٌ يُصنع له */
    private function thingOf(string $company, string $kind, Said $one): int
    {
        $held = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $one->origin)->where('live_key', $one->key)->value('fabric_entity_id');
        if ($held !== null) return (int) $held;
        $thing = Hands::make($company, $kind);
        Hands::begin([['company_id' => $company, 'kind' => $kind, 'fabric_entity_id' => $thing, 'origin' => $one->origin, 'connect_source_id' => $one->source(), 'key' => $one->key, 'state' => FabricEntityLink::LINKED,
            'way' => 'number', 'rule' => 'first_told', 'rule_version' => Rules::VERSIONS['first_told'], 'sureness' => Pair::CERTAIN, 'evidence' => '[]', 'against' => '[]', 'mark' => $one->mark, 'told' => '{}']]);

        return $thing;
    }

    /** @param Closure(): FabricEntityChange $work */
    private function decide(string $company, string $kind, Closure $work): FabricEntityChange
    {
        return $this->inTurn($company, $kind, static function () use ($company, $kind, $work): FabricEntityChange {
            $change = $work();
            // ما كُتب سبباً يبقى مع القرار ولا يُعاد في الأثر
            hub_audit(self::AUDIT[$change->act], 'companies', $company, null, ['after' => ['kind' => $kind, 'thing' => $change->fabric_entity_id, 'other' => $change->other_entity_id, 'change' => (int) $change->id]]);

            return $change;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inTurn(string $company, string $kind, Closure $work): mixed
    {
        try {
            return Turn::take($this->tables, $company, $kind, $work);
        } catch (QueryException $late) {
            // انتظر أطولَ ممّا تنتظره صفحة
            throw str_contains($late->getMessage(), 'Lock wait timeout') || str_contains($late->getMessage(), 'Deadlock') ? new DecisionRefused('being_looked_at', 409) : $late;
        }
    }

    /**
     * ما علّقته قاعدةٌ على شيءٍ بعد أن دخله آخر، بما جاء به ذلك الآخرُ ولا بشيءٍ غيرِه. والأشياءُ التي جاءت من طريقه تذهب معه.
     *
     * @param  list<stdClass>  $was  الروابطُ التي أنهاها القرار
     * @return list<stdClass>
     */
    private function hungSince(FabricEntityChange $change, array $was): array
    {
        $company = $change->company_id;
        $leaves = [];
        foreach ($was as $row) if ($row->state === FabricEntityLink::LINKED && (int) $row->fabric_entity_id === $change->other_entity_id) $leaves[Hands::ref($row)] = true;
        $new = array_filter(Hands::linked($company, $change->fabric_entity_id), static fn (stdClass $row): bool => ! in_array((int) $row->id, $change->begun, true));
        $late = array_filter($new, static fn (stdClass $row): bool => $row->decided_by === null && (int) $row->id > max([0, ...$change->begun]));
        $old = $by = [];
        foreach ($new as $at => $row) if (! isset($late[$at])) $old[Hands::ref($row)] = true;
        // ما وُجد به أحدُهما مكتوبٌ مع أيٍّ منهما
        foreach ($late as $row) foreach (array_keys((array) json_decode($row->told, true)) as $other) $by[Hands::ref($row)][$other] = $by[$other][Hands::ref($row)] = true;
        $reach = static function (array $from) use ($by): array {
            for ($next = $from; $next !== [];) {
                $next = array_diff_key(array_replace([], ...array_values(array_intersect_key($by, $next))), $from);
                $from += $next;
            }

            return $from;
        };
        $goes = array_diff_key($reach($leaves), $reach($old));
        $since = array_values(array_filter($late, static fn (stdClass $row): bool => isset($goes[Hands::ref($row)])));
        $ids = Hands::ids($since);
        $came = FabricEntityChange::query()->where('company_id', $company)->where('fabric_entity_id', $change->fabric_entity_id)->where('id', '>', $change->id)->where('act', FabricEntityChange::JOIN)->where('made_by', null)->where('undone_by_id', null)->tap(static fn ($q) => $q->orderBy('id'))->get()
            ->filter(static fn (FabricEntityChange $one): bool => array_intersect($one->begun, $ids) !== [])->pluck('other_entity_id')->all();
        DB::table('fabric_entities')->where('company_id', $company)->whereIn('id', $came)->where('state', FabricEntity::JOINED)->update(['joined_into_id' => $change->other_entity_id]);

        return $since;
    }

    /** أيفتح الرجوعُ عنه سؤالاً بينهما؟ @param list<stdClass> $was */
    private function isAskedAgain(FabricEntityChange $change, array $was): bool
    {
        $theirs = [];
        foreach ($was as $row) if ($row->state === FabricEntityLink::LINKED) $theirs[Hands::ref($row)] = true;
        $ours = array_flip(array_map(Hands::ref(...), Hands::linked($change->company_id, $change->fabric_entity_id)));
        foreach ($was as $row) {
            if ($row->state === FabricEntityLink::PROPOSED && isset(((int) $row->fabric_entity_id === $change->fabric_entity_id ? $theirs : $ours)[Hands::ref($row)])) return true;
        }

        return false;
    }

    private function place(string $company, int $thing, ?int $into): void
    {
        DB::table('fabric_entities')->where('company_id', $company)->where('id', $thing)->update(['state' => $into === null ? FabricEntity::STANDS : FabricEntity::JOINED, 'joined_into_id' => $into]);
    }

    /** ما كان صار جزءاً من شيءٍ قبل أن يدخل في غيره يعود جزءاً منه */
    private function comeAlong(string $company, int $thing): void
    {
        $its = $next = [$thing];
        while ($next !== []) {
            $came = FabricEntityChange::query()->where('company_id', $company)->whereIn('fabric_entity_id', $next)->whereNotNull('other_entity_id')
                ->where(static fn ($w) => $w->where(static fn ($j) => $j->whereIn('act', [FabricEntityChange::JOIN, FabricEntityChange::LINK])->whereNull('undone_by_id'))
                    ->orWhere(static fn ($s) => $s->where('act', FabricEntityChange::SPLIT)->whereNotNull('undone_by_id')))->pluck('other_entity_id')->map(intval(...))->all();
            $next = array_values(array_diff(array_unique($came), $its));
            $its = [...$its, ...$next];
        }
        DB::table('fabric_entities')->where('company_id', $company)->whereIn('id', array_values(array_diff($its, [$thing])))->where('state', FabricEntity::JOINED)->update(['joined_into_id' => $thing]);
    }

    /** @param list<int> $ids @return list<stdClass> */
    private function byNumber(string $company, array $ids): array
    {
        return Hands::rows($company, static fn (Builder $q) => $q->whereIn('id', $ids), isStanding: false);
    }
}
