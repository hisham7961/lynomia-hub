<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * ملاحظاتُ تدقيق الدفاتر لمن يقرأ دفاترَ الشركة: قارئٌ واحدٌ للويب والجوال والمساعد.
 *
 * ما هو عن رصيد البنك لا يصل من حُجب عنه، ويُقال له إن فحصاً حُجب. واسمُ الطرف من المرآة لمن يرى الأسماء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/{FindingRegister,Evidence,Link}.php
 */
final class BooksFindings
{
    public const STATES = ['waiting' => 'تنتظر قراراً', 'said' => 'قيل فيها', 'gone' => 'زالت'];
    public const PER_PAGE = 25;

    /** @return array<string, string> */
    public static function companies(User $u): array
    {
        $on = CompanyFeatures::onlyEnabled(BooksAudit::FEATURE);   // المفعَّلُ أوّلاً: لا تُسأل حقوقٌ لشاشةٍ لم تُفعَّل لأحد

        return $on === [] ? [] : array_intersect_key(BooksScreen::companies($u), array_flip($on));
    }

    /** ما في السجلِّ عن مصادر هذه الشركة اليوم: مصدرٌ فُكّ ربطُه لا تُفتح سجلاتُه */
    private static function all(string $companyId): Builder
    {
        return DB::table('books_findings')->where('company_id', $companyId)->whereIn('check_key', array_keys(AuditCatalogue::on($companyId)))
            ->whereIn('odoo_company_id', MirrorScope::areaForCompany(Books::AREA, $companyId)->pluck('id')->all());
    }

    /** ما ينتظر قراراً، بلا نظرٍ إلى قارئه: للراصد وحدَه */
    public static function waiting(string $companyId): Builder
    {
        return self::in(self::all($companyId), 'waiting');
    }

    /** القرارُ قائمٌ ما بقي السجلُّ على ما كان عليه حين قيل */
    private static function in(Builder $q, string $state): Builder
    {
        return match ($state) {
            'gone' => $q->whereNotNull('gone_at'),
            'said' => $q->whereNull('gone_at')->whereNotNull('decision')->whereColumn('decided_state', 'state'),
            default => $q->whereNull('gone_at')->where(fn ($w) => $w->whereNull('decision')->orWhereColumn('decided_state', '<>', 'state')),
        };
    }

    /** فحوصٌ لا يقرؤها هذا القارئ @return list<string> */
    private static function kept(Books $b): array
    {
        return [...($b->cash ? [] : AuditCatalogue::withCash()), ...($b->costs ? [] : AuditCatalogue::withCost())];
    }

    private static function readable(Books $b): Builder
    {
        return self::all($b->companyId)->whereNotIn('check_key', self::kept($b));
    }

    /** @return array{waiting: int, said: int, gone: int} */
    public static function counts(Books $b): array
    {
        return ['waiting' => self::in(self::readable($b), 'waiting')->count(), 'said' => self::in(self::readable($b), 'said')->count(), 'gone' => self::in(self::readable($b), 'gone')->count()];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> الأشدُّ أوّلاً، ثم الأحدث */
    public static function page(Books $b, User $u, string $state, ?string $check, int $page = 1, int $per = self::PER_PAGE): LengthAwarePaginator
    {
        $q = self::in(self::readable($b), $state)->when($check, fn ($q, $k) => $q->where('check_key', $k));
        $n = (clone $q)->count();
        $rank = array_flip(array_keys(AuditCatalogue::SEVERITY));
        $case = 'case check_key ' . implode(' ', array_map(fn (string $k, array $c) => "when '{$k}' then {$rank[$c['severity']]}", array_keys(AuditCatalogue::ALL), AuditCatalogue::ALL)) . ' else 9 end';
        $rows = $q->orderByRaw($case)->orderByDesc('day')->orderBy('check_key')->orderBy('id')->forPage($page, $per)->get()->all();

        return new LengthAwarePaginator(self::present($b, $u, $rows), $n, $per, $page);
    }

    /**
     * الفحوصُ بترتيبها: ما ينتظر في كلٍّ منها، وما قيل عن كلِّ سنة. وما لم يُسأل بعد يُقال إنه لم يُسأل.
     *
     * @return list<array<string, mixed>>
     */
    public static function checks(Books $b): array
    {
        $waiting = self::in(self::readable($b), 'waiting')->groupBy('check_key')->selectRaw('check_key, count(*) as n')->pluck('n', 'check_key');
        $runs = DB::table('books_checks')->where('company_id', $b->companyId)->orderByDesc('from_day')->get()->groupBy('check_key');
        $out = [];
        foreach (array_diff_key(AuditCatalogue::on($b->companyId), array_flip(self::kept($b))) as $k => $c) {
            $years = [];
            foreach ($runs[$k] ?? [] as $r) $years[] = ['year' => str_starts_with((string) $r->from_day, substr(BooksAudit::NOW, 0, 4)) ? null : substr((string) $r->from_day, 0, 4), 'to' => substr((string) $r->to_day, 0, 10), 'status' => (string) $r->status, 'code' => $r->code, 'said' => $r->said,
                'examined' => (int) $r->examined, 'affected' => (int) $r->affected, 'notes' => array_values((array) json_decode((string) $r->notes, true)), 'at' => (string) $r->checked_at];
            $n = (int) ($waiting[$k] ?? 0);
            // حالُ الفحص كلِّه: ما ينتظر أوّلاً، ثم حالُ أحدث مدّة. و«لا سجلَّ من هذا الصنف» ليس سلامةً ولا عطلاً
            $out[] = ['key' => $k, 'title' => $c['title'], 'severity' => $c['severity'], 'severity_label' => AuditCatalogue::SEVERITY[$c['severity']], 'sure' => $c['sure'], 'rule' => $c['rule'], 'do' => $c['do'], 'now' => $c['now'] ?? false,
                'waiting' => $n, 'status' => $n > 0 ? AuditAnswer::FOUND : ($years[0]['status'] ?? 'pending'), 'why' => $years[0]['said'] ?? null, 'years' => $years];
        }

        return $out;
    }

    /** فحوصٌ حُجبت عن هذا القارئ بأسمائها @return list<string> */
    public static function hidden(Books $b): array
    {
        return array_values(array_map(fn (array $c) => $c['title'], array_intersect_key(AuditCatalogue::on($b->companyId), array_flip(self::kept($b)))));
    }

    /** ملاحظةٌ واحدةٌ بمستندها ودليلها وما قيل فيها. null = ليست له @return array{books: Books, finding: array<string, mixed>, document: array<string, mixed>, why: ?string}|null */
    public static function one(User $u, string $id): ?array
    {
        $company = (string) DB::table('books_findings')->where('id', $id)->value('company_id');
        if ($company === '' || ! isset(self::companies($u)[$company])) return null;
        $b = Books::for($u, $company);
        $f = self::readable($b)->where('id', $id)->orderBy('id')->first();
        if ($f === null) return null;

        return ['books' => $b, 'finding' => self::present($b, $u, [$f])[0], 'document' => FindingDocument::of($b, $f), 'why' => FindingDecision::why($u, $b, $f)];
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function present(Books $b, User $u, array $rows): array
    {
        $names = $b->names ? Aging::partners($b, array_map(fn ($f) => [(string) $f->odoo_company_id, $f->partner_odoo_id], $rows)) : [];
        $people = User::withTrashed()->whereIn('id', array_filter(array_column($rows, 'decided_by')))->pluck('name', 'id');
        $tasks = hub_scope(Task::query(), 'tasks', $u)->whereIn('id', array_filter(array_column($rows, 'task_id')))->get(['id', 'title', 'status'])->keyBy('id');

        return array_map(function (object $f) use ($b, $names, $people, $tasks) {
            $c = AuditCatalogue::of($f->check_key);
            $t = $f->task_id === null ? null : ($tasks[$f->task_id] ?? null);
            $holds = $f->decision !== null && $f->decided_state === $f->state;

            return ['id' => (string) $f->id, 'check' => $f->check_key, 'title' => $c['title'], 'severity' => $c['severity'], 'severity_label' => AuditCatalogue::SEVERITY[$c['severity']], 'sure' => $c['sure'],
                'condition' => $c['conditions'][$f->found_as] ?? $f->found_as, 'kind' => $f->kind, 'reference' => $f->reference, 'day' => $f->day === null ? null : substr((string) $f->day, 0, 10),
                'amount' => $f->amount === null || (! $b->taxes && DocumentChecks::amountTells($f)) ? null : AuditScope::plain($f->amount), 'currency' => $f->currency_code, 'amount_label' => AuditCatalogue::amount($f->found_as), 'facts' => array_values(array_filter((array) json_decode((string) $f->facts, true), fn ($x) => $b->taxes || ! DocumentChecks::factTells($f, (array) $x))),
                'party' => $names["{$f->odoo_company_id}:{$f->partner_odoo_id}"] ?? null, 'party_hidden' => $f->partner_odoo_id !== null && ! $b->names,
                'rule' => $c['rule'], 'do' => $c['do'], 'open' => $f->open === null ? null : array_map('strval', (array) json_decode((string) $f->open, true)), 'seen' => $b->taxes ? $f->state : FindingDecision::sum($f->state),
                'state' => $f->gone_at !== null ? 'gone' : ($holds ? 'said' : 'waiting'), 'first_seen' => (string) $f->first_seen_at, 'gone_at' => $f->gone_at, 'back_at' => $f->back_at,
                // قرارٌ على ما كان: يُعرض مع قوله إن السجلَّ تبدّل بعده
                'decision' => $f->decision === null ? null : ['what' => $f->decision, 'label' => FindingDecision::WHAT[$f->decision][0] ?? $f->decision, 'reason' => $f->reason, 'by' => $people[$f->decided_by] ?? null, 'at' => (string) $f->decided_at, 'holds' => $holds],
                'task' => $t === null ? null : ['id' => (string) $t->id, 'title' => (string) $t->title, 'status' => (string) $t->status, 'open' => ! hub_is_closed($t->status)], 'has_task' => $f->task_id !== null];
        }, $rows);
    }
}
