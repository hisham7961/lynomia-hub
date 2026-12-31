<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Platform\ApprovalResult;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Approvals/KeepsStepsApart.php
 *
 * **السلسلةُ بالترتيب** — بإعدادٍ مطفأ (`approval.chain_ordered`): يوافق كلُّ واحدٍ في دوره، ولا يُعتمد الطلبُ
 * إلا بعد الأخير، ومن وافق في خطوةٍ لا يوافق في أخرى، والرفضُ في أيِّ خطوةٍ يغلقه.
 *
 * الخطواتُ: أعضاءُ «مسار الموافقة» كما رُتّبوا، ثم «الموافق المطلوب» إن لم يكن منهم. وصاحبُ الطلب لا خطوةَ له.
 * ومن غاب يأخذ خطوتَه مالكُ النظام وحدَه، ويُسجَّل استثناءً.
 *
 * العلامةُ على الطلب لا على الإعداد: ما قُدّم قبل تشغيله يحسمه أيُّ عضوٍ وحدَه كما كان، وما قُدّم به يبقى
 * متتابعاً ولو أُطفئ. والعمليةُ المحمية لا سلسلةَ لها.
 */
final class ApprovalChain
{
    public const IN_PLACE = 'استثناء المالك: خطوةُ غيره في سلسلة الموافقة';

    /** نوعُ إشعار «وصل إليك الدور» — يسقط من المؤجَّل إن انتقل الدورُ قبل إرساله */
    public const TURN = 'approval_turn';

    private const ORDERED = 'ordered';

    public static function on(): bool
    {
        return (string) setting('approval.chain_ordered', '0') === '1' && self::ready();
    }

    private static function ready(): bool
    {
        return SchemaCache::hasColumn('approvals', 'turn_id');
    }

    // ── ما على الطلب ──

    private static function marked(Approval $a): bool
    {
        return data_get($a->meta, 'chain_mode') === self::ORDERED;
    }

    public static function ordered(Approval $a): bool
    {
        return self::marked($a) && self::steps($a) !== [];
    }

    /** @return list<string> أصحابُ الخطوات بترتيبها */
    public static function steps(Approval $a): array
    {
        return array_values(array_map('strval', (array) data_get($a->meta, 'chain_steps')));
    }

    /** رقمُ الخطوة الحاليّة من واحد؛ وبعد الأخيرة يزيد على عددها */
    public static function step(Approval $a): int
    {
        return max(1, (int) data_get($a->meta, 'chain_step', 1));
    }

    /** @return list<array{of:string,by:string,at:string}> ما أُخذ من الخطوات */
    private static function taken(Approval $a): array
    {
        return array_values(array_map(fn ($t) => ['of' => (string) ($t['of'] ?? ''), 'by' => (string) ($t['by'] ?? ''), 'at' => (string) ($t['at'] ?? '')],
            array_filter((array) data_get($a->meta, 'chain_taken'), 'is_array')));
    }

    /** لمن الدورُ الآن؟ null: أُخذت كلُّها، أو لا ترتيبَ له */
    public static function turn(Approval $a): ?string
    {
        return self::marked($a) ? (self::steps($a)[self::step($a) - 1] ?? null) : null;
    }

    // ── الكتابةُ على الطلب (من `Approval::booted`) ──

    /** طلبُ عملٍ يُقدَّم والترتيبُ مفعَّل: تُكتب خطواتُه عليه */
    public static function begin(Approval $a): void
    {
        if (! $a->mod && $a->isPending() && self::on()) self::lay($a);
    }

    /** تغيّر المحتوى أو السلسلةُ أو الموافقُ المطلوب: ما سبق من موافقاتٍ كان على غير هذا، فتبدأ من أوّلها */
    public static function restart(Approval $a, bool $content): void
    {
        if (! self::marked($a) || ! self::ready()) return;
        [$was, $steps] = [['turn' => self::turn($a), 'by' => array_column(self::taken($a), 'by'), 'content' => $content], self::steps($a)];
        if (! $content && self::laid($a) === $steps) return;          // نُقل بين الحقلين ولم يتغيّر أحدٌ ولا ترتيبُه
        self::lay($a);
        $a->chainWas = $was;
    }

    /**
     * مسارُ المتتابع يغيّره صاحبُه أو مالكُ النظام: من له خطوةٌ لاحقةٌ لا يحذف من قبله ثم يوافق وحدَه، ولا يعيد
     * توجيهَه من لا خطوةَ له. وحيث يحسم أيُّ عضوٍ وحدَه فكما كان.
     */
    public static function guardRoute(Approval $a, Approval $was): void
    {
        if (self::shut($was) && self::laid($a) !== self::steps($was)) throw ValidationException::withMessages(['chain' => ApprovalWords::of('route_not_yours')]);
    }

    /** أهذا الحقلُ مسارُ طلبٍ لا يغيّره هذا القارئ؟ يُعرض له قراءةً، وما لم يُرسله لا يُفرَّغ */
    public static function fixed(string $module, array $field, mixed $row): bool
    {
        return $module === 'approvals' && in_array($field['key'] ?? '', ['chain', 'approverId'], true)
            && $row instanceof Approval && $row->exists && $row->isPending() && self::shut($row);
    }

    /** متتابعٌ ليس القارئُ صاحبَه ولا مالكَ النظام */
    private static function shut(Approval $a): bool
    {
        $by = ApprovalLife::whoever();

        return $by !== null && self::marked($a) && self::ready() && ! hub_is_owner($by) && ! TwoPeople::isOwn($by, $a);
    }

    private static function lay(Approval $a): void
    {
        self::write($a, ['chain_mode' => self::ORDERED, 'chain_steps' => self::laid($a), 'chain_step' => 1, 'chain_taken' => []]);
    }

    /** @return list<string> أصحابُ الخطوات من حقلَي الطلب */
    private static function laid(Approval $a): array
    {
        $ids = array_values(array_unique(array_filter([...(array) $a->chain, $a->approver_id], fn ($x) => is_string($x) && $x !== '')));
        $people = User::whereIn('id', $ids)->with('role')->get()->keyBy('id');

        return array_values(array_filter($ids, fn (string $id) => ($u = $people->get($id)) !== null && ! TwoPeople::blocks($u, $a)));
    }

    /** @param array<string,mixed> $x */
    private static function write(Approval $a, array $x): void
    {
        $a->meta = $x + (array) $a->meta;
        self::sync($a);
    }

    /** `turn_id` يقول دائماً ما تقوله الخطوات: صاحبُ الدور والطلبُ معلّق، وإلا فلا أحد */
    public static function sync(Approval $a): void
    {
        if (! self::ready()) return;
        $turn = $a->isPending() ? self::turn($a) : null;
        if ($a->turn_id !== $turn) $a->turn_id = $turn;
    }

    // ── الحسم ──

    /** مفتاحُ ما يمنع هذا الشخصَ من الخطوة الحاليّة، أو null إن جاز له */
    public static function refusal(Approval $a, User $by, string $decision, mixed $seenStep = null): ?string
    {
        if (self::turn($a) === (string) $by->id) return $decision === 'approve' && ! self::apart($by, $a) ? 'step_one_person' : null;
        $took = in_array((string) $by->id, array_column(self::taken($a), 'by'), true);
        if (! hub_is_owner($by)) {
            $n = array_search((string) $by->id, self::steps($a), true);

            return $took ? 'step_taken' : ($n === false ? 'not_waiting' : ($n + 1 < self::step($a) ? 'step_gone' : 'not_your_turn'));
        }

        // المالكُ بدل صاحب الدور: يرفض متى شاء، ويوافق مرّةً واحدةً على خطوةٍ رأى لمن هي
        if ($decision !== 'approve') return null;
        if ($took) return 'step_taken';
        if (in_array((string) $by->id, array_slice(self::steps($a), self::step($a)), true)) return 'own_step_later';

        return is_numeric($seenStep) && (int) $seenStep === self::step($a) ? null : 'turn_unseen';
    }

    /**
     * أهو شخصٌ غيرُ من أخذوا الخطوات قبله؟ من دخل حسابين لا يأخذ خطوتين باسمين. والمالكُ مستثنى، ويُسجَّل ما يأخذه.
     *
     * @param  array<string, User>|null  $people  من `AccountHands::people`
     */
    public static function apart(User $u, Approval $a, ?array $people = null): bool
    {
        return TwoPeople::oneOf($u, array_column(self::taken($a), 'by'), $people) === null;
    }

    /** يكتب موافقةَ هذا الشخص على الخطوة الحاليّة وينقل الدور. والطلبُ لم يُحفظ بعد */
    public static function take(Approval $a, User $by): void
    {
        $taken = self::taken($a);
        $taken[] = ['of' => (string) self::turn($a), 'by' => (string) $by->id, 'at' => now()->toIso8601String()];
        self::write($a, ['chain_step' => self::step($a) + 1, 'chain_taken' => $taken]);
    }

    /** خطوةٌ ليست الأخيرة: تُحفظ وتُقيَّد ويُنادى صاحبُ الدور التالي. ولا شيءَ يُنفَّذ */
    public static function passOn(Approval $a, User $by, array $input = [], ?string $surface = null, bool $call = true): ApprovalResult
    {
        $a->save();
        $x = self::said($a, $by, self::step($a) - 1);
        ApprovalEvents::log($a, ApprovalEvents::STEP, $by, ['from' => (string) $a->status, 'seen' => $input['seen_digest'] ?? null] + $x + ($surface ? ['surface' => $surface] : []));
        self::recordInstead($a, $by, 'وافق', self::step($a) - 1);
        if ($call) self::call($a, $by);

        return ApprovalResult::ok(ApprovalService::STEP, $a, false, 'سُجّلت موافقتُك، والدورُ الآن: ' . self::standing($a));
    }

    /** «فلان (الخطوة 2 من 3)» */
    public static function standing(Approval $a): string
    {
        return self::name((string) self::turn($a)) . ' (' . self::at($a) . ')';
    }

    /**
     * عند من الدورُ في كلٍّ من هذه الطلبات؟ ما ليس متتابعاً لا يُذكر. والأسماءُ في استعلامٍ واحد.
     *
     * @param  iterable<Approval>  $rows
     * @return array<string, string>
     */
    public static function standings(iterable $rows): array
    {
        $turns = [];
        foreach ($rows as $a) if (self::ordered($a) && $a->isPending() && ($t = self::turn($a)) !== null) $turns[(string) $a->id] = [$t, self::at($a)];
        $names = $turns ? User::withTrashed()->whereIn('id', array_column($turns, 0))->pluck('name', 'id') : [];

        return array_map(fn (array $t) => ($names[$t[0]] ?? 'حسابٌ محذوف') . ' (' . $t[1] . ')', $turns);
    }

    /** رقمُ الخطوة وبدلَ من أُخذت — لسطر السيرة @return array{step?:int,note?:string} */
    public static function said(Approval $a, User $by, int $n): array
    {
        $of = self::steps($a)[$n - 1] ?? null;
        if ($of === null) return [];

        return ['step' => $n] + ($of === (string) $by->id ? [] : ['note' => 'بدلاً من ' . self::name($of)]);
    }

    /** قيدُ التدقيق حين يأخذ المالكُ خطوةَ غيره */
    public static function recordInstead(Approval $a, User $by, string $decision, int $n): void
    {
        $of = self::steps($a)[$n - 1] ?? null;
        if ($of === null || $of === (string) $by->id) return;
        hub_audit(self::IN_PLACE, 'approvals', (string) $a->id, (string) $a->title,
            ['reason' => 'الخطوةُ ' . $n . ' من ' . count(self::steps($a)) . ' لـ' . self::name($of) . ' — مسموحٌ لمالك النظام وحدَه', 'after' => ['step' => $n, 'of' => $of, 'decision' => $decision]]);
    }

    // ── الاسترجاع ──

    /** من أخذ آخرَ خطوةٍ ولم يُؤخذ بعدها شيء */
    public static function lastBy(Approval $a): ?string
    {
        $t = self::taken($a);

        return $t === [] ? null : $t[count($t) - 1]['by'];
    }

    /** تُعاد آخرُ خطوةٍ إلى صاحبها، وما قبلها باقٍ */
    public static function giveBack(Approval $a): void
    {
        if (! self::ordered($a)) return;
        $t = self::taken($a);
        array_pop($t);
        self::write($a, ['chain_step' => count($t) + 1, 'chain_taken' => $t]);
    }

    // ── من يُنادى ──

    /** صاحبُ الدور يُنادى؛ وإن كان لا يستطيع الحسمَ الآن قيل لمالكي النظام */
    public static function call(Approval $a, ?User $by = null): void
    {
        if (($turn = $a->isPending() ? self::turn($a) : null) === null) return;
        if (self::able(User::with('role')->find($turn), $a)) {
            if ($turn !== $by?->id) hub_notify($turn, self::TURN, 'وصل إليك الدورُ في طلبٍ ينتظر موافقتك (' . self::at($a) . '): ' . $a->title, 'approvals', $a->id);

            return;
        }
        foreach (self::owners() as $o) {
            if ($o !== $by?->id) hub_notify($o, 'approval', 'الدورُ في طلبٍ عند ' . self::name($turn) . ' ولا يستطيع الحسمَ الآن، فيأخذ خطوتَه مالكُ النظام (' . self::at($a) . '): ' . $a->title, 'approvals', $a->id);
        }
    }

    /** بعد حفظ ما أعاد السلسلةَ إلى أوّلها: يُنادى الأوّل، ويُقال لمن سقطت موافقتُه */
    public static function restarted(Approval $a, ?User $by): void
    {
        if ($a->chainWas === null) return;
        [$was, $a->chainWas] = [$a->chainWas, null];
        $turn = self::turn($a);
        if (! $was['content']) ApprovalEvents::log($a, ApprovalEvents::REROUTED, $by, ['from' => (string) $a->status]);
        if ($was['by'] === [] && $was['turn'] === $turn) return;
        self::call($a, $by);
        foreach (array_unique($was['by']) as $uid) {
            if ($uid !== $by?->id && $uid !== $turn) hub_notify($uid, 'approval', 'تغيّر طلبٌ وافقتَ عليه، فسقطت موافقتُك وعاد إلى أوّل السلسلة: ' . $a->title, 'approvals', $a->id);
        }
    }

    /** من يُنتظر الآن في طلبٍ متتابع — صاحبُ الدور، أو مالكو النظام إن لم يستطع @return list<string> */
    public static function waited(Approval $a): array
    {
        $turn = self::turn($a);

        return $turn === null ? [] : (self::able(User::with('role')->find($turn), $a) ? [$turn] : self::owners());
    }

    /** أيستطيع أن يحسم هذا الطلبَ اليوم؟ */
    private static function able(?User $u, Approval $a): bool
    {
        return self::judges($u) && self::second($u, $a)
            && hub_scope(DB::table('approvals')->where('id', $a->id), 'approvals', $u)->exists();
    }

    /** أيعتمده شخصاً ثانياً؟ غيرُ صاحبه وغيرُ من أخذ خطوةً قبله @param array<string, User>|null $people */
    private static function second(User $u, Approval $a, ?array $people = null): bool
    {
        return TwoPeople::whyNot($u, $a, $people) === null && self::apart($u, $a, $people);
    }

    /** أيحسم طلباتٍ أصلاً؟ حسابٌ نشطٌ يعتمد ويرى وحدةَ الموافقات @phpstan-assert-if-true User $u */
    private static function judges(?User $u): bool
    {
        return $u !== null && TwoPeople::isPerson($u) && hub_approver($u) && hub_can($u, 'approvals', 'v');
    }

    /**
     * ما وقف عند من لا يستطيع حسمَه الآن: أُوقف حسابُه أو سُحب حقُّه أو خرج الطلبُ من نطاقه بعد أن بلغه الدور،
     * أو لم يعد شخصاً ثانياً. خطوتُه لمالك النظام، ففي قائمته يظهر. استعلامٌ لكلِّ صاحب دورٍ لا لكلِّ طلب.
     *
     * @return list<string>
     */
    private static function stuck(): array
    {
        $out = [];
        $rows = Approval::query()->pending()->whereNotNull('turn_id')->orderBy('id')->get(['id', 'turn_id', 'requested_by', 'created_by', 'meta'])->groupBy('turn_id');
        if ($rows->isEmpty()) return [];
        $people = User::whereIn('id', $rows->keys())->with('role')->get()->keyBy('id');
        $hands = AccountHands::people($rows->flatten(1)->flatMap(fn (Approval $a) => [(string) $a->turn_id, ...TwoPeople::authors($a), ...array_column(self::taken($a), 'by')])->unique()->values()->all());
        foreach ($rows as $uid => $held) {
            $u = $people->get($uid);
            $sees = self::judges($u) ? hub_scope(DB::table('approvals')->whereIn('id', $held->pluck('id')), 'approvals', $u)->pluck('id')->map('strval')->all() : [];
            foreach ($held as $a) if ($u === null || ! in_array((string) $a->id, $sees, true) || ! self::second($u, $a, $hands)) $out[] = (string) $a->id;
        }

        return $out;
    }

    /** @return list<string> */
    private static function owners(): array
    {
        return User::where('status', User::STATUS_ACTIVE)->with('role')->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (User $u) => hub_is_owner($u))->map(fn (User $u) => (string) $u->id)->values()->all();
    }

    private static function name(string $id): string
    {
        return (string) (User::withTrashed()->whereKey($id)->value('name') ?? 'حسابٍ محذوف');
    }

    private static function at(Approval $a): string
    {
        return 'الخطوة ' . min(self::step($a), count(self::steps($a))) . ' من ' . count(self::steps($a));
    }

    // ── القرّاء: من ينتظره الطلب؟ ──

    /** أينتظر هذا الصفُّ هذا الشخصَ بعينِه؟ دورُه في المتتابع، وإسنادُه أو عضويّتُه في غيره */
    public static function awaits(string $uid, object $row): bool
    {
        if (($row->turn_id ?? null) !== null) return (string) $row->turn_id === $uid;
        if ((string) ($row->approver_id ?? '') === $uid) return true;
        $chain = $row->chain ?? null;

        return is_string($chain) ? str_contains($chain, '"' . $uid . '"') : in_array($uid, array_map('strval', (array) $chain), true);
    }

    /** والسؤالُ نفسُه في الاستعلام. و`$instead` لمالك النظام: ومعه ما وقف عند من لا يستطيع حسمَه */
    public static function waitingOn(mixed $q, string $uid, bool $instead = false): void
    {
        $named = fn ($w) => $w->where('approver_id', $uid)->orWhere('chain', 'LIKE', '%"' . $uid . '"%');
        $stuck = $instead && self::ready() ? self::stuck() : [];
        $q->where(self::ready() ? fn ($w) => $w->where('turn_id', $uid)->orWhere(fn ($o) => $o->whereNull('turn_id')->where($named))
            ->when($stuck, fn ($o) => $o->orWhereIn('id', $stuck)) : $named);
    }

    /** يُسقط من القائمة متتابعاً لم يبلغ دورُه هذا الشخص؛ وغيرُ المتتابع كما هو. و`$instead` كما في `waitingOn` */
    public static function reached(mixed $q, ?string $uid, bool $instead = false): void
    {
        if (! self::ready()) return;
        $stuck = $instead ? self::stuck() : [];
        $q->where(fn ($w) => $w->whereNull('turn_id')->orWhere('turn_id', $uid)->when($stuck, fn ($o) => $o->orWhereIn('id', $stuck)));
    }

    // ── العرض ──

    public const HINT = 'يوافق كلُّ واحدٍ بعد من قبله، ثم «الموافق المطلوب» إن لم يكن منهم';

    /** أهذا الحقلُ مسارٌ يُكتب بترتيبه؟ — والطلبُ المتتابعُ القائم يُعدَّل بترتيبه ولو أُطفئ الإعداد */
    public static function asks(string $module, array $field, ?object $row = null): bool
    {
        return $module === 'approvals' && ($field['key'] ?? '') === 'chain' && (self::on() || ($row instanceof Approval && $row->isPending() && self::marked($row)));
    }

    /**
     * الخطواتُ كما تُعرض في الويب والجوال، أو null إن كان أيُّ عضوٍ يحسم وحدَه.
     *
     * @return array{step:int,of:int,turn:?string,turn_name:?string,steps:list<array{n:int,user_id:string,name:string,state:string,by:?string,at:?string,able:bool}>}|null
     */
    public static function sheet(Approval $a): ?array
    {
        if (! self::ordered($a)) return null;
        [$ids, $taken, $n] = [self::steps($a), self::taken($a), self::step($a)];
        $people = User::withTrashed()->whereIn('id', [...$ids, ...array_column($taken, 'by')])->with('role')->get()->keyBy('id');
        $open = $a->isPending();
        $steps = [];
        foreach ($ids as $i => $id) {
            $t = $taken[$i] ?? null;
            $steps[] = [
                'n' => $i + 1, 'user_id' => $id, 'name' => (string) ($people->get($id)->name ?? 'حسابٌ محذوف'),
                'state' => $t ? 'done' : ($i + 1 !== $n ? 'wait' : ($open ? 'now' : ($a->status === 'مرفوض' ? 'refused' : 'closed'))),
                // من أخذها إن لم يكن صاحبَها
                'by' => $t && $t['by'] !== $id ? (string) ($people->get($t['by'])->name ?? '') : ($t || $a->status !== 'مرفوض' || $i + 1 !== $n || (string) $a->decided_by === $id ? null : self::name((string) $a->decided_by)),
                'at' => $t['at'] ?? null,
                'able' => $t !== null || ! $open || self::able($people->get($id), $a),
            ];
        }
        $turn = $open ? self::turn($a) : null;

        return ['step' => min($n, count($ids)), 'of' => count($ids), 'turn' => $turn, 'turn_name' => $turn ? $steps[$n - 1]['name'] : null, 'steps' => $steps];
    }
}
