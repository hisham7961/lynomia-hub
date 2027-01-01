<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Strategy\CapitalOption;
use App\Models\Strategy\CapitalTie;
use App\Models\User;
use App\Support\Group\GroupDesk;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Group/OptionTies.php
 *
 * **ما يربط خيارين.** يكتبه من يعدّل أهدافَ الشركتين معاً، ويراه من يقرؤهما معاً: من لا يرى أحدَهما لا يُقال له إن للآخر صلة،
 * لا في صفٍّ ولا في مجموعٍ ولا في سجلِّ شركته.
 */
final class CapitalTies
{
    /** @var array<string, array{0: string, 1: string, 2: string}> في القائمة، ومن جهة الأوّل، ومن جهة الثاني */
    public const KINDS = [
        'either' => ['أحدُهما يكفي', 'بديلٌ عن', 'بديلٌ عن'],
        'needs' => ['يلزمه الآخر', 'يلزمه', 'يقوم عليه'],
        'same' => ['هما شيءٌ واحد', 'هو نفسُه', 'هو نفسُه'],
    ];

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('strategic_capital_ties') && SchemaCache::hasColumn('strategic_capital_options', 'replaces');
    }

    /** الصلاتُ القائمةُ بين ما في هذه الشركات، وطرفا كلٍّ منها فيها @param list<string> $companies @return list<CapitalTie> */
    public static function of(array $companies): array
    {
        if ($companies === [] || ! self::areReady()) return [];
        $in = fn () => CapitalOption::query()->whereIn('company_id', $companies)->select('id');

        return array_values(CapitalTie::query()->with(['first', 'second'])->whereNull('ended_at')->whereIn('first_id', $in())->whereIn('second_id', $in())->orderBy('id')->get()->all());
    }

    /** ما يُقال عن صلات هذا الخيار @param list<CapitalTie> $ties @return list<array{id: int, kind: string, said: string, note: ?string, with: string}> */
    public static function said(CapitalOption $o, array $ties): array
    {
        $out = [];
        foreach ($ties as $t) {
            $first = (string) $t->first_id === (string) $o->id;
            if (! $first && (string) $t->second_id !== (string) $o->id) continue;
            $other = $first ? $t->second : $t->first;
            $out[] = ['id' => $t->id, 'kind' => $t->kind, 'said' => self::KINDS[$t->kind][$first ? 1 : 2] . " «{$other->title}»" . ($other->state === CapitalOption::OPEN ? '' : '، و' . CapitalDesk::STATES[$other->state]), 'note' => $t->note, 'with' => (string) $other->company_id];
        }

        return $out;
    }

    /** بصمةُ ما رآه من يقرّر من صلاته. فارغةٌ حين لا صلة @param list<CapitalTie> $ties */
    public static function print(CapitalOption $o, array $ties): string
    {
        $said = self::said($o, $ties);

        return $said === [] ? '' : sha1((string) json_encode($said));
    }

    /** الخيارُ وما يرتبط به، للقفل @return list<string> */
    public static function around(string $id): array
    {
        $out = [$id];
        if (self::areReady()) foreach (CapitalTie::query()->whereNull('ended_at')->where(fn ($q) => $q->where('first_id', $id)->orWhere('second_id', $id))->orderBy('id')->get() as $t) array_push($out, $t->first_id, $t->second_id);

        return array_values(array_unique($out));
    }

    public static function tie(User $u, string $first, string $second, string $kind, ?string $note): void
    {
        abort_unless(self::areReady(), 404);
        GroupDesk::must(isset(self::KINDS[$kind]), 'kind', 'اختر كيف يرتبطان.');
        GroupDesk::must($first !== $second && $second !== '', 'second', 'اختر خياراً آخر.');
        GroupDesk::must(mb_strlen((string) $note) <= 300, 'note', 'النصُّ أطولُ من 300 حرف.');
        DB::transaction(function () use ($u, $first, $second, $kind, $note) {
            [$a, $b] = self::both($u, $first, $second);
            GroupDesk::must($a->state === CapitalOption::OPEN && in_array($b->state, [CapitalOption::OPEN, 'taken'], true), 'second', 'قُرّر في أحدهما من قبل.');
            $pair = [$first, $second];
            GroupDesk::must(! CapitalTie::query()->whereNull('ended_at')->whereIn('first_id', $pair)->whereIn('second_id', $pair)->exists(), 'second', 'بينهما صلةٌ مكتوبة. أنهِها ثم اكتب غيرَها.');
            CapitalTie::query()->create(['first_id' => $first, 'second_id' => $second, 'kind' => $kind, 'note' => trim((string) $note) ?: null, 'made_by' => $u->id]);
            self::log($a, $b, 'كُتبت صلة');
        }, 3);
    }

    public static function end(User $u, int $id): void
    {
        abort_unless(self::areReady(), 404);
        DB::transaction(function () use ($u, $id) {
            $t = CapitalTie::query()->whereKey($id)->whereNull('ended_at')->first() ?? abort(404);
            [$a, $b] = self::both($u, $t->first_id, $t->second_id);
            if (CapitalTie::query()->whereKey($id)->whereNull('ended_at')->update(['ended_by' => $u->id, 'ended_at' => now(), 'updated_at' => now()]) === 1) self::log($a, $b, 'انتهت صلة');
        }, 3);
    }

    /** صلاتُ ما كُتب بدلَه تنتقل إليه، ولا يُقال لمن كتبه عمّا لا يراه منها */
    public static function move(string $from, string $to, User $u): void
    {
        $q = CapitalTie::query()->where(fn ($q) => $q->where('first_id', $from)->orWhere('second_id', $from));
        $q->whereNull('ended_at')->orderBy('id');
        foreach ($q->get() as $t) {
            $new = $t->replicate();
            $t->update(['ended_by' => $u->id, 'ended_at' => now()]);
            $new->fill($t->first_id === $from ? ['first_id' => $to] : ['second_id' => $to])->save();
        }
    }

    /** يقفلهما بترتيبٍ واحد. وما لا يراه كما غاب @return array{0: CapitalOption, 1: CapitalOption} */
    private static function both(User $u, string $first, string $second): array
    {
        $all = CapitalOption::query()->whereIn('id', [$first, $second])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $out = [];
        foreach ([$first, $second] as $id) {
            $o = $all[$id] ?? abort(404);
            SectionAccess::demandWrite(SectionAccess::GROUP, $u, $o->company_id);
            $out[] = $o;
        }
        abort_unless(PlanAccess::seesMoney($u), 403, 'مبالغُ الخطط محجوبةٌ عن دورك');

        return $out;
    }

    /** في سجلِّ كلِّ شركةٍ خيارُها وحدَه */
    private static function log(CapitalOption $a, CapitalOption $b, string $did): void
    {
        foreach ([$a, $b] as $o) hub_audit(CapitalDesk::AUDIT, 'okrs', null, $did, ['company_id' => $o->company_id, 'reason' => null, 'after' => ['option' => (string) $o->id]]);
    }
}
