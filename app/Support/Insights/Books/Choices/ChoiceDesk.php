<?php

namespace App\Support\Insights\Books\Choices;

use App\Models\Company;
use App\Models\User;
use App\Support\Finance\Closing\Closings;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\AccountRoles;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\Choices\Subject;
use App\Support\Metrics\Books\Choices\TaxKinds;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **يختار محاسبٌ ويعتمد شخصٌ ثانٍ** — تصنيفُ الضرائب (B-020) ودورُ حسابات المالك والقروض (E-056). لا يسري قولُ واحدٍ وحدَه ولو
 * كان المالك، ولا يُقترح شيءٌ من اسم، ولا يُكتب شيءٌ في أودو. وما قيل لا يُمحى: يُستبدل بقولٍ أحدثَ اعتُمد مثلَه.
 */
final class ChoiceDesk
{
    public const AUDIT_ASKED = 'اقتراح تصنيف في الدفاتر';
    public const AUDIT_CONFIRMED = 'اعتماد تصنيف في الدفاتر';
    public const AUDIT_REFUSED = 'رفض تصنيف في الدفاتر';
    public const AUDIT_WITHDRAWN = 'سحب تصنيف في الدفاتر';
    public const NOTE_MAX = 300;
    private const MOVED = 'تبدّل في أودو منذ اقتُرح. يُسحب أو يُرفض ثم يُقترح من جديد';

    /** @var array<string, class-string<Subject>> */
    public const SUBJECTS = ['tax' => TaxKinds::class, 'role' => AccountRoles::class];

    public const TITLES = ['tax' => 'أنواع الضرائب', 'role' => 'حسابات المالك والقروض'];

    /** ما يُطلب ⇒ أيلزمه تأكيدُ الهويّة؟ */
    public const DOES = ['ask' => false, 'confirm' => true, 'refuse' => false, 'withdraw' => false];

    public const STATES = ['asked' => 'ينتظر شخصاً ثانياً', 'confirmed' => 'معتمد', 'refused' => 'رُفض', 'withdrawn' => 'سُحب', 'replaced' => 'استُبدل'];

    /** @return array<string, string> شركاتٌ مفعَّلٌ لها هذا ويقرأ دفاترَها @param string $of `tax` أو `role` */
    public static function companies(User $u, string $of): array
    {
        $subject = self::SUBJECTS[$of] ?? null;
        if ($subject === null || ! SchemaCache::hasTable(Confirmed::TABLE) || ($of === 'tax' && (! SchemaCache::hasTable('odoo_taxes') || ! Books::seesTax($u)))) return [];

        return array_filter(BooksScreen::companies($u), fn (string $id) => Confirmed::on($subject, $id), ARRAY_FILTER_USE_KEY);
    }

    /** ما يُفتح لهذا القارئ من القسمين @return list<string> */
    public static function open(User $u): array
    {
        return array_values(array_filter(array_keys(self::SUBJECTS), fn (string $of) => self::companies($u, $of) !== []));
    }

    /**
     * @return array{stop: ?string, rows: list<array<string, mixed>>, choices: array<string, string>, rest: list<array{key: string, label: string, allowed: list<string>}>, waiting: int, unsaid: int, can: array{ask: bool, decide: bool}}
     *         `rest` حساباتٌ لم يُقل فيها شيء: تُعرض في قائمة الاختيار لا في الجدول
     */
    public static function state(User $u, Books $b, string $of): array
    {
        $subject = self::SUBJECTS[$of];
        $out = ['stop' => null, 'rows' => [], 'choices' => $subject::names(), 'rest' => [], 'waiting' => 0, 'unsaid' => 0, 'can' => ['ask' => Closings::mayAsk($u), 'decide' => Closings::mayDecide($u)]];
        $w = $b->at('books', now()->subDay()->toDateString());
        if ($w->stop !== null) return ['stop' => (string) $b->frame('profit', $w)['reason']] + $out;
        $said = Confirmed::rows($b, $subject, array_keys(self::STATES));
        $inForce = Confirmed::of($b, $subject);
        $all = Confirmed::subjects($b, $subject);
        if ($of === 'tax' && $all === [] && ! self::read($b)) return ['stop' => 'لم تُستورد الضرائبُ من أودو بعد'] + $out;
        $people = [];
        foreach ($said as $rows) foreach ($rows as $r) array_push($people, $r->asked_by, $r->decided_by);
        $who = User::withTrashed()->whereIn('id', array_values(array_unique(array_filter($people))))->pluck('name', 'id')->all();
        foreach ($all as $key => $x) {
            $may = $subject::allowed($x);
            $rows = $said[$key] ?? [];
            if ($of === 'role' && $rows === []) {
                if ($may !== []) $out['rest'][] = ['key' => $key, 'label' => trim(($x->code ?? '') . ' ' . $x->name), 'allowed' => $may];
                continue;
            }
            $asked = self::first($rows, 'asked');
            $was = self::first($rows, 'confirmed');
            $sure = $inForce[$key] ?? null;
            $why = $asked === null ? null : self::whyNot($u, $asked) ?? (self::moved($subject, $x, $asked) ? self::MOVED : null);
            $out['rows'][] = ['key' => $key, 'code' => $x->code ?? null, 'name' => (string) $x->name, 'facts' => self::said($subject, $x), 'allowed' => $may,
                'choice' => $sure === null || $sure->choice === Confirmed::NONE ? null : (string) $sure->choice, 'choice_label' => $sure === null ? null : self::name($subject, (string) $sure->choice), 'confirmed' => $sure === null ? null : self::told($sure, $who),
                // اعتُمد ثم تبدّل ما يقوله أودو فيه: لا يسري حتى يُقال من جديد
                'lapsed' => $sure === null && $was !== null && $was->choice !== Confirmed::NONE ? self::name($subject, (string) $was->choice) : null,
                'asked' => $asked === null ? null : self::told($asked, $who) + ['id' => (string) $asked->id, 'choice' => (string) $asked->choice, 'label' => self::name($subject, (string) $asked->choice), 'why' => $why,
                    'confirm' => $why === null, 'refuse' => Closings::mayDecide($u) && (string) $asked->asked_by !== (string) $u->id, 'withdraw' => (string) $asked->asked_by === (string) $u->id]];
            $out['waiting'] += $asked === null ? 0 : 1;
            $out['unsaid'] += $sure === null && $asked === null && $may !== [] ? 1 : 0;
        }
        usort($out['rows'], fn (array $x, array $y) => [$x['asked'] === null, $x['choice'] !== null, $x['allowed'] === [], (string) $x['code'], $x['name'], $x['key']] <=> [$y['asked'] === null, $y['choice'] !== null, $y['allowed'] === [], (string) $y['code'], $y['name'], $y['key']]);

        return $out;
    }

    /** اكتمل استيرادُ الضرائب مرّةً في كلِّ حساب؟ */
    private static function read(Books $b): bool
    {
        foreach ($b->sources as $s) if (! DB::table('odoo_sync_cursors')->where('connection_id', $s->connection_id)->where('entity', 'taxes@' . $s->odoo_id)->whereNotNull('first_completed_at')->exists()) return false;

        return true;
    }

    /** أيملك هذا الفعلَ أصلاً؟ يُسأل قبل تأكيد الهويّة @return array{code: string, why: string}|null */
    public static function refusal(User $u, string $companyId, string $of, string $do): ?array
    {
        if (! isset(self::companies($u, $of)[$companyId])) return ['code' => 'missing', 'why' => 'لا شيءَ بهذا الرابط ضمن ما تراه'];
        if ($do === 'withdraw') return null;
        if ($do === 'ask') return Closings::mayAsk($u) ? null : ['code' => 'forbidden', 'why' => 'التصنيفُ لمن يحرّر القيود'];

        return Closings::mayDecide($u) ? null : ['code' => 'forbidden', 'why' => 'الاعتمادُ للمالك ولمن له الاعتمادُ وتحريرُ القيود'];
    }

    /**
     * @param  array{key?: ?string, choice?: ?string, id?: ?string, text?: ?string}  $in
     * @return array{ok: bool, code: string, why: ?string}
     */
    public static function act(User $u, string $companyId, string $of, string $do, array $in): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why];
        if (($stop = self::refusal($u, $companyId, $of, $do)) !== null) return $no($stop['code'], $stop['why']);
        $text = trim((string) ($in['text'] ?? '')) ?: null;
        if (mb_strlen((string) $text) > self::NOTE_MAX) return $no('text', 'الملاحظةُ أطولُ من ' . self::NOTE_MAX . ' حرف');
        if ($text === null && $do === 'refuse') return $no('text', 'اكتب سببَ الرفض');
        $subject = self::SUBJECTS[$of];
        $b = Books::for($u, $companyId);
        $all = Confirmed::subjects($b, $subject);

        return $do === 'ask' ? self::ask($u, $b, $subject, $all, (string) ($in['key'] ?? ''), (string) ($in['choice'] ?? ''), $text) : self::decide($u, $b, $subject, $all, $do, (string) ($in['id'] ?? ''), $text);
    }

    /**
     * @param  class-string<Subject>  $subject
     * @param  array<string, object>  $all
     * @return array{ok: bool, code: string, why: ?string}
     */
    private static function ask(User $u, Books $b, string $subject, array $all, string $key, string $choice, ?string $text): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why];
        $x = $all[$key] ?? null;
        $source = $b->ledger->sources->firstWhere('id', explode(':', $key)[0]);
        if ($x === null || $source === null) return $no('missing', 'لا شيءَ بهذا الرابط ضمن ما تراه');
        if ($choice !== Confirmed::NONE && ! in_array($choice, $subject::allowed($x), true)) return $no('choice', 'اختر من القائمة ما يقبله هذا');
        $at = ['company_id' => $b->companyId, 'connection_id' => (string) $source->connection_id, 'subject' => $subject::key(), 'subject_odoo_id' => (int) $x->odoo_id];

        return DB::transaction(function () use ($u, $at, $subject, $choice, $text, $x, $no) {
            Company::query()->whereKey($at['company_id'])->lockForUpdate()->value('id');
            if (DB::table(Confirmed::TABLE)->where($at)->where('state', 'asked')->exists()) return $no('open', 'فيه اقتراحٌ ينتظر شخصاً ثانياً. يُعتمد أو يُرفض أو يسحبه صاحبُه أوّلاً');
            $was = DB::table(Confirmed::TABLE)->where($at)->where('state', 'confirmed')->orderByDesc('decided_at')->orderByDesc('id')->first();
            if (($was->choice ?? Confirmed::NONE) === $choice && ($was === null || $was->facts === $subject::facts($x))) return $no('same', $was === null ? 'لا تصنيفَ له ليُزال' : 'هذا هو المعتمدُ الآن');
            DB::table(Confirmed::TABLE)->insert($at + ['id' => (string) Str::uuid(), 'choice' => $choice, 'facts' => $subject::facts($x), 'shown' => self::shown($subject, $x), 'note' => $text, 'state' => 'asked', 'asked_by' => $u->id, 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            self::write(self::AUDIT_ASKED, $at['company_id'], $x, $subject, $was->choice ?? Confirmed::NONE, $choice);
            foreach (hub_approvers() as $id) {
                $a = (string) $id === (string) $u->id ? null : User::with('role')->find($id);
                if ($a !== null && isset(self::companies($a, $at['subject'])[$at['company_id']]) && Closings::mayDecide($a)) hub_notify($a->id, 'approval', 'تصنيفٌ في «' . self::TITLES[$at['subject']] . '» ينتظر اعتمادَك');
            }

            return ['ok' => true, 'code' => 'asked', 'why' => null];
        }, 3);
    }

    /**
     * @param  class-string<Subject>  $subject
     * @param  array<string, object>  $all
     * @return array{ok: bool, code: string, why: ?string}
     */
    private static function decide(User $u, Books $b, string $subject, array $all, string $do, string $id, ?string $text): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why];
        // القولُ يُقرأ من حيث تقرؤه الشاشة: ما خرج مصدرُه عن هذا القارئ لا يُحسم
        $mine = null;
        foreach (Confirmed::rows($b, $subject, ['asked']) as $key => $rows) foreach ($rows as $r) if ((string) $r->id === $id) $mine = $key;

        return DB::transaction(function () use ($u, $b, $subject, $all, $do, $id, $text, $mine, $no) {
            Company::query()->whereKey($b->companyId)->lockForUpdate()->value('id');
            $r = $mine === null ? null : DB::table(Confirmed::TABLE)->where('id', $id)->where('company_id', $b->companyId)->where('state', 'asked')->first();
            if ($r === null) return $no('changed', 'حُسم هذا الاقتراحُ أو سُحب بعد أن فتحتَ الصفحة');
            $x = $all[$mine];
            if ($do === 'withdraw' && (string) $r->asked_by !== (string) $u->id) return $no('forbidden', 'يسحبه من اقترحه');
            if ($do === 'refuse' && (string) $r->asked_by === (string) $u->id) return $no('forbidden', 'اقتراحُك تسحبه ولا ترفضه');
            $at = ['company_id' => $r->company_id, 'connection_id' => $r->connection_id, 'subject' => $r->subject, 'subject_odoo_id' => $r->subject_odoo_id];
            $was = DB::table(Confirmed::TABLE)->where($at)->where('state', 'confirmed')->orderByDesc('decided_at')->orderByDesc('id')->first();
            if ($do === 'confirm') {
                if (($why = self::whyNot($u, $r)) !== null) return $no('second', $why);
                if (self::moved($subject, $x, $r)) return $no('moved', self::MOVED);
                DB::table(Confirmed::TABLE)->where($at)->where('state', 'confirmed')->update(['state' => 'replaced', 'updated_at' => now()]);
            }
            [$state, $action] = ['confirm' => ['confirmed', self::AUDIT_CONFIRMED], 'refuse' => ['refused', self::AUDIT_REFUSED], 'withdraw' => ['withdrawn', self::AUDIT_WITHDRAWN]][$do];
            DB::table(Confirmed::TABLE)->where('id', $id)->update(['state' => $state, 'decided_by' => $u->id, 'decided_at' => now(), 'decision_note' => $text, 'updated_at' => now()]);
            self::write($action, (string) $r->company_id, $x, $subject, $was->choice ?? Confirmed::NONE, (string) $r->choice);
            if ($do !== 'withdraw') hub_notify((string) $r->asked_by, 'approval', ($do === 'confirm' ? 'اعتُمد' : 'رُفض') . ' ما اقترحتَه في «' . self::TITLES[(string) $r->subject] . '»');

            return ['ok' => true, 'code' => $state, 'why' => null];
        }, 3);
    }

    /** ما يظهر في صفِّه غيرَ اسمه @param class-string<Subject> $subject */
    private static function said(string $subject, object $x): string
    {
        return $subject === TaxKinds::class ? self::taxSaid($x) : \App\Support\Metrics\Books\AccountKinds::label($x->kind);
    }

    /** ما رآه من اقترح: الرمزُ والاسمُ وما يقوله أودو فيه @param class-string<Subject> $subject */
    private static function shown(string $subject, object $x): string
    {
        return mb_substr(implode(' | ', [(string) ($x->code ?? ''), (string) $x->name, self::said($subject, $x)]), 0, 500);
    }

    /** أتبدّل منذ اقتُرح؟ رقمُه في أودو هو هو، وقد صار شيئاً آخر @param class-string<Subject> $subject */
    private static function moved(string $subject, object $x, object $r): bool
    {
        return $subject::facts($x) !== (string) $r->facts || self::shown($subject, $x) !== (string) $r->shown;
    }

    /** ما يمنعه من الاعتماد، والمالكُ غيرُ مستثنى: قولان من شخصين */
    private static function whyNot(User $u, object $r): ?string
    {
        if (! Closings::mayDecide($u)) return 'الاعتمادُ للمالك ولمن له الاعتمادُ وتحريرُ القيود';
        if ((string) $r->asked_by === (string) $u->id) return 'من اقترحه لا يعتمده، ولو كان المالك';

        return ($one = TwoPeople::samePerson($u, [(string) $r->asked_by])) === null ? null : ApprovalWords::of($one);
    }

    /** @param list<object> $rows */
    private static function first(array $rows, string $state): ?object
    {
        foreach ($rows as $r) if ($r->state === $state) return $r;

        return null;
    }

    /** @param class-string<Subject> $subject */
    private static function name(string $subject, string $choice): string
    {
        return $choice === Confirmed::NONE ? 'بلا تصنيف' : ($subject::names()[$choice] ?? $choice);
    }

    /** @param array<array-key, mixed> $who @return array{by: string, at: string, second: ?string, second_at: ?string, note: ?string} */
    private static function told(object $r, array $who): array
    {
        return ['by' => (string) ($who[$r->asked_by] ?? 'حسابٌ حُذف'), 'at' => (string) $r->asked_at, 'second' => $r->decided_by === null ? null : (string) ($who[$r->decided_by] ?? 'حسابٌ حُذف'), 'second_at' => $r->decided_at, 'note' => $r->note];
    }

    private static function taxSaid(object $t): string
    {
        $side = ['sale' => 'على المبيعات', 'purchase' => 'على المشتريات', 'none' => 'داخل مجموعةٍ أو تسوية'][$t->side ?? ''] ?? 'لا يُعرف جانبُها';
        $is = TaxKinds::proven($t);
        $of = match ($is) {
            TaxKinds::RATED => TaxKinds::plain((string) $t->rate) . '٪',
            TaxKinds::FIXED => TaxKinds::SAID[$is] . ($t->rate === null ? '' : ' ' . TaxKinds::plain((string) $t->rate)),
            default => TaxKinds::SAID[$is],
        };

        return "{$side}، {$of}" . ($t->included === null ? '' : ((bool) $t->included ? '، داخلةٌ في السعر' : '')) . ((bool) $t->active ? '' : '، مؤرشفة');
    }

    /** @param class-string<Subject> $subject */
    private static function write(string $action, string $companyId, object $x, string $subject, string $before, string $after): void
    {
        hub_audit($action, 'entries', null, mb_substr(trim(($x->code ?? '') . ' ' . $x->name), 0, 300), ['company_id' => $companyId, 'before' => ['التصنيف' => self::name($subject, $before)], 'after' => ['التصنيف' => self::name($subject, $after)]]);
    }
}
