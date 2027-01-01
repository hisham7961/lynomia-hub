<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupEntry;
use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Sources\MirrorScope;

/** ما تعرضه شاشاتُ القوائم وإعدادِها وقيودِها، بعد أن يمرّ القارئُ بـ`Groups` و`Statement::denied` */
final class StatementPage
{
    /** القوائمُ كما هي الآن @return array<string, mixed> */
    public static function live(User $u, CompanyGroup $g, string $from, string $to): array
    {
        $ids = self::companies($g, $from, $to);
        $live = Statement::live($g, $from, $to);
        $owners = GroupPage::seesOwners($u, $ids);
        $waiting = GroupRun::query()->where('group_id', $g->id)->whereDate('from_day', $from)->whereDate('to_day', $to)->where('state', 'waiting')->orderBy('id')->value('id');
        $waiting = $waiting === null ? null : GroupRun::query()->find($waiting);

        return self::common($u, $g, $from, $to, $live['content'] ?? null, $owners) + ['hash' => $live['hash'] ?? null, 'waiting' => $waiting !== null && Runs::isOpenTo($u, $waiting) ? $waiting : null,
            'mayPrepare' => $g->archived_at === null && Runs::mayPrepare($u, $ids), 'mayWrite' => self::mayWrite($u, $g)];
    }

    /** @return array<string, mixed> */
    public static function run(User $u, GroupRun $r): array
    {
        $g = CompanyGroup::query()->findOrFail($r->group_id);
        $c = $r->frozen();
        $ids = Runs::companiesOf($r);
        $people = User::withTrashed()->whereIn('id', array_filter([$r->prepared_by, $r->decided_by]))->orderBy('id')->pluck('name', 'id');
        $why = $r->state === 'waiting' ? Runs::whyNotApprove($u, $r, $ids) : null;

        return self::common($u, $g, $r->from(), $r->to(), $c, GroupPage::seesOwners($u, $ids)) + ['r' => $r, 'changes' => $r->state === 'waiting' || ($r->state === 'approved' && $r->replaced_at === null) ? Runs::changes($u, $r) : [],
            'by' => (string) ($people[$r->prepared_by] ?? 'حسابٌ حُذف'), 'decider' => $r->decided_by === null ? null : (string) ($people[$r->decided_by] ?? 'حسابٌ حُذف'), 'why' => $why, 'hands' => $r->state === 'waiting' ? self::hands($u, $g, $r, $ids) : [],
            'can' => ['approve' => $r->state === 'waiting' && $why === null, 'refuse' => $r->state === 'waiting' && Runs::mayDecide($u, $ids) && (string) $r->prepared_by !== (string) $u->id, 'withdraw' => $r->state === 'waiting' && (string) $r->prepared_by === (string) $u->id]];
    }

    /**
     * من لا يعتمدها ولماذا. وما يدلّ على ما لا يراه القارئُ (الملّاكُ، وشركةٌ خرجت) يُقال بلا تسميته.
     *
     * @param  list<string>  $ids
     * @return list<array{name: string, why: string}>
     */
    private static function hands(User $u, CompanyGroup $g, GroupRun $r, array $ids): array
    {
        $names = User::withTrashed()->whereIn('id', array_keys($r->hands))->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
        $all = Groups::reachesAll($u, $g);
        $hidden = array_flip([...GroupPage::seesOwners($u, $ids) ? [] : ['share', 'entry', 'withdrawn'], ...$all ? [] : ['left', 'withdrawn']]);
        $out = [];
        foreach ($names + array_fill_keys(array_keys($r->hands), 'حسابٌ حُذف') as $id => $name) $out[] = ['name' => (string) $name,
            'why' => implode('، و', array_unique(array_map(fn (string $k) => isset($hidden[$k]) ? 'كتب شيئاً من مدخلاتها لا يراه حسابُك' : Hands::WHY[$k][1], $r->hands[$id])))];

        return $out;
    }

    /** @param ?array<string, mixed> $c @return array<string, mixed> */
    private static function common(User $u, CompanyGroup $g, string $from, string $to, ?array $c, bool $owners): array
    {
        if ($c !== null) $c['notes'] = array_values(array_filter($c['notes'], fn (array $n) => $owners || ! $n['owners']));
        $names = $c === null ? [] : Groups::names($u, [...array_column($c['members'], 'company'), ...array_filter(array_column($c['entries'], 'subject'))]);

        return ['g' => $g, 'from' => $from, 'to' => $to, 'c' => $c, 'owners' => $owners, 'whole' => $owners && MirrorScope::seesCustomers($u), 'names' => $names + [Statement::OUT => 'ما بين الشركات', Statement::ENTRIES => 'قيودُ المجموعة'], 'sheet' => $c === null ? null : Statement::sheet($c, $owners),
            'papers' => $c === null ? [] : Papers::named($u, array_values(array_filter(array_column($c['entries'], 'document')))), 'lines' => $c === null ? [] : array_column($c['lines'], 'label', 'key')];
    }

    /** @return list<string> */
    public static function companies(CompanyGroup $g, string $from, string $to): array
    {
        return array_values(Groups::members($g, $from, $to)->pluck('company_id')->map('strval')->unique()->all());
    }

    /** يكتب الإعدادَ والقيودَ من يُعدّ القوائمَ ويصل إلى كلِّ من كان في المجموعة: إعدادُها واحدٌ لهم جميعاً */
    public static function mayWrite(User $u, CompanyGroup $g): bool
    {
        return $g->archived_at === null && Groups::reachesAll($u, $g) && Runs::mayPrepare($u, self::everyone($g));
    }

    /** @return list<string> كلُّ من كان في المجموعة، والأمُّ أوّلاً */
    public static function everyone(CompanyGroup $g): array
    {
        return array_values($g->members()->orderByDesc('is_head')->orderBy('from_day')->orderBy('id')->pluck('company_id')->map('strval')->unique()->all());
    }

    /** @return array<string, mixed> */
    public static function setup(User $u, CompanyGroup $g, string $company, bool $all, string $words): array
    {
        [$from, $to] = Statement::period('', '');
        $ids = self::companies($g, $t = now()->toDateString(), $t);
        $company = in_array($company, $ids, true) ? $company : $ids[0];
        $s = Setups::current($g);
        $lines = new GroupLines($s->lines ?? [], $s->accounts ?? []);
        $books = new MemberBooks($company, $from, $to);
        $accounts = [];
        foreach ($books->accounts as $key => $a) {
            if ($a['kind'] === AccountKinds::OFF_BALANCE) continue;
            $line = $lines->of($key, $a['kind']);
            if ($all || $line === null || isset($s->accounts[$key])) $accounts[$key] = $a + ['line' => $line, 'said' => $s->accounts[$key] ?? null];
        }
        $names = Groups::names($u, $ids);
        $others = array_diff($ids, [$company]);
        $contacts = ArrangementPage::said($books->books->sources, array_values($others), $to, $words);

        return ['g' => $g, 's' => $s, 'names' => $names, 'company' => $company, 'all' => $all, 'words' => $words, 'accounts' => $accounts, 'lines' => $lines, 'stop' => $books->books->stop !== null, 'head' => $ids[0],
            'contacts' => $contacts,
            'mayWrite' => self::mayWrite($u, $g), 'by' => $s === null ? null : (string) (User::withTrashed()->whereKey($s->made_by)->value('name') ?? 'حسابٌ حُذف')];
    }

    /** أنواعُ حسابات شركةٍ كما في أودو، لمن يضعها في بنودها @return array<string, ?string> */
    public static function kinds(string $company): array
    {
        return array_map(fn ($a) => $a->kind === null ? null : (string) $a->kind, Books::forCompany($company)->ledger->everyAccount());
    }

    /** @return array<string, mixed> */
    public static function entries(User $u, CompanyGroup $g, string $from, string $to): array
    {
        $may = self::mayWrite($u, $g);
        $ids = self::companies($g, $from, $to);
        $s = Setups::current($g);
        // ما يذكر شركةً ليست في فترته لا يُعرض إلا لمن يصل إلى كلِّ من كان فيها: قد لا يصل إليها غيرُه
        $shown = $may ? self::everyone($g) : $ids;
        $rows = GroupEntry::query()->where('group_id', $g->id)->orderByDesc('created_at')->orderBy('id')->limit(200)->get()->toBase()
            ->filter(fn (object $e) => $e instanceof GroupEntry && $e->from() <= $to && array_diff(Entries::about($e), $shown) === [])->values();

        $spells = new Spells($g);
        $gone = [];   // ما ليس كلُّه في هذه الفترة: أانتهى مع شركته؟
        /** @var GroupEntry $e */
        foreach ($rows as $e) if (($here = $spells->still($e, $from, $to)) !== Entries::about($e)) $gone[(string) $e->id] = Entries::endsWithout($e, $here);

        return ['g' => $g, 'from' => $from, 'to' => $to, 's' => $s, 'rows' => $rows, 'names' => Groups::names($u, $ids), 'all' => Groups::names($u, $shown), 'gone' => $gone, 'lines' => new GroupLines($s->lines ?? [], $s->accounts ?? []), 'mayWrite' => $may && $s !== null,
            'papers' => $may ? Papers::options($u, $ids) : [], 'titles' => Papers::named($u, array_values(array_filter($rows->pluck('document_id')->all()))), 'people' => User::withTrashed()->whereIn('id', $rows->pluck('made_by')->all())->orderBy('id')->pluck('name', 'id')->all()];
    }
}
