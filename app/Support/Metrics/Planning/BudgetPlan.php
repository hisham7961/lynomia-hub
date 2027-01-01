<?php

namespace App\Support\Metrics\Planning;

use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\BudgetMonth;
use App\Models\BudgetVersion;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * **موازنةُ مؤشّرٍ لشركةٍ وسنة، بنسخ.** تُكتب مسودةً، وتُرسَل، ويعتمدها غيرُ من كتبها على ما رآه بعينه.
 *
 * والمعتمدةُ لا تُعدَّل: من أراد غيرَها كتب نسخةً بعدها، فتسري من الشهر الذي اعتُمدت فيه، وما قبله يُقاس بما كان نافذاً يومَه.
 * والنسخةُ الأولى تسري على السنة كلِّها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Budgeting/Versions/{PlansInForce,Spread}.php
 */
final class BudgetPlan
{
    public const AUDIT_WRITE = 'كتابة موازنة';
    public const AUDIT_SUBMIT = 'إرسال موازنة للاعتماد';
    public const AUDIT_APPROVE = 'اعتماد موازنة';
    public const AUDIT_RETURN = 'إعادة موازنة إلى كاتبها';

    /** حالُ السجلّ في «الميزانيات» بعد إغلاقه */
    public const CLOSED = 'مغلقة';

    /** ما لا يُكتب في موازنة أساسٍ إلا من هنا */
    private const OURS = ['amount', 'currency', 'company_id', 'date_from', 'date_to', 'basis', 'basis_key', 'scope', 'project_id', 'cc_id', 'dept', 'cat', 'period'];

    private static bool $writing = false;

    // ── الحقوق ──

    /** لماذا لا يقرأ هذا الحسابُ موازنات المؤشّرات؟ والرقمُ الفعليُّ له بابُه هو */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            ! hub_can($u, 'budgets', 'v') => 'لا تملك رؤيةَ الميزانيات',
            hub_field_mode($u, 'budgets', 'amount') === 'hide' => 'مبلغُ الميزانية محجوبٌ عن دورك',
            default => null,
        };
    }

    public static function mayWrite(?User $u, string $companyId): bool
    {
        return self::denied($u) === null && CompanyAuthority::in($u, 'budgets', 'a', $companyId) && CompanyAuthority::in($u, 'budgets', 'e', $companyId) && hub_field_mode($u, 'budgets', 'amount') === '';
    }

    /** لماذا لا يعتمدها هذا الحساب؟ المعتمِدُ من يملك الاعتمادَ وليس ممّن كتبها. والمالكُ مستثنى ويُدوَّن استثناؤه */
    public static function mayNotDecide(?User $u, BudgetVersion $v): ?string
    {
        return match (true) {
            $u === null || ! TwoPeople::isPerson($u) => 'الاعتمادُ لإنسان',
            self::denied($u) !== null => self::denied($u),
            hub_needs_approval($u, 'budgets', 'e') => 'تعديلُك للميزانيات يمرّ بالموافقات، فلا تعتمد من هنا',
            hub_is_owner($u) => null,
            ! hub_approver($u) && ! CompanyAuthority::may($u, 'budgets', 'approve', (string) $v->budget_id) => 'لا تملك اعتمادَ الميزانيات',
            in_array((string) $u->id, self::authors($v), true) => TwoPeople::WHY,
            ($one = TwoPeople::oneOf($u, self::authors($v))) !== null => ApprovalWords::of($one),
            default => null,
        };
    }

    /** من كتبها أو أرسلها @return list<string> */
    private static function authors(BudgetVersion $v): array
    {
        return array_values(array_map('strval', array_filter([$v->created_by, $v->submitted_by, ...(array) $v->authors])));
    }

    // ── القراءة ──

    /** شهورُ السنة الماليّة التي تبدأ في هذا الشهر @return list<string> */
    public static function months(string $year): array
    {
        return array_map(fn (int $i) => History::shift($year, $i), range(0, 11));
    }

    /** أوّلُ شهرٍ في السنة الماليّة التي يقع فيها هذا اليوم */
    public static function yearOf(string $day): string
    {
        return substr(Books::yearStart($day), 0, 7);
    }

    /** أهو أوّلُ سنةٍ ماليّة، قريبةٍ من اليوم؟ */
    public static function isYear(string $year): bool
    {
        if (preg_match('/^\d{4}-\d{2}$/', $year) !== 1 || ! checkdate((int) substr($year, 5), 1, (int) substr($year, 0, 4))) return false;
        $now = self::yearOf(now()->toDateString());

        return in_array($year, [History::shift($now, -24), History::shift($now, -12), $now, History::shift($now, 12)], true);
    }

    public static function find(string $companyId, string $basis, string $year): ?Budget
    {
        return Budget::where('basis_key', self::key($companyId, $basis, $year))->orderBy('id')->first();
    }

    /** من أغلقها ومتى، من سجلّ التدقيق. null = ليست مغلقة @return array{by: ?string, on: ?string}|null */
    public static function closing(?Budget $b): ?array
    {
        if ($b?->status !== self::CLOSED) return null;
        foreach (AuditEntry::query()->where('module', Budget::MODULE)->where('record_id', $b->id)->where('action', 'تعديل')->orderByDesc('id')->limit(50)->get(['id', 'user_id', 'after', 'created_at']) as $e) {
            if (($e->after['status'] ?? null) === self::CLOSED) return ['by' => $e->user_id === null ? null : User::withTrashed()->whereKey($e->user_id)->value('name'), 'on' => substr((string) $e->created_at, 0, 10)];
        }

        return ['by' => null, 'on' => null];
    }

    private static function key(string $companyId, string $basis, string $year): string
    {
        return "{$companyId}|{$basis}|{$year}";
    }

    /** ما يُكتب الآن: مسودةٌ أو ما ينتظر الاعتماد */
    public static function open(Budget $b): ?BudgetVersion
    {
        return BudgetVersion::where('budget_id', $b->id)->where('state', '<>', BudgetVersion::APPROVED)->orderByDesc('number')->first();
    }

    /**
     * النافذُ في كلِّ شهر: آخرُ نسخةٍ معتمدةٍ تسري عليه.
     *
     * @return array<string, array{amount: BigDecimal, quantity: ?BigDecimal, version: int, approved_on: string, was: ?BigDecimal}> الشهرُ ⇒ ما وُوزن له، و`was` ما كان له في النسخة قبلها
     */
    public static function inForce(?Budget $b): array
    {
        if ($b === null) return [];
        $out = [];
        $all = BudgetVersion::where('budget_id', $b->id)->where('state', BudgetVersion::APPROVED)->orderBy('number')->get();
        $rows = self::rowsOf($all->pluck('id')->map('strval')->all());
        foreach ($all as $v) {
            foreach ($rows[(string) $v->id] ?? [] as $month => $m) {
                if ($month >= $v->holds_from->format('Y-m')) $out[$month] = $m + ['version' => $v->number, 'approved_on' => $v->decided_at->toDateString(), 'was' => $out[$month]['amount'] ?? null];
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, array{amount: BigDecimal, quantity: ?BigDecimal}> الشهرُ ⇒ ما كُتب له في هذه النسخة */
    public static function rows(BudgetVersion $v): array
    {
        return self::rowsOf([(string) $v->id])[(string) $v->id] ?? [];
    }

    /** @param list<string> $versions @return array<string, array<string, array{amount: BigDecimal, quantity: ?BigDecimal}>> رقمُ النسخة ⇒ شهورُها */
    public static function rowsOf(array $versions): array
    {
        $out = [];
        foreach (DB::table('budget_months')->whereIn('version_id', $versions)->orderBy('version_id')->orderBy('month')->get(['version_id', 'month', 'amount', 'quantity']) as $m) {
            $out[(string) $m->version_id][substr((string) $m->month, 0, 7)] = ['amount' => BigDecimal::of((string) $m->amount), 'quantity' => $m->quantity === null ? null : BigDecimal::of((string) $m->quantity)];
        }

        return $out;
    }

    /** بصمةُ ما يُعرض: يحملها زرُّ الاعتماد، فلا يُعتمد غيرُ ما رُئي */
    public static function fingerprint(Budget $b, BudgetVersion $v): string
    {
        $rows = array_map(fn (string $month, array $m) => $month . '=' . $m['amount']->toScale(3) . '/' . $m['quantity']?->toScale(3), array_keys($rows = self::rows($v)), $rows);

        return hash('sha256', implode('|', [$b->id, $b->basis, $b->currency, $v->number, (string) $v->note, ...$rows]));
    }

    // ── الكتابة ──
    // وكلُّ قيدِ تدقيقٍ هنا بشركة الموازنة لا بالمختارة في الشريط، ومبلغُه باسم حقله `amount`: فيحجبه ما يحجب الحقل

    /**
     * يكتب المسودة، ويبدأها إن لم تكن. وما أُرسل للاعتماد ثم عُدِّل يعود مسودة: لا يُعتمد ما تبدّل بعد إرساله.
     *
     * @param  array<string, array{amount?: mixed, quantity?: mixed}>  $rows  الشهرُ ⇒ ما كُتب له
     * @param  string|null  $seen  بصمةُ المسودة التي كانت أمامه، و'' إن لم تكن مسودة. فلا يمحو ما حفظه غيرُه في هذه الأثناء
     */
    public static function save(User $u, string $companyId, string $basis, string $year, string $currency, array $rows, ?string $note, ?string $seen = null): BudgetVersion
    {
        abort_unless(self::mayWrite($u, $companyId), 403, 'كتابةُ الموازنة تحتاج إضافةَ الميزانيات وتعديلَها');
        abort_unless(Basis::known($basis) && self::isYear($year), 404);
        $clean = self::clean($basis, $year, $currency, $rows);

        return self::writing(function () use ($u, $companyId, $basis, $year, $currency, $clean, $note, $seen) {
            $b = self::locked($companyId, $basis, $year) ?? self::start($companyId, $basis, $year, $currency);
            if (CurrencyCode::iso($b->currency) !== $currency) throw ValidationException::withMessages(['months' => 'الموازنةُ مكتوبةٌ بعملةٍ غير عملة هذا الرقم اليوم. احذفها من «الميزانيات» واكتبها من جديد.']);
            $v = self::open($b);
            self::asSeen($b, $v, $seen, 'تبدّلت هذه الموازنةُ بعد أن فتحتَ الصفحة، فلم يُحفظ ما كتبتَه وهو باقٍ في الجدول. افتح الصفحةَ من جديدٍ لترى ما حُفظ قبلك، أو احفظ ثانيةً ليحلَّ ما كتبتَه محلَّه.');
            if ($v === null) $v = BudgetVersion::create(['budget_id' => $b->id, 'number' => 1 + (int) BudgetVersion::query()->where('budget_id', $b->id)->max('number'), 'state' => BudgetVersion::DRAFT, 'created_by' => $u->id, 'authors' => []]);
            $v->update(['state' => BudgetVersion::DRAFT, 'note' => mb_substr(trim((string) $note), 0, 300) ?: null, 'authors' => array_values(array_unique([...(array) $v->authors, (string) $u->id])), 'submitted_by' => null, 'submitted_at' => null]);
            // الشهورُ الاثنا عشر كلُّها في كلِّ حفظ، وتُكتب في صفوفها: نسخةٌ احتياطيّةٌ تُستعاد لا تجد غيرَها مكانَها
            BudgetMonth::query()->upsert(array_map(fn (string $month, array $m) => ['id' => (string) Str::uuid(), 'version_id' => $v->id, 'month' => $month . '-01'] + $m, array_keys($clean), $clean), ['version_id', 'month'], ['amount', 'quantity', 'updated_at']);
            hub_audit(self::AUDIT_WRITE, 'budgets', (string) $b->id, "{$b->name}، النسخة {$v->number}", ['company_id' => $b->company_id, 'after' => ['amount' => self::total($clean)]]);

            return $v;
        });
    }

    public static function submit(User $u, Budget $b, ?string $seen = null): void
    {
        abort_unless(self::mayWrite($u, (string) $b->company_id), 403);
        self::writing(function () use ($u, $b, $seen) {
            $v = self::lockedOpen($b, BudgetVersion::DRAFT, 'لا مسودةَ تُرسَل');
            self::asSeen($b, $v, $seen, 'تبدّلت المسودةُ بعد أن فتحتَ الصفحة. راجعها ثم أرسلها.');
            $v->update(['state' => BudgetVersion::SUBMITTED, 'submitted_by' => $u->id, 'submitted_at' => now(), 'returned_why' => null]);
            hub_audit(self::AUDIT_SUBMIT, 'budgets', (string) $b->id, "{$b->name}، النسخة {$v->number}", ['company_id' => $b->company_id]);
        });
    }

    /** @param string $seen بصمةُ ما عُرض على المعتمِد */
    public static function approve(User $u, Budget $b, string $seen): void
    {
        self::writing(function () use ($u, $b, $seen) {
            $v = self::lockedOpen($b, BudgetVersion::SUBMITTED, 'لا نسخةَ تنتظر الاعتماد. لعلَّ غيرَك حسمها.');
            abort_if(($no = self::mayNotDecide($u, $v)) !== null, 403, (string) $no);
            $b->refresh();
            self::asSeen($b, $v, $seen, 'تبدّلت الموازنةُ بعد أن فتحتَ الصفحة. راجعها ثم اعتمد.');

            $year = $b->date_from->format('Y-m');
            $first = ! BudgetVersion::query()->where('budget_id', $b->id)->where('state', BudgetVersion::APPROVED)->exists();
            $from = $first ? $year : max($year, now()->format('Y-m'));
            if ($from > History::shift($year, 11)) throw ValidationException::withMessages(['seen' => 'انتهت السنة، ونسختُها النافذةُ تبقى كما كانت. لا يُعدَّل ما مضى.']);
            $v->update(['state' => BudgetVersion::APPROVED, 'holds_from' => $from . '-01', 'decided_by' => $u->id, 'decided_at' => now(), 'fingerprint' => $seen]);
            $total = self::total(self::inForce($b));
            $b->update(['amount' => $total, 'status' => 'نشطة']);
            hub_audit(self::AUDIT_APPROVE, 'budgets', (string) $b->id, "{$b->name}، النسخة {$v->number}", ['company_id' => $b->company_id, 'after' => ['amount' => $total, 'holds_from' => $from]]);
            if (in_array((string) $u->id, self::authors($v), true)) hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'budgets', (string) $b->id, $b->name, ['company_id' => $b->company_id, 'reason' => 'كاتبُ الموازنة هو من اعتمدها، وذلك للمالك وحدَه', 'after' => ['version' => $v->number]]);
        });
    }

    public static function giveBack(User $u, Budget $b, string $why, ?string $seen = null): void
    {
        $why = trim($why);
        if ($why === '') throw ValidationException::withMessages(['why' => 'اكتب ما يُصلَح قبل أن تُعاد']);
        self::writing(function () use ($u, $b, $why, $seen) {
            $v = self::lockedOpen($b, BudgetVersion::SUBMITTED, 'لا نسخةَ تنتظر الاعتماد. لعلَّ غيرَك حسمها.');
            abort_if(($no = self::mayNotDecide($u, $v)) !== null, 403, (string) $no);
            self::asSeen($b, $v, $seen, 'تبدّلت الموازنةُ بعد أن فتحتَ الصفحة. راجعها ثم أعِدها.');
            $v->update(['state' => BudgetVersion::DRAFT, 'returned_why' => mb_substr($why, 0, 300), 'submitted_by' => null, 'submitted_at' => null]);
            hub_audit(self::AUDIT_RETURN, 'budgets', (string) $b->id, "{$b->name}، النسخة {$v->number}", ['company_id' => $b->company_id, 'reason' => mb_substr($why, 0, 300)]);
        });
    }

    /**
     * يوزّع مجموعَ السنة على شهورها: بالتساوي، أو كما توزّع العامُ الماضي. والباقي من القسمة في الشهر الأخير، فالمجموعُ ما كُتب.
     *
     * @return array<string, array{amount: string}>
     */
    public static function spread(string $year, mixed $total, string $how, Track $t): array
    {
        $total = self::number($total, 'المجموع') ?? throw ValidationException::withMessages(['total' => 'اكتب مجموعَ السنة']);
        $scale = CurrencyCode::decimals((string) $t->currency);
        $months = self::months($year);
        $shares = array_fill(0, 12, BigDecimal::one());
        if ($how === 'last_year') {
            $shares = array_map(fn (string $m) => $t->isOver(History::shift($m, -12)) ? $t->actual(History::shift($m, -12)) : null, $months);
            foreach ($shares as $i => $s) if ($s === null || $s->isNegative()) throw ValidationException::withMessages(['total' => 'لا يُوزَّع كالعام الماضي: شهرُ ' . History::shift($months[$i], -12) . ($s === null ? ' غيرُ معلومٍ كاملاً' : ' سالب') . '. وزّع بالتساوي.']);
        }
        $whole = array_reduce($shares, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        if (! $whole->isPositive()) throw ValidationException::withMessages(['total' => 'العامُ الماضي صفر، فلا توزيعَ يُحتذى. وزّع بالتساوي.']);
        $left = $total;
        $out = [];
        foreach ($months as $i => $m) {
            $v = $i === 11 ? $left : $total->multipliedBy($shares[$i])->dividedBy($whole, $scale, RoundingMode::Down);
            $left = $left->minus($v);
            $out[$m] = ['amount' => (string) $v];
        }

        return $out;
    }

    // ── الحرّاس ──

    public static function guard(Budget $b): void
    {
        if (self::$writing || ($b->getOriginal('basis') === null && $b->basis === null)) return;
        if ($b->isDirty(self::OURS)) {
            throw ValidationException::withMessages(['amount' => 'هذه موازنةُ مؤشّر: مبلغُها وشركتُها وفترتُها من نسختها المعتمدة. عدّلها من «إلى أين نتجه».']);
        }
        if ($b->isDirty('status') && ($b->status === 'مسودة') === ($approved = BudgetVersion::query()->where('budget_id', $b->id)->where('state', BudgetVersion::APPROVED)->exists())) {
            throw ValidationException::withMessages(['status' => $approved ? 'اعتُمدت لهذه الموازنة نسخة، فلا تعود مسودة. ولك أن تغلقها.' : 'لم تُعتمد لهذه الموازنة نسخةٌ بعد، فتبقى مسودةً حتى تُعتمد. ولك أن تحذفها.']);
        }
    }

    /** المستعادُ من الحذف يستردّ مفتاحَه إن لم تُكتب غيرُه مكانَه */
    public static function reclaim(Budget $b): void
    {
        if ($b->basis === null || $b->company_id === null) return;
        $key = self::key((string) $b->company_id, (string) $b->basis, $b->date_from->format('Y-m'));
        if (Budget::query()->where('basis_key', $key)->exists()) throw ValidationException::withMessages(['name' => 'كُتبت موازنةٌ أخرى لهذا المؤشّر والسنة بعد حذف هذه، فلا تُستعاد']);
        $b->forceFill(['basis_key' => $key])->saveQuietly();
    }

    /**
     * صفوفُ نسخةٍ احتياطيّة قبل كتابتها. وما كُتبت بعدها موازنةٌ أخرى لمؤشّرها وسنتها يعود محذوفاً كما في `reclaim`، فلا تسقط الاستعادةُ كلُّها بمفتاحٍ مكرّر.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<string>} الصفوفُ، وأسماءُ ما عاد محذوفاً
     */
    public static function returning(array $rows): array
    {
        $keys = array_filter(array_column($rows, 'basis_key'));
        $now = $keys === [] ? [] : DB::table('budgets')->whereIn('basis_key', $keys)->pluck('id', 'basis_key')->all();
        $late = [];
        foreach ($rows as $i => $r) {
            $key = $r['basis_key'] ?? null;
            if ($key === null || ! isset($now[$key]) || $now[$key] === $r['id']) continue;
            $rows[$i] = ['basis_key' => null, 'deleted_at' => now()] + $r;
            $late[] = (string) ($r['name'] ?? '');
        }

        return [$rows, $late];
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $do
     * @return T
     */
    private static function writing(\Closure $do): mixed
    {
        return DB::transaction(function () use ($do) {
            self::$writing = true;
            try {
                return $do();
            } finally {
                self::$writing = false;
            }
        }, 3);   // كاتبان لأوّل نسخةٍ في لحظةٍ يتعانقان على المفتاح، فيُعاد لأحدهما
    }

    private static function locked(string $companyId, string $basis, string $year): ?Budget
    {
        return Budget::where('basis_key', self::key($companyId, $basis, $year))->lockForUpdate()->first();
    }

    private static function start(string $companyId, string $basis, string $year, string $currency): Budget
    {
        $end = History::shift($year, 11);
        try {
            return DB::transaction(fn () => Budget::create(['name' => Basis::ALL[$basis][2] . ' ' . (substr($year, 5) === '01' ? substr($year, 0, 4) : "{$year} إلى {$end}"), 'scope' => 'شركة', 'company_id' => $companyId, 'period' => 'سنوي',
                'date_from' => $year . '-01', 'date_to' => $end . '-' . History::daysIn($end), 'amount' => '0', 'currency' => CurrencyCode::label($currency), 'status' => 'مسودة', 'basis' => $basis, 'basis_key' => self::key($companyId, $basis, $year)]));
        } catch (UniqueConstraintViolationException) {   // سبقنا آخرُ في اللحظة نفسِها
            return self::locked($companyId, $basis, $year) ?? throw ValidationException::withMessages(['months' => 'تعذّر الحفظ. أعد المحاولة.']);
        }
    }

    /** ما كان أمام من ضغط هو ما في القاعدة الآن. null = نداءٌ بلا شاشة */
    private static function asSeen(Budget $b, ?BudgetVersion $v, ?string $seen, string $say): void
    {
        if ($seen !== null && ! hash_equals($v === null ? '' : self::fingerprint($b, $v), $seen)) throw ValidationException::withMessages(['seen' => $say]);
    }

    /** القفلُ قبل القراءة: قراران في لحظةٍ واحدة لا يحسمان نسخةً واحدة */
    private static function lockedOpen(Budget $b, string $state, string $else): BudgetVersion
    {
        Budget::query()->whereKey($b->id)->lockForUpdate()->first(['id']);
        $v = self::open($b);
        if ($v === null || $v->state !== $state) throw ValidationException::withMessages(['seen' => $else]);

        return $v;
    }

    /** @param array<string, array{amount?: mixed, quantity?: mixed}> $rows @return array<string, array{amount: string, quantity: ?string}> */
    private static function clean(string $basis, string $year, string $currency, array $rows): array
    {
        $out = $bad = [];
        $scale = CurrencyCode::decimals($currency);
        $counted = 0;
        foreach (self::months($year) as $m) {
            try {
                $amount = self::number($rows[$m]['amount'] ?? null, "مبلغ {$m}") ?? throw ValidationException::withMessages(["months.{$m}.amount" => "اكتب مبلغَ {$m}، ولو صفراً"]);
                if ($basis !== Basis::PROFIT && $amount->isNegative()) throw ValidationException::withMessages(["months.{$m}.amount" => "مبلغُ {$m} سالب، ولا يكون كذلك إلا الربح"]);
                if (! $amount->isEqualTo($amount->toScale($scale, RoundingMode::Down))) throw ValidationException::withMessages(["months.{$m}.amount" => "منازلُ {$m} أكثرُ من منازل العملة ({$scale})"]);
                $quantity = $basis === Basis::SALES ? self::number($rows[$m]['quantity'] ?? null, "قطع {$m}") : null;
                if ($quantity !== null && $quantity->isNegative()) throw ValidationException::withMessages(["months.{$m}.quantity" => "عددُ القطع في {$m} سالب"]);
                $counted += $quantity === null ? 0 : 1;
                $out[$m] = ['amount' => (string) $amount, 'quantity' => $quantity === null ? null : (string) $quantity];
            } catch (ValidationException $e) {
                $bad += $e->errors();
            }
        }
        if ($bad === [] && $counted > 0 && $counted < 12) $bad = ['months' => 'اكتب القطعَ لكلِّ الشهور أو اتركها كلَّها: بعضُها لا يُفصل به السعرُ عن الكميّة'];
        if ($bad !== []) throw ValidationException::withMessages($bad);

        return $out;
    }

    /** @throws ValidationException */
    public static function number(mixed $v, string $what, string $key = 'months'): ?BigDecimal
    {
        if (! is_scalar($v) || trim((string) $v) === '') return null;

        return Typed::number($v) ?? throw ValidationException::withMessages([$key => "{$what} ليس رقماً صالحاً. اكتب الكسرَ بنقطة: 1.5"]);
    }

    /** @param array<string, array{amount: BigDecimal|string}> $months */
    public static function total(array $months): string
    {
        return (string) array_reduce($months, fn (BigDecimal $c, array $m) => $c->plus($m['amount']), BigDecimal::zero())->toScale(3, RoundingMode::HalfUp);
    }

    public static function text(BigDecimal $v, string $currency): string
    {
        return Money::of($v, $currency)->toString();
    }
}
