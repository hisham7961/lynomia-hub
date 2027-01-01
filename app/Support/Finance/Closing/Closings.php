<?php

namespace App\Support\Finance\Closing;

use App\Models\Company;
use App\Models\User;
use App\Support\Finance\JournalPosting;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * **إقفالُ دفاتر شركةٍ حتى يوم** — يطلبه من يحرّر القيود، ويعتمده شخصٌ ثانٍ له الاعتماد، ولو كان الطالبُ المالك. ويُعيد الفتحَ
 * من له الاعتمادُ بسببٍ مكتوب. وما يمنعه القفلُ في `PeriodLock`، والقيودُ الآليّة تقرؤه من `JournalPosting::closedThrough`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Closing/{ClosingLifecycle,ClosingApproval,ClosingReopening,ClosingReadiness}.php
 */
final class Closings
{
    public const FEATURE = 'finance.period_closing';
    public const AUDIT_ASKED = 'طلب إقفال فترة';
    public const AUDIT_CLOSED = 'إقفال فترة';
    public const AUDIT_REFUSED = 'رفض إقفال فترة';
    public const AUDIT_WITHDRAWN = 'سحب طلب إقفال فترة';
    public const AUDIT_REOPENED = 'إعادة فتح فترة';
    public const STATES = ['asked' => 'ينتظر الاعتماد', 'closed' => 'مقفلة', 'refused' => 'رُفض', 'withdrawn' => 'سُحب', 'reopened' => 'أُعيد فتحُها'];
    public const TEXT_MAX = 500;

    /** ما يُطلب ⇒ أيلزمه تأكيدُ الهويّة؟ */
    /** قيدٌ أُلغي: لا يُرحَّل، فلا يمنع إقفالاً */
    private const VOID = 'ملغى';

    public const DOES = ['ask' => true, 'approve' => true, 'refuse' => false, 'withdraw' => false, 'reopen' => true];

    /** لماذا لا يفتح هذا القسم؟ */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'هذا القسمُ لفريق المنشأة',
            ! hub_can($u, 'entries', 'v') => 'لا تملك رؤيةَ القيود',
            hub_client_ids($u) !== null || hub_scoped($u) => 'حسابُك محدودٌ بعملاءَ أو مشاريع، والإقفالُ على مستوى الشركة',
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function companies(User $u): array
    {
        if (self::denied($u) !== null || ! SchemaCache::hasTable(PeriodLock::TABLE)) return [];
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, hub_company_ids($u));

        return $on === [] ? [] : Company::query()->whereIn('id', $on)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** يطلب من يحرّر القيودَ بلا موافقةٍ مسبقة */
    public static function mayAsk(User $u): bool
    {
        return TwoPeople::isPerson($u) && hub_can($u, 'entries', 'e') && ! hub_needs_approval($u, 'entries', 'e');
    }

    /** يعتمد ويعيد الفتحَ المالكُ ومن له راية الاعتماد وتحريرُ القيود */
    public static function mayDecide(User $u): bool
    {
        return TwoPeople::isPerson($u) && (hub_is_owner($u) || (hub_approver($u) && hub_can($u, 'entries', 'e')));
    }

    /** ما يمنعه من اعتماد هذا الطلب، والمالكُ غيرُ مستثنى: توقيعان من شخصين @param object $row صفُّ الطلب */
    public static function whyNotApprove(User $u, object $row): ?string
    {
        if (! self::mayDecide($u)) return 'الاعتمادُ للمالك ولمن له الاعتمادُ وتحريرُ القيود';
        if ((string) $row->asked_by === (string) $u->id) return 'من طلب الإقفالَ لا يعتمده، ولو كان المالك. يعتمده شخصٌ ثانٍ';

        return ($one = TwoPeople::samePerson($u, [(string) $row->asked_by])) === null ? null : ApprovalWords::of($one);
    }

    /**
     * @return array{through: ?string, own: ?string, setting: ?string, waiting: ?array<string, mixed>, can: array<string, bool>, why: ?string, suggest: ?string, history: list<array<string, mixed>>}
     */
    public static function state(User $u, string $companyId): array
    {
        $rows = DB::table(PeriodLock::TABLE)->where('company_id', $companyId)->orderByDesc('asked_at')->orderByDesc('id')->limit(60)->get();
        $who = User::withTrashed()->whereIn('id', $rows->flatMap(fn ($r) => [$r->asked_by, $r->decided_by, $r->reopened_by])->filter()->unique()->all())->pluck('name', 'id');
        $kept = ClosingBalances::of($companyId, $rows->whereNotNull('decided_at')->pluck('id')->map('strval')->values()->all());
        $reads = MirrorScope::deniedArea('books', $u) === null;
        $say = fn (object $r) => ['version' => isset($kept[$r->id]) ? (int) $kept[$r->id]->number : null, 'balanced' => $reads && isset($kept[$r->id]) ? ClosingBalances::balanced($kept[$r->id]) : null, 'id' => (string) $r->id, 'through' => substr((string) $r->through, 0, 10), 'state' => (string) $r->state, 'label' => self::STATES[$r->state] ?? (string) $r->state, 'note' => $r->note,
            'asked_by' => (string) ($who[$r->asked_by] ?? 'حسابٌ حُذف'), 'asked_at' => (string) $r->asked_at, 'decided_by' => $r->decided_by === null ? null : (string) ($who[$r->decided_by] ?? 'حسابٌ حُذف'), 'decided_at' => $r->decided_at,
            'decision_reason' => $r->decision_reason, 'reopened_by' => $r->reopened_by === null ? null : (string) ($who[$r->reopened_by] ?? 'حسابٌ حُذف'), 'reopened_at' => $r->reopened_at, 'reopen_reason' => $r->reopen_reason];
        $open = $rows->firstWhere('state', 'asked');
        $own = PeriodLock::through($companyId);
        $through = JournalPosting::closedThrough($companyId);
        $why = $open === null ? null : self::whyNotApprove($u, $open);

        return ['through' => $through, 'own' => $own, 'setting' => JournalPosting::closedThrough(),
            'waiting' => $open === null ? null : $say($open) + ['blockers' => self::blockers($companyId, substr((string) $open->through, 0, 10)), 'covers' => self::covers($companyId, substr((string) $open->through, 0, 10))],
            'can' => ['ask' => $open === null && self::mayAsk($u), 'approve' => $open !== null && $why === null, 'refuse' => $open !== null && self::mayDecide($u) && (string) $open->asked_by !== (string) $u->id,
                'withdraw' => $open !== null && (string) $open->asked_by === (string) $u->id, 'reopen' => $own !== null && $open === null && self::mayDecide($u)],
            'why' => $why, 'suggest' => self::suggest($through), 'history' => array_map($say, array_values($rows->where('state', '!=', 'asked')->all()))];
    }

    /** نهايةُ الشهر التالي لآخر إقفال، أو الشهرُ الماضي. null = لا شهرَ كاملاً بعده */
    private static function suggest(?string $through): ?string
    {
        $last = Carbon::now()->startOfMonth()->subDay()->toDateString();
        $next = $through === null ? $last : Carbon::parse($through)->addDay()->endOfMonth()->toDateString();

        return $next <= $last ? $next : null;
    }

    /** ما يمنع الإقفال: مسوداتٌ مؤرَّخةٌ فيه لن يُرحَّل بعده منها شيء @return array{entries: int, documents: int} */
    public static function blockers(string $companyId, string $through): array
    {
        $in = fn (string $table) => DB::table($table)->whereNull('deleted_at')->where('company_id', $companyId)->where('date', '<', Carbon::parse($through)->addDay()->toDateString());

        return ['entries' => $in('journal_entries')->where(fn ($q) => $q->whereNull('state')->orWhereNotIn('state', [JournalPosting::STATE, self::VOID]))->count(),
            'documents' => $in('fin_documents')->where('state', 'مسودة')->count()];
    }

    /** ما يُقفل بهذا الطلب بعد آخر إقفال @return array{entries: int, documents: int} */
    private static function covers(string $companyId, string $through): array
    {
        $from = PeriodLock::through($companyId);
        $in = fn (string $table) => DB::table($table)->whereNull('deleted_at')->where('company_id', $companyId)->where('date', '<', Carbon::parse($through)->addDay()->toDateString())
            ->when($from !== null, fn ($q) => $q->where('date', '>=', Carbon::parse($from)->addDay()->toDateString()))->count();

        return ['entries' => $in('journal_entries'), 'documents' => $in('fin_documents')];
    }

    /** أيملك هذا الفعلَ أصلاً؟ يُسأل قبل تأكيد الهويّة @return array{code: string, why: string}|null */
    public static function refusal(User $u, string $companyId, string $do): ?array
    {
        if (! isset(self::companies($u)[$companyId])) return ['code' => 'missing', 'why' => 'لا شركةَ بهذا الرابط ضمن ما تراه'];
        $may = match ($do) {
            'ask', 'withdraw' => self::mayAsk($u) || $do === 'withdraw',
            default => self::mayDecide($u),
        };

        return $may ? null : ['code' => 'forbidden', 'why' => $do === 'ask' ? 'طلبُ الإقفال لمن يحرّر القيود' : 'هذا للمالك ولمن له الاعتمادُ وتحريرُ القيود'];
    }

    /**
     * @param  array{through?: ?string, id?: ?string, text?: ?string}  $in
     * @return array{ok: bool, code: string, why: ?string}
     */
    public static function act(User $u, string $companyId, string $do, array $in): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why];
        if (($stop = self::refusal($u, $companyId, $do)) !== null) return $no($stop['code'], $stop['why']);
        $text = trim((string) ($in['text'] ?? '')) ?: null;
        if (mb_strlen((string) $text) > self::TEXT_MAX) return $no('text', 'النصُّ أطولُ من ' . self::TEXT_MAX . ' حرف');
        if ($text === null && in_array($do, ['refuse', 'reopen'], true)) return $no('text', $do === 'reopen' ? 'اكتب لماذا يُعاد فتحُ الفترة' : 'اكتب سببَ الرفض');

        return DB::transaction(function () use ($u, $companyId, $do, $in, $text, $no) {
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');   // طلبٌ واحدٌ وقرارٌ واحدٌ في الوقت الواحد
            $open = DB::table(PeriodLock::TABLE)->where('company_id', $companyId)->where('state', 'asked')->orderBy('id')->first();
            if ($do === 'ask') {
                if ($open !== null) return $no('open', 'لهذه الشركة طلبُ إقفالٍ ينتظر الاعتماد');
                $through = (string) ($in['through'] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $through) !== 1 || ! checkdate((int) substr($through, 5, 2), (int) substr($through, 8, 2), (int) substr($through, 0, 4))) return $no('through', 'اختر آخرَ يومٍ في الفترة');
                if ($through >= now()->toDateString()) return $no('through', 'لا يُقفل يومٌ لم ينتهِ. اختر أمسِ أو ما قبله');
                if (($was = JournalPosting::closedThrough($companyId)) !== null && $through <= $was) return $no('through', "الدفاترُ مقفلةٌ حتى {$was}. اختر يوماً بعده");
                if (($b = self::blocked($companyId, $through)) !== null) return $no('blocked', $b);
                $id = (string) \Illuminate\Support\Str::uuid();
                DB::table(PeriodLock::TABLE)->insert(['id' => $id, 'company_id' => $companyId, 'through' => $through, 'state' => 'asked', 'note' => $text, 'asked_by' => $u->id, 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                self::write(self::AUDIT_ASKED, $companyId, $through, $text);
                foreach (hub_approvers() as $id) {
                    $a = (string) $id === (string) $u->id ? null : User::with('role')->find($id);
                    if ($a !== null && isset(self::companies($a)[$companyId]) && self::mayDecide($a)) hub_notify($a->id, 'approval', 'طلبُ إقفال دفاتر ' . self::company($companyId) . " حتى {$through} ينتظر اعتمادك");
                }

                return ['ok' => true, 'code' => 'asked', 'why' => null];
            }
            if ($do === 'reopen') {
                $last = DB::table(PeriodLock::TABLE)->where('company_id', $companyId)->where('state', PeriodLock::CLOSED)->orderByDesc('through')->orderByDesc('decided_at')->orderByDesc('id')->first();
                if ($last === null || (string) $last->id !== (string) ($in['id'] ?? '')) return $no('changed', 'تبدّل آخرُ إقفالٍ بعد أن فتحتَ الصفحة. اقرأ ما فيها ثم قرّر');
                if ($open !== null) return $no('open', 'احسم طلبَ الإقفال المنتظر أوّلاً');
                DB::table(PeriodLock::TABLE)->where('id', $last->id)->update(['state' => 'reopened', 'reopened_by' => $u->id, 'reopened_at' => now(), 'reopen_reason' => $text, 'updated_at' => now()]);
                self::write(self::AUDIT_REOPENED, $companyId, substr((string) $last->through, 0, 10), $text);
                foreach (array_unique([(string) $last->asked_by, (string) $last->decided_by]) as $id) if ($id !== '' && $id !== (string) $u->id) hub_notify($id, 'approval', 'أُعيد فتحُ دفاتر ' . self::company($companyId) . ' المقفلة حتى ' . substr((string) $last->through, 0, 10));

                return ['ok' => true, 'code' => 'reopened', 'why' => null];
            }

            if ($open === null || (string) $open->id !== (string) ($in['id'] ?? '')) return $no('changed', 'حُسم هذا الطلبُ أو سُحب بعد أن فتحتَ الصفحة');
            $through = substr((string) $open->through, 0, 10);
            if ($do === 'withdraw' && (string) $open->asked_by !== (string) $u->id) return $no('forbidden', 'يسحبه من طلبه');
            if ($do === 'approve') {
                if (($why = self::whyNotApprove($u, $open)) !== null) return $no('second', $why);
                if (($b = self::blocked($companyId, $through)) !== null) return $no('blocked', $b);
            }
            [$state, $action] = ['approve' => [PeriodLock::CLOSED, self::AUDIT_CLOSED], 'refuse' => ['refused', self::AUDIT_REFUSED], 'withdraw' => ['withdrawn', self::AUDIT_WITHDRAWN]][$do];
            DB::table(PeriodLock::TABLE)->where('id', $open->id)->update(['state' => $state, 'decided_by' => $u->id, 'decided_at' => now(), 'decision_reason' => $text, 'updated_at' => now()]);
            if ($do === 'approve') ClosingBalances::take((string) $open->id, $companyId, $through);
            self::write($action, $companyId, $through, $text);
            if ($do !== 'withdraw') hub_notify((string) $open->asked_by, 'approval', ($do === 'approve' ? 'اعتُمد' : 'رُفض') . ' إقفالُ دفاتر ' . self::company($companyId) . " حتى {$through}");

            return ['ok' => true, 'code' => $state, 'why' => null];
        }, 3);
    }

    private static function blocked(string $companyId, string $through): ?string
    {
        ['entries' => $e, 'documents' => $d] = self::blockers($companyId, $through);

        return $e + $d === 0 ? null : "في الفترة مسودات: قيودٌ {$e} ومستنداتٌ {$d}. رحّلها أو انقل تاريخَها أو احذفها، فلن يُكتب فيها بعد الإقفال";
    }

    private static function company(string $id): string
    {
        return (string) Company::query()->whereKey($id)->value('name_ar');
    }

    private static function write(string $action, string $companyId, string $through, ?string $text): void
    {
        hub_audit($action, 'entries', null, self::company($companyId) . " حتى {$through}", ['company_id' => $companyId, 'reason' => $text === null ? null : mb_substr($text, 0, 400), 'after' => ['حتى' => $through]]);
    }
}
