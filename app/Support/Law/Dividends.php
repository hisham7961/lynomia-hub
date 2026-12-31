<?php

namespace App\Support\Law;

use App\Models\FinDocument;
use App\Models\GovernanceAct;
use App\Models\LegalDividendPayment;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\Ownership;
use App\Support\Security\StepUp;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Governance/{DividendSplit,Dividend,DividendPayments}.php
 *
 * ما قرّر محضرٌ توزيعَه: نصيبُ كلِّ مالكٍ من ملّاك يوم القرار، وما كُتب أنه دُفع له، وما لم يُكتب. لا يدفع شيئاً ولا يرحّل قيداً: ما دُفع
 * بمستند صرفٍ يُربط به ويُقرأ مبلغُه منه. ولا نصيبَ لأحدٍ إن لم يُعرف ملّاكُ الكيان كلِّه: ما يُحسب على من عُرف وحدَهم مالُ غيرهم.
 *
 * والدفعةُ تتبع صاحبَها بسلسلةٍ مكتوبة (`Payee`)، وما لا يُعرف صاحبُه يوقف ما بعده حتى يقول شخصٌ لمن هو (`whose`).
 */
final class Dividends
{
    public const AUDIT = 'دفعة من أرباح';

    /** ما يُجاب به عن دفعةٍ ليست لأحدٍ من ملّاك يوم القرار */
    public const NONE = 'none';

    /** لماذا لا يُقسم؟ وما بعد `no_owners` ملّاكُه معروفون ولا يُعرف نصيبُ كلٍّ منهم */
    public const WHY = [
        'no_amount' => 'لم يُكتب المبلغُ الموزع.',
        'no_day' => 'لم يُكتب يومُ القرار، فلا يُعرف على ملّاكِ أيِّ يومٍ يُقسم.',
        'no_entity' => 'لم تُربط الشركةُ بكيانها القانونيّ، فلا يُعرف ملّاكُها.',
        'hidden' => 'ملفُّ الكيان لا يظهر لحسابك، فلا تظهر لك القسمة.',
        'no_owners' => 'لم يُكتب في ملفِّ الكيان من كان يملكه في ذلك اليوم.',
        'over' => 'مجموعُ حصص الملاك في ذلك اليوم فوق المئة، فلا يُقسم المبلغُ حتى تُصحَّح.',
        'classes' => 'لحصص الكيان أكثرُ من فئة، ونصيبُ كلِّ فئةٍ في عقد التأسيس لا هنا.',
        'incomplete' => 'لا يُعرف كلُّ ملّاك الكيان في ذلك اليوم، فلا يُقسم المبلغُ على من عُرف وحدَهم.',
    ];

    /** أيرى المبالغ؟ */
    public static function sees(?User $u): bool
    {
        return hub_can($u, 'acts', 'v') && hub_field_mode($u, 'acts', 'amount') !== 'hide';
    }

    /** أيكتب ما دُفع؟ من تمرّ تعديلاتُه بالموافقات لا يكتبه: لا طابورَ له. ومن حُجبت عنه حالُ المحضر لا تظهر له القسمة، ولا يعرف الحالَ من الجواب */
    public static function mayWrite(?User $u): bool
    {
        return $u !== null && hub_can($u, 'acts', 'e') && ActDesk::readsState($u) && hub_field_mode($u, 'acts', 'amount') === '' && ! hub_needs_approval($u, 'acts', 'e');
    }

    /**
     * أنصبةٌ مجموعُها المبلغُ كلُّه: كلُّ نصيبٍ يُقرَّب إلى أسفل، وما بقي من أصغر وحدات العملة يذهب واحدةً واحدةً إلى من خسر بالتقريب أكثر.
     *
     * @param  list<BigDecimal>  $shares  من مئة، ومجموعُها مئة
     * @return list<BigDecimal>
     */
    public static function parts(BigDecimal $total, int $places, array $shares): array
    {
        $parts = $lost = [];
        $over = $total->toScale($places, RoundingMode::UNNECESSARY);
        foreach ($shares as $i => $share) {
            $exact = $total->multipliedBy($share);
            $parts[$i] = $exact->dividedBy(100, $places, RoundingMode::DOWN);
            $lost[$i] = $exact->minus($parts[$i]->multipliedBy(100));
            $over = $over->minus($parts[$i]);
        }
        $order = array_keys($lost);
        usort($order, fn (int $a, int $b) => $lost[$b]->compareTo($lost[$a]) ?: $a <=> $b);
        $coin = BigDecimal::ofUnscaledValue(1, $places);
        foreach ($order as $i) {
            if (! $over->isPositive()) break;
            $parts[$i] = $parts[$i]->plus($coin);
            $over = $over->minus($coin);
        }

        return $parts;
    }

    /**
     * القسمةُ وما كُتب عليها، كما يقرؤها هذا الحساب.
     *
     * @return array{because: ?string, currency: string, total: ?string, entity: ?LegalEntity, owners: list<array<string, mixed>>, lines: list<array<string, mixed>>, unseen: int, stray: int, astray: ?string, payable: bool, mayTell: bool, left: ?string, over: ?string}
     */
    public static function of(User $u, GovernanceAct $a): array
    {
        [$because, $e, $owners, $today] = self::split($u, $a);
        $currency = Currency::canon($a->currency);
        $lines = self::lines($u, $a, $e, $today);
        $unseen = count(array_filter($lines, fn (array $l) => $l['state'] === 'unseen'));
        foreach ($owners as $i => $o) {
            $his = array_values(array_filter($lines, fn (array $l) => $l['owner'] === $o['id']));
            $sum = self::sum($his);
            // مستندٌ لا يظهر له: لا يُقال كم بقي، فلا يُستنتج مبلغُه بالطرح
            $blind = array_filter($his, fn (array $l) => $l['state'] === 'unseen') !== [];
            $owners[$i] += ['lines' => $his, 'paid' => $blind ? null : (string) $sum['paid'], 'owed' => $blind ? null : (string) $sum['owed'], 'left' => $blind || $o['due'] === null ? null : self::rest($o['due'], $sum['paid']), 'over' => $blind || $o['due'] === null ? null : self::rest((string) $sum['paid'], BigDecimal::of($o['due']))];
        }
        $all = self::sum($lines);
        $stray = array_values(array_filter($lines, fn (array $l) => $l['loose']));
        $astray = self::sum($stray);
        $theirs = self::sum(array_values(array_filter($lines, fn (array $l) => ! $l['none'])));
        $known = ! $unseen && $a->amount !== null;

        return ['because' => $because, 'currency' => $currency, 'total' => $a->amount === null ? null : (string) $a->amount, 'entity' => $e, 'owners' => $owners,
            'lines' => $lines, 'unseen' => $unseen, 'stray' => count($stray), 'astray' => $stray === [] ? null : (string) $astray['paid']->plus($astray['owed']), 'payable' => $owners !== [] && ! $unseen && $stray === [],
            'mayTell' => $e !== null && hub_has_col('legal_dividend_payments', 'said_at'),
            'left' => $known ? self::rest((string) $a->amount, $theirs['paid']) : null, 'over' => $known ? self::rest((string) $all['paid'], BigDecimal::of((string) $a->amount)) : null];
    }

    /** مستنداتُ الصرف التي يصلح ربطُها: من الشركة نفسِها، وبعملة المحضر، ومن يوم القرار فما بعده @return array<string, string> */
    public static function documents(User $u, GovernanceAct $a): array
    {
        return SpendPaper::offered($u, (string) $a->company_id, Currency::canon($a->currency), $a->decided_on?->toDateString());
    }

    /** @param array<string, mixed> $in المالك، ثم مستندٌ أو مبلغٌ ويومٌ ومرجع */
    public static function pay(User $by, GovernanceAct $act, array $in): LegalDividendPayment
    {
        $s = fn (string $k) => trim(hub_str($in[$k] ?? null));

        return self::locked($by, $act, function (GovernanceAct $a) use ($by, $s) {
            self::refuse(! $a->isDividend(), 'do', 'هذا المحضرُ لا يوزّع أرباحاً.');
            self::refuse($a->status !== GovernanceAct::APPROVED, 'do', 'لا تُكتب دفعةٌ إلا على محضرٍ معتمد.');
            $why = ActDesk::paper($a)['why'];
            self::refuse($why !== null, 'do', 'لا تُكتب دفعةٌ والمحضرُ بلا ورقته الموقعة' . ($why ? ': ' . $why : '') . '.');
            $row = $s('document') !== '' ? self::readPaper($by, $a, $s('document')) : self::readWord($a, $s('amount'), $s('paid_on'), $s('reference'));
            $now = self::of($by, $a);
            $owner = array_values(array_filter($now['owners'], fn (array $o) => in_array($s('owner'), $o['ids'], true)))[0] ?? null;
            self::refuse($owner === null, 'owner', 'اختر المالكَ من القائمة.');
            assert($owner !== null);
            self::refuse($now['unseen'] > 0, 'do', 'على المحضر دفعةٌ من مستندٍ لا يظهر لحسابك، فلا يُعرف كم بقي. يكتبها من يقرأ مستنداتِه كلَّها.');
            // قد تكون لهذا المالك: لا يُدفع له مرّةً ثانية قبل أن يُعرف
            self::refuse($now['stray'] > 0, 'do', 'على المحضر ' . SpendPaper::say($now['astray'] ?? '0', $now['currency']) . ' لا يُعرف لمن هي من ملّاك يوم القرار. قل لمن هي أو أزلها أولاً.');
            $row += ['legal_act_id' => $a->id, 'holding_id' => $s('owner'), 'created_by' => $by->id];
            self::fits($a, $owner, $now['lines'], $row);
            // ومن هو كما على حصّته الآن: به تُعرف دفعتُه إن تغيّر الملفُّ بعدها
            $said = LegalEntityFact::query()->findOrFail($s('owner'))->said();
            if (hub_has_col('legal_dividend_payments', 'said_at')) $row += ['paid_entity_id' => $said['holder_entity_id'] ?? null, 'paid_identifier' => $said['identifier'] ?? null];
            $p = LegalDividendPayment::create(array_diff_key($row, ['asks' => 1, 'day' => 1]));
            self::log($a, $p, 'كُتبت');

            return $p;
        });
    }

    /** كُتبت خطأً: تخرج من الحساب وتبقى بسببها */
    public static function remove(User $by, GovernanceAct $act, string $id, string $reason): void
    {
        self::locked($by, $act, function (GovernanceAct $a) use ($by, $id, $reason) {
            $p = LegalDividendPayment::live()->where('legal_act_id', $a->id)->find($id);
            self::refuse($p === null, 'line', 'هذه الدفعةُ أُزيلت من قبل، أو ليست على هذا المحضر.');
            assert($p !== null);
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $p->update(['live_key' => null, 'removed_at' => now(), 'removed_by' => $by->id, 'removed_reason' => hub_fit(trim($reason), 300)]);
            self::log($a, $p, 'أُزيلت', trim($reason));
        });
    }

    /**
     * دفعةٌ لا تصل سلسلتُها إلى مالكٍ واحدٍ من ملّاك يوم القرار، أو لم تتبعه إلا باسمه: يقول شخصٌ لمن هي، بسببه. ومن قال قبله يُصحَّح قولُه، وما عُرف صاحبُه بكيانه أو رقمه لا يُنقل.
     *
     * @param  string  $owner  حصّةٌ من حصص يوم القرار، أو `NONE`
     */
    public static function whose(User $by, GovernanceAct $act, string $id, string $owner, string $reason): void
    {
        self::locked($by, $act, function (GovernanceAct $a) use ($by, $id, $owner, $reason) {
            $p = LegalDividendPayment::live()->where('legal_act_id', $a->id)->find($id);
            self::refuse($p === null, 'line', 'هذه الدفعةُ أُزيلت من قبل، أو ليست على هذا المحضر.');
            assert($p !== null);
            $now = self::of($by, $a);
            self::refuse(! $now['mayTell'], 'line', 'ملّاكُ الكيان لا يظهرون لحسابك، فيقول لمن الدفعةُ من يقرؤهم.');
            $l = array_values(array_filter($now['lines'], fn (array $x) => $x['id'] === $id))[0];
            self::refuse($l['state'] === 'unseen', 'line', 'هذه الدفعةُ من مستندٍ لا يظهر لحسابك، فيقول لمن هي من يقرؤه.');
            self::refuse(! $l['tell'], 'line', $l['why'] ?? 'هذه الدفعةُ معروفٌ لمن هي. إن كُتبت لغير صاحبها فأزلها واكتبها من جديد.');
            $to = $owner === self::NONE ? null : (array_values(array_filter($now['owners'], fn (array $o) => in_array($owner, $o['ids'], true)))[0] ?? null);
            self::refuse($owner !== self::NONE && $to === null, 'to', 'اختر من القائمة لمن هي.');
            self::refuse($l['said'] !== null && ($to === null ? $l['none'] : $l['owner'] === $to['id']), 'to', 'هذا هو المكتوبُ عنها.');
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب كيف عُرف لمن هي.');
            StepUp::demand('action:law:whose');
            $was = $p->said_at === null ? null : ($p->said_holding_id ?? self::NONE);
            $p->update(['said_holding_id' => $to === null ? null : $owner, 'said_by' => $by->id, 'said_at' => now(), 'said_reason' => hub_fit(trim($reason), 300)]);
            self::log($a, $p, 'قيل لمن هي', trim($reason), ['holding' => (string) $p->holding_id, 'was_said' => $was, 'said' => $to === null ? self::NONE : $owner]);
        });
    }

    // ── القسمة ──

    /**
     * ملّاكُ يوم القرار ونصيبُ كلٍّ منهم، والأكبرُ أولاً. ومن لا يُعرف نصيبُه يبقى اسمُه: قد يكون دُفع له. وحصصُ المالك الواحد سطرٌ واحد.
     *
     * @return array{0: ?string, 1: ?LegalEntity, 2: list<array{id: string, ids: list<string>, name: string, mark: ?string, share: string, due: ?string}>, 3: array<string, string>} والرابعُ: حصّةُ ذلك اليوم ⇒ مالكُها
     */
    private static function split(User $u, GovernanceAct $a): array
    {
        if ($a->amount === null) return ['no_amount', null, [], []];
        if ($a->decided_on === null) return ['no_day', null, [], []];
        $e = EntityScope::forCompany($u, (string) $a->company_id);
        if ($e === null || ! EntityScope::seesPrivate($u, $e)) return [LegalEntityCompany::where('live_key', $a->company_id)->where('state', 'verified')->exists() ? 'hidden' : 'no_entity', null, [], []];
        $o = Ownership::of(FactBook::on($e, $a->decided_on->toDateString(), true)->where('fact_key', 'shareholder'));
        $rows = array_merge(...array_column($o['classes'], 'holders'));
        $because = match (true) {
            $rows === [] => 'no_owners',
            $o['state'] === 'over' => 'over',
            count($o['classes']) > 1 => 'classes',
            $o['state'] !== 'complete' => 'incomplete',
            default => null,
        };
        $parts = $because === null ? self::parts(BigDecimal::of((string) $a->amount), Currency::decimals(Currency::canon($a->currency)), array_map(Ownership::share(...), $rows)) : [];
        $today = Payee::owners($rows);
        $owners = [];
        foreach ($rows as $i => $f) {
            $k = $today[(string) $f->id];
            $o = $owners[$k] ?? ['id' => $k, 'ids' => [], 'name' => $f->said()['name'] ?? '•••', 'mark' => null, 'share' => '0', 'due' => null];
            $o['ids'][] = (string) $f->id;
            $o['share'] = FactShape::plain(BigDecimal::of($o['share'])->plus(Ownership::share($f)));
            if (isset($parts[$i])) $o['due'] = (string) $parts[$i]->plus($o['due'] ?? '0');
            $o['mark'] ??= $f->said()['identifier'] ?? null;
            $owners[$k] = $o;
        }
        $owners = array_values($owners);
        // مالكان باسمٍ واحد: ما يفرّق بينهما يُقال مع الاسم، ومن لا رقمَ له بترتيبه
        $alike = array_count_values(array_column($owners, 'name'));
        $n = [];
        foreach ($owners as $i => $o) {
            $n[$o['name']] = ($n[$o['name']] ?? 0) + 1;
            $owners[$i]['mark'] = $alike[$o['name']] === 1 ? null : ($o['mark'] ?? 'بلا رقم هويّة، ' . $n[$o['name']] . ' من ' . $alike[$o['name']]);
        }

        return [$because, $e, $owners, $today];
    }

    /** ما كُتب أنه دُفع، والأقدمُ أولاً، ولمن هو منهم. و`loose`: لا يُعرف لمن هو @param array<string, string> $today حصصُ يوم القرار ⇒ ملّاكُها @return list<array<string, mixed>> */
    private static function lines(User $u, GovernanceAct $a, ?LegalEntity $e, array $today): array
    {
        $rows = LegalDividendPayment::live()->where('legal_act_id', $a->id)->orderBy('created_at')->orderBy('id')->get();
        if ($rows->isEmpty()) return [];
        $docs = SpendPaper::readable($u, $rows->pluck('fin_document_id')->filter()->all());
        $held = $e === null ? collect() : LegalEntityFact::where('legal_entity_id', $e->id)->where('fact_key', 'shareholder')->orderBy('effective_from')->orderBy('created_at')->orderBy('id')->get()->keyBy('id')->toBase();
        $who = EntityPage::people([...$rows->pluck('created_by'), ...$rows->pluck('said_by')]);
        $out = $rows->map(function (LegalDividendPayment $p) use ($a, $e, $docs, $held, $who, $today) {
            $to = Payee::of($p, $held, $today);
            $read = $p->fin_document_id === null ? ['state' => 'word', 'why' => null, 'day' => $p->paid_on?->toDateString(), 'currency' => Currency::canon($a->currency), 'paid' => (string) $p->amount, 'owed' => '0.000', 'doc' => null]
                : SpendPaper::read($docs[$p->fin_document_id] ?? null, (string) $a->company_id, Currency::canon($a->currency));

            $loose = $e !== null && $to['row'] === null && ! $to['none'] && $read['why'] === null;

            return ['id' => (string) $p->id, 'holding' => $id = $to['row'] ?? Payee::last((string) $p->holding_id, $held), 'owner' => $to['row'] === null ? null : $today[$to['row']], 'name' => $held->get($id)?->said()['name'] ?? null, 'reference' => $p->reference, 'by' => $who[$p->created_by] ?? null,
                'none' => $e !== null && $to['none'], 'weak' => $e !== null && $to['weak'], 'loose' => $loose,
                'tell' => $e !== null && ! $to['sure'] && $read['state'] !== 'unseen' && ($loose || $to['weak'] || $p->said_at !== null),
                'said' => $p->said_at === null || $e === null ? null : ['by' => $who[$p->said_by] ?? null, 'on' => $p->said_at->toDateString(), 'why' => $p->said_reason]] + $read;
        })->all();
        usort($out, fn (array $x, array $y) => [(string) $x['day'], $x['id']] <=> [(string) $y['day'], $y['id']]);

        return $out;
    }

    /** @param list<array<string, mixed>> $lines @return array{paid: BigDecimal, owed: BigDecimal} */
    private static function sum(array $lines): array
    {
        $sum = ['paid' => BigDecimal::zero(), 'owed' => BigDecimal::zero()];
        foreach ($lines as $l) if ($l['why'] === null) foreach (['paid', 'owed'] as $k) $sum[$k] = $sum[$k]->plus((string) $l[$k]);

        return $sum;
    }

    private static function rest(string $of, BigDecimal $paid): string
    {
        return (string) BigDecimal::max(BigDecimal::of($of)->minus($paid), BigDecimal::zero());
    }

    // ── الكتابة ──

    /** القفلُ على المحضر قبل قراءة ما عليه @template T @param callable(GovernanceAct): T $do @return T */
    private static function locked(User $by, GovernanceAct $act, callable $do): mixed
    {
        abort_unless(self::mayWrite($by), 403, 'ما دُفع من الأرباح يكتبه من يعدّل المحاضرَ ويرى مبالغَها');

        return DB::transaction(function () use ($act, $do) {
            $a = GovernanceAct::whereKey($act->id)->lockForUpdate()->get()->get(0);
            abort_if($a === null, 404);

            return $do($a);
        });
    }

    /** @return array<string, mixed> */
    private static function readPaper(User $by, GovernanceAct $a, string $id): array
    {
        FinDocument::whereKey($id)->lockForUpdate()->value('id');   // لا يأخذه محضران ولا محضرٌ وقضيةٌ معاً
        $d = SpendPaper::readable($by, [$id])[$id] ?? null;
        self::refuse($d === null, 'document', 'اختر المستندَ من القائمة.');
        assert($d !== null);
        $l = SpendPaper::read($d, (string) $a->company_id, Currency::canon($a->currency));
        self::refuse($l['why'] !== null, 'document', $l['why'] . ' فلا يُكتب دفعةً من هذه الأرباح.');
        self::refuse(($why = SpendPaper::taken($id)) !== null, 'document', (string) $why);
        self::refuse($l['day'] !== null && $l['day'] < $a->decided_on?->toDateString(), 'document', 'المستندُ قبل يوم القرار (' . $a->decided_on?->toDateString() . ').');

        return ['fin_document_id' => $id, 'live_key' => $id, 'asks' => (string) BigDecimal::of($l['paid'])->plus($l['owed']), 'day' => $l['day']];
    }

    /** @return array<string, mixed> */
    private static function readWord(GovernanceAct $a, string $amount, string $day, string $reference): array
    {
        [$amount, $wrong] = SpendPaper::typed($amount, Currency::canon($a->currency));
        $wrong = array_filter(['amount' => $wrong, 'paid_on' => match (true) {
            ! FactShape::isDay($day) => 'اكتب يومَ الدفع.',
            $day > today()->toDateString() => 'هذا اليومُ لم يأتِ بعد. تُكتب الدفعةُ بعد أن تقع.',
            $day < $a->decided_on?->toDateString() => 'هذا اليومُ قبل يوم القرار (' . $a->decided_on?->toDateString() . ').',
            default => null,
        }, 'reference' => match (true) {
            $reference === '' => 'اكتب رقمَ التحويل أو الشيك، ليُعرف أيُّ دفعةٍ هي.',
            mb_strlen($reference) > 120 => 'المرجعُ أطولُ من 120 حرفاً.',
            default => null,
        }]);
        if ($wrong !== []) throw ValidationException::withMessages($wrong);

        return ['amount' => $amount, 'paid_on' => $day, 'reference' => $reference, 'asks' => $amount, 'day' => $day];
    }

    /**
     * لا يُكتب لمالكٍ أكثرُ من نصيبه، ولا على المحضر أكثرُ ممّا وُزّع، ولا الدفعةُ نفسُها مرّتين.
     *
     * @param  array<string, mixed>  $owner
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $row
     */
    private static function fits(GovernanceAct $a, array $owner, array $lines, array $row): void
    {
        [$got, $due] = [$owner['lines'], $owner['due']];
        $asks = BigDecimal::of((string) $row['asks']);
        $field = isset($row['fin_document_id']) ? 'document' : 'amount';
        foreach ($got as $l) {
            self::refuse($l['state'] === 'word' && isset($row['reference']) && $l['day'] === $row['day'] && $asks->isEqualTo($l['paid']) && mb_strtolower((string) $l['reference']) === mb_strtolower((string) $row['reference']), 'reference', 'هذه الدفعةُ مكتوبةٌ لهذا المالك من قبل.');
        }
        // وما قال شخصٌ إنه ذهب إلى غير ملّاك ذلك اليوم لا ينقص حقَّهم: يبقى لكلٍّ نصيبُه، وتقول الصفحةُ إن المدفوع زاد عمّا وُزّع
        $lines = array_filter($lines, fn (array $l) => ! $l['none']);
        // ما لم يُدفع بعدُ من مستندٍ مربوطٍ محسوبٌ عليه: يُدفع فلا يزيد به أحدٌ عن نصيبه
        foreach ([['هذا أكثرُ ممّا بقي له', $due, $got], ['هذا أكثرُ ممّا بقي من الأرباح الموزَّعة', (string) $a->amount, $lines]] as [$say, $of, $made]) {
            if ($of === null) continue;
            $left = BigDecimal::of($of)->minus(self::sum($made)['paid'])->minus(self::sum($made)['owed']);
            self::refuse($asks->isGreaterThan($left), $field, $say . ': ' . SpendPaper::say((string) BigDecimal::max($left, BigDecimal::zero()), Currency::canon($a->currency)) . '.');
        }
    }

    /** الأثرُ يقول ما الذي كُتب ومتى، بلا مبلغٍ ولا اسم @param array<string, ?string> $more */
    private static function log(GovernanceAct $a, LegalDividendPayment $p, string $what, ?string $reason = null, array $more = []): void
    {
        hub_audit(self::AUDIT, GovernanceAct::MODULE, (string) $a->id, hub_fit(ActDesk::name($a) . ': ' . $what, 300), ['company_id' => $a->company_id, 'reason' => hub_fit($reason, 400),
            'after' => ['line' => (string) $p->id, 'from' => $p->fin_document_id === null ? 'مبلغٌ بمرجعه' : 'مستندٌ ماليّ'] + $more]);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
