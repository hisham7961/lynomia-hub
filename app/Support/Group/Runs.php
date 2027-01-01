<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/RunDesk.php
 *
 * **قوائمُ المجموعة بشخصين.** يُعدّها من يحرّر القيود على ما رآه بعينه (`seen` بصمتُه)، ويعتمدها غيرُه: لا هو ولا من له
 * يدٌ فيها (`Hands`)، ولا حسابٌ ثانٍ لأحدهم، ولو كان المالك. والمعتمدُ مجمَّدٌ بمدخلاته، ويُقال ما تبدّل تحته كلّما فُتح.
 */
final class Runs
{
    public const AUDIT = 'قوائم مجموعة';

    public const TEXT_MAX = 500;

    /** كم من المعتمدة يُفحص في قائمة */
    public const MARKED = 12;

    public static function areReady(): bool
    {
        return Groups::areReady() && SchemaCache::hasTable('company_group_runs') && SchemaCache::hasTable('intercompany_contacts');
    }

    /** يُعدّ القوائمَ ويكتب إعدادَها وقيودَها: من يحرّر قيودَ أعضائها، ويرى كلَّ ما فيها @param list<string> $companies */
    public static function mayPrepare(User $u, array $companies): bool
    {
        return TwoPeople::isPerson($u) && Groups::mayWrite($u, $companies) && Statement::denied($u) === null && GroupPage::seesOwners($u, $companies);
    }

    /** @param list<string> $companies */
    public static function mayDecide(User $u, array $companies): bool
    {
        return TwoPeople::isPerson($u) && (hub_is_owner($u) || (hub_approver($u) && hub_can($u, 'entries', 'e'))) && Statement::readsAll($u, $companies) && GroupPage::seesOwners($u, $companies);
    }

    /** ما يمنعه من اعتمادها، والمالكُ غيرُ مستثنى @param list<string> $companies */
    public static function whyNotApprove(User $u, GroupRun $r, array $companies): ?string
    {
        if (! self::mayDecide($u, $companies)) return 'الاعتمادُ للمالك ولمن له الاعتمادُ وتحريرُ القيود، ويرى كلَّ ما في القوائم';
        if ((string) $r->prepared_by === (string) $u->id) return 'من أعدّ القوائمَ لا يعتمدها، ولو كان المالك. يعتمدها شخصٌ ثانٍ';
        if (isset($r->hands[(string) $u->id])) return implode('، و', array_map(fn (string $k) => Hands::WHY[$k][0], $r->hands[(string) $u->id])) . '، فيعتمدها غيرُك';

        return ($one = TwoPeople::samePerson($u, array_keys($r->hands))) === null ? null : ApprovalWords::of($one);
    }

    /** @return list<string> */
    public static function companiesOf(GroupRun $r): array
    {
        return array_values(array_map(fn (array $m) => (string) $m['company'], $r->frozen()['members']));
    }

    /** أيقرؤها؟ يصل إلى أعضاء المجموعة في فترتها كما هم اليوم وكما جُمِّدوا */
    public static function isOpenTo(User $u, GroupRun $r): bool
    {
        return Groups::query($u, $r->from(), $r->to())->whereKey($r->group_id)->exists() && Statement::readsAll($u, self::companiesOf($r));
    }

    /** ما يقرؤه من قوائم مجموعة، والأحدثُ فترةً أوّلاً @return Collection<int, GroupRun> */
    public static function of(User $u, ?CompanyGroup $g = null, int $limit = 40): Collection
    {
        if (! self::areReady() || Statement::denied($u) !== null) return collect();
        $reads = MirrorScope::areaCompanies(Books::AREA, $u, Groups::reach($u));
        $groups = [];   // سؤالٌ واحدٌ لكلِّ فترة، لا لكلِّ صفّ
        $rows = GroupRun::query()->when($g !== null, fn ($q) => $q->where('group_id', $g?->id))->orderByDesc('to_day')->orderByDesc('from_day')->orderByDesc('prepared_at')->orderBy('id')->limit($limit * ($g === null ? 5 : 1))->get()->toBase();

        return $rows->filter(function (object $r) use ($u, $reads, &$groups) {
            if (! $r instanceof GroupRun) return false;
            $groups[$r->from() . $r->to()] ??= Groups::query($u, $r->from(), $r->to())->pluck('id')->flip();

            return isset($groups[$r->from() . $r->to()][$r->group_id]) && array_diff(self::companiesOf($r), $reads) === [];
        })->take($limit)->values();
    }

    public static function find(User $u, string $id): GroupRun
    {
        abort_unless(self::areReady() && Statement::denied($u) === null, 404, Groups::GONE);
        $r = GroupRun::query()->findOr($id, fn () => abort(404, Groups::GONE));
        abort_unless(self::isOpenTo($u, $r), 404, Groups::GONE);

        return $r;
    }

    public static function submit(User $u, CompanyGroup $g, string $from, string $to, string $seen, mixed $note): GroupRun
    {
        return DB::transaction(function () use ($u, $g, $from, $to, $seen, $note) {
            CompanyGroup::query()->whereKey($g->id)->lockForUpdate()->value('id');
            GroupDesk::must(CompanyGroup::query()->findOrFail($g->id)->archived_at === null, 'seen', 'المجموعةُ مؤرشفة.');
            $live = Statement::live($g, $from, $to);
            GroupDesk::must($live !== null, 'seen', 'اكتب إعدادَ القوائم أوّلاً.');
            abort_unless(self::mayPrepare($u, array_column($live['content']['members'], 'company')), 403, 'يُعدّ القوائمَ من يحرّر القيود ويرى كلَّ ما فيها');
            GroupDesk::must($live['content']['problems'] === [], 'seen', 'القوائمُ ناقصة. أكمل ما سُمّي فيها أوّلاً.');
            GroupDesk::must(hash_equals($live['hash'], $seen), 'seen', 'تبدّل ما تحت القوائم بعد أن فتحتَها. اقرأها كما هي الآن ثم أرسلها.');
            $note = trim(is_string($note) ? $note : '');
            GroupDesk::must(mb_strlen($note) <= self::TEXT_MAX, 'note', 'النصُّ أطولُ من ' . self::TEXT_MAX . ' حرف.');
            GroupDesk::must($note !== '' || ! self::hasUnmatched($live['content']), 'note', 'بين الشركات أرصدةٌ لم تتطابق وتبقى في القوائم. اكتب لماذا.');
            GroupDesk::must(! GroupRun::query()->where('group_id', $g->id)->whereDate('from_day', $from)->whereDate('to_day', $to)->where('state', 'waiting')->exists(), 'seen', 'لهذه الفترة قوائمُ تنتظر الاعتماد.');
            $hands = Hands::of($g, $live['content']);
            $hands[(string) $u->id] = ['prepared', ...$hands[(string) $u->id] ?? []];
            $r = GroupRun::query()->create(['group_id' => $g->id, 'from_day' => $from, 'to_day' => $to, 'state' => 'waiting', 'content' => $live['text'], 'hash' => $live['hash'], 'hands' => $hands, 'note' => $note ?: null, 'prepared_by' => $u->id, 'prepared_at' => now()]);
            self::log($r, 'أُرسلت للاعتماد');
            foreach (hub_approvers() as $id) {
                $a = (string) $id === (string) $u->id ? null : User::with('role')->find($id);
                // بلا اسم المجموعة: الإشعارُ يبقى بعد أن يزول الحقّ
                if ($a !== null && self::isOpenTo($a, $r) && self::whyNotApprove($a, $r, self::companiesOf($r)) === null) hub_notify($a->id, 'approval', 'قوائمُ مجموعةِ شركاتٍ عن ' . Statement::said($from, $to) . ' تنتظر اعتمادك');
            }

            return $r;
        }, 3);
    }

    public static function hasUnmatched(array $content): bool
    {
        return collect($content['matches'])->contains(fn (array $m) => ! BigDecimal::of($m['left'])->isZero());
    }

    /** @param 'approve'|'refuse'|'withdraw' $do */
    public static function decide(User $u, string $id, string $do, string $seen, mixed $reason): GroupRun
    {
        $reason = trim(is_string($reason) ? $reason : '');
        GroupDesk::must($do !== 'refuse' || $reason !== '', 'reason', 'اكتب سببَ الردّ.');
        GroupDesk::must(mb_strlen($reason) <= self::TEXT_MAX, 'reason', 'النصُّ أطولُ من ' . self::TEXT_MAX . ' حرف.');

        // قبل المعاملة: أوّلُ قراءةٍ فيها بلا قفلٍ تثبّت لقطتَها، فيُرى الصفُّ كما كان قبل قرار غيره. ومجموعةُ القوائم لا تتبدّل
        $group = GroupRun::query()->whereKey($id)->value('group_id');

        return DB::transaction(function () use ($u, $id, $do, $seen, $reason, $group) {
            CompanyGroup::query()->whereKey($group)->lockForUpdate()->value('id');   // قرارٌ واحدٌ في الوقت الواحد
            $r = self::find($u, $id);
            GroupDesk::must($r->state === 'waiting', 'seen', 'حُسمت هذه القوائمُ أو سُحبت بعد أن فتحتَها.');
            GroupDesk::must(hash_equals($r->hash, $seen), 'seen', 'ليست هذه القوائمَ التي فتحتَها. افتحها من جديد.');
            if ($do === 'withdraw') {
                abort_unless((string) $r->prepared_by === (string) $u->id, 403, 'يسحبها من أعدّها');
            } elseif ($do === 'refuse') {
                abort_unless(self::mayDecide($u, self::companiesOf($r)), 403, 'الردُّ لمن له الاعتماد');
            } else {
                $why = self::whyNotApprove($u, $r, self::companiesOf($r));
                abort_if($why !== null, 403, (string) $why);
                $changed = self::changes($u, $r);
                GroupDesk::must($changed === [], 'seen', 'تبدّل ما تحت القوائم منذ أُعدّت: ' . implode('، ', $changed) . '. ردّها لتُعدّ من جديد.');
                foreach (GroupRun::query()->where('group_id', $group)->whereDate('from_day', $r->from())->whereDate('to_day', $r->to())->where('state', 'approved')->whereNull('replaced_at')->orderBy('id')->pluck('id') as $old) GroupRun::query()->findOrFail($old)->update(['replaced_at' => now()]);
            }
            $r->update(['state' => ['approve' => 'approved', 'refuse' => 'refused', 'withdraw' => 'withdrawn'][$do], 'decided_by' => $u->id, 'decided_at' => now(), 'decision_reason' => $reason ?: null]);
            self::log($r, ['approve' => 'اعتُمدت', 'refuse' => 'رُدّت', 'withdraw' => 'سُحبت'][$do]);
            if ($do !== 'withdraw') hub_notify((string) $r->prepared_by, 'approval', ($do === 'approve' ? 'اعتُمدت' : 'رُدّت') . ' قوائمُ مجموعةِ الشركات عن ' . Statement::said($r->from(), $r->to()));

            return $r;
        }, 3);
    }

    /**
     * ما تبدّل تحت القوائم منذ جُمِّدت، مسمّىً. فارغةٌ = لو أُعدّت الآن خرجت كما هي.
     *
     * @return list<string>
     */
    public static function changes(User $u, GroupRun $r): array
    {
        $was = $r->frozen();
        $live = Statement::live(CompanyGroup::query()->findOrFail($r->group_id), $r->from(), $r->to());
        if ($live === null) return ['إعدادُ القوائم'];
        $now = $live['content'];
        $names = Groups::names($u, array_unique([...array_column($was['members'], 'company'), ...array_column($now['members'], 'company')]));
        $same = fn (mixed $a, mixed $b) => json_encode($a) === json_encode($b);
        $out = [];
        foreach (['members' => 'أعضاءُ المجموعة', 'setup' => 'إعدادُ القوائم', 'entries' => 'قيودُ المجموعة'] as $k => $label) if (! $same($was['inputs'][$k] ?? null, $now['inputs'][$k] ?? null)) $out[] = $label;
        foreach (['books' => 'دفاترُ ', 'rates' => 'أسعارُ صرف '] as $k => $label) foreach ($was['inputs'][$k] ?? [] as $c => $v) if (! $same($v, $now['inputs'][$k][$c] ?? null)) $out[] = $label . $names[$c];
        if (! $same($was['inputs']['interests'] ?? null, $now['inputs']['interests'] ?? null)) $out[] = GroupPage::seesOwners($u, array_keys($names)) ? 'نِسبُ الملكيّة' : 'شيءٌ من مدخلاتها لا يراه حسابُك';
        if (! $same($was['inputs']['dealings'] ?? null, $now['inputs']['dealings'] ?? null)) $out[] = 'ما بين الشركات';
        foreach ($now['problems'] as $p) $out[] = ($p['company'] === null ? '' : $names[$p['company']] . ': ') . $p['text'];

        return array_values(array_unique($out));
    }

    /** ما تبدّل تحت ما يزال يُقرأ: المنتظرةُ والمعتمدةُ القائمة. وما رُدّ أو استُبدل لا يُسأل عنه @return list<string> */
    public static function touched(User $u, GroupRun $r): array
    {
        return $r->state === 'waiting' || ($r->state === 'approved' && $r->replaced_at === null) ? self::changes($u, $r) : [];
    }

    /**
     * أيُّ قوائمَ معتمدةٍ تبدّل ما تحتها؟ كلُّ واحدةٍ تُبنى من جديد، فتُسأل عن أحدثها وحدَها، وغيرُها `null` حتى تُفتح.
     *
     * @param  Collection<int, GroupRun>  $runs
     * @return array<string, ?bool>
     */
    public static function marks(User $u, Collection $runs): array
    {
        $out = [];
        $left = self::MARKED;
        foreach ($runs as $r) if ($r instanceof GroupRun && $r->state === 'approved' && $r->replaced_at === null) $out[(string) $r->id] = $left-- > 0 ? self::changes($u, $r) !== [] : null;

        return $out;
    }

    private static function log(GroupRun $r, string $did): void
    {
        hub_audit(self::AUDIT, 'companies', null, $did . ' عن ' . Statement::said($r->from(), $r->to()), ['reason' => null, 'after' => ['group' => (string) $r->group_id, 'run' => (string) $r->id, 'hash' => $r->hash]]);
    }
}
