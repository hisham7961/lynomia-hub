<?php

namespace App\Support\Insights\Decisions;

use App\Models\Decision;
use App\Models\DecisionOption;
use App\Models\DecisionRound;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Board/{DecisionDesk,DecisionWriting,Measures,OutcomeDesk}.php
 *
 * قضيةُ القرار: خياراتُه ودليلُه وما يُتوقَّع منه، ثم ما حدث. تُكتب مسودةً، فإذا اعتُمدت جُمّدت:
 * لا تُعدَّل بل تُفتح جولةٌ بعدها. والمسؤولُ والمهامُّ من سجلّات Hub نفسها (`exec_id` و`tasks.decision_id`).
 */
final class DecisionCase
{
    /** فعلُ التدقيق الواحد لكلِّ ما يُكتب في القضية، والتفصيلُ في اسم القيد */
    public const AUDIT_ACTION = 'قضية قرار';

    public const MOST_OPTIONS = 6;

    public const NOTHING = 'ترك الأمور كما هي';

    public const STATES = ['draft' => 'قيد الدراسة', 'agreed' => 'نافذ', 'judged' => 'سُجّلت نتيجته', 'replaced' => 'حلّت محلها جولة أحدث'];

    public const OUTCOMES = ['as_expected' => 'كما كان متوقعاً', 'better' => 'أفضل من المتوقع', 'worse' => 'أسوأ من المتوقع'];

    /** جداولُ القضية تصل بالترحيل: قبله يُقرأ القرارُ ويُكتب كما كان، بلا قضية */
    private static function here(): bool
    {
        return SchemaCache::hasTable('decision_rounds') && SchemaCache::hasTable('evidence_links') && SchemaCache::hasTable('score_weights');
    }

    public static function current(string $decisionId): ?DecisionRound
    {
        return self::here() ? DecisionRound::where('decision_id', $decisionId)->orderByDesc('round')->first() : null;
    }

    /** أتُجمَّد نصوصُ هذا القرار؟ (يسأله `Decision` قبل الحفظ) */
    public static function inForce(string $decisionId): bool
    {
        return in_array(self::current($decisionId)?->state, ['agreed', 'judged'], true);
    }

    /** ما يُكتب في القضية تعليلٌ للقرار، فيتبع حقلَ «سبب القرار» في الحجب والقراءة فقط */
    public static function mayWrite($user): bool
    {
        return hub_can($user, 'decisions', 'e') && hub_field_mode($user, 'decisions', 'reason') === '';
    }

    /** يعتمد صاحبُ القرار، أو حاملُ راية الاعتماد */
    public static function mayAgree($user, Decision $d): bool
    {
        return self::mayWrite($user) && (hub_flag($user, 'approve') || ((string) $d->owner_id !== '' && (string) $d->owner_id === (string) $user->id));
    }

    /* ── الكتابة ── */

    /** يفتح الجولةَ إن لم تكن، ويُقفلها ليكتب فيها واحدٌ في كلِّ مرة @param callable(DecisionRound): mixed $write */
    public static function draft(User $user, Decision $d, callable $write)
    {
        return DB::transaction(function () use ($user, $d, $write) {
            Decision::whereKey($d->id)->lockForUpdate()->first(['id']);
            $round = self::current($d->id);
            if (! $round) {
                $round = DecisionRound::create(['decision_id' => $d->id, 'currency' => setting('app.currency', 'د.ك'), 'created_by' => $user->id]);
                DecisionOption::create(['round_id' => $round->id, 'name' => self::NOTHING, 'is_nothing' => true]);
            }
            abort_unless($round->state === 'draft', 422, 'هذا القرار نافذ. أعد فتحه لتكتب جولة جديدة.');

            return $write($round);
        });
    }

    /** @param  array<string, mixed>  $in */
    public static function saveOption(DecisionRound $round, ?string $id, array $in): DecisionOption
    {
        $one = $id ? DecisionOption::where('round_id', $round->id)->findOrFail($id) : new DecisionOption(['round_id' => $round->id]);
        abort_if($one->is_nothing, 422, 'ترك الأمور كما هي لا يُعدَّل: عليه تُقاس بقية الخيارات');
        if (! $id) {
            abort_if($round->options()->count() >= self::MOST_OPTIONS, 422, 'ستة خيارات تكفي للمقارنة. احذف واحداً لتضيف غيره.');
            $one->pos = (int) $round->options()->max('pos') + 1;
        }
        // ما لم يُرسَل يبقى كما كُتب، فالمقارنةُ بما سيُحفظ لا بما وصل
        [$worst, $gain] = array_map(fn ($k) => array_key_exists($k, $in) ? $in[$k] : $one->getAttribute($k), ['worst', 'gain']);
        if (filled($worst) && filled($gain) && BigDecimal::of($worst)->isGreaterThan($gain)) {
            throw ValidationException::withMessages(['worst' => 'الحالة السيئة لا تكون أفضل من المتوقعة.']);
        }
        $one->fill($in)->save();
        hub_audit(self::AUDIT_ACTION, 'decisions', $round->decision_id, ($id ? 'تعديل خيار: ' : 'إضافة خيار: ') . $one->name);

        return $one;
    }

    public static function dropOption(DecisionRound $round, string $id): void
    {
        $one = $round->options()->findOrFail($id);
        abort_if($one->is_nothing, 422, 'ترك الأمور كما هي يبقى دائماً بين الخيارات');
        if ($round->chosen_option_id === $id) $round->update(['chosen_option_id' => null]);
        EvidenceLink::where('module', 'decisions')->where('record_id', $round->decision_id)->where('option_id', $id)
            ->whereNull('withdrawn_at')->update(['withdrawn_at' => now(), 'withdrawn_by' => auth()->id()]);
        $one->delete();
        hub_audit(self::AUDIT_ACTION, 'decisions', $round->decision_id, 'حذف خيار: ' . $one->name);
    }

    /** ما ينقص قبل الاعتماد @return list<string> */
    public static function notReady(Decision $d, ?DecisionRound $r): array
    {
        if (! $r) return ['اكتب الخيارات التي نظرتم فيها.'];
        $chosen = $r->chosen_option_id ? $r->options->firstWhere('id', $r->chosen_option_id) : null;

        return array_values(array_filter([
            $r->options->count() < 2 ? 'اكتب خياراً واحداً على الأقل إلى جانب ترك الأمور كما هي.' : null,
            ! $chosen ? 'اختر أحد الخيارات.' : null,
            $chosen && blank($r->chosen_why) ? 'اكتب سبب اختياره.' : null,
            $chosen && $chosen->law === 'blocked' ? 'القانون يمنع الخيار المختار.' : null,
            blank($d->exec_id) ? 'حدد المسؤول عن التنفيذ.' : null,
            blank($r->measure) || $r->expected_value === null ? 'اكتب بمَ تُقاس النتيجة وكم تتوقع.' : null,
            ! $r->review_on ? 'حدد يوم المراجعة.' : ($r->review_on->lte(today()) ? 'يوم المراجعة مضى. اختر يوماً قادماً.' : null),
        ]));
    }

    public static function agree(User $user, Decision $d): DecisionRound
    {
        abort_unless(self::mayAgree($user, $d), 403, 'يعتمد القرارَ صاحبُه أو من يملك راية الاعتماد');

        return self::draft($user, $d, function (DecisionRound $r) use ($user, $d) {
            $d->refresh();
            if ($lacks = self::notReady($d, $r)) throw ValidationException::withMessages(['case' => $lacks]);
            $by = Weights::inForce();
            $r->update(['state' => 'agreed', 'agreed_by' => $user->id, 'agreed_at' => now(),
                'agreed' => ['title' => $d->title, 'reason' => $d->reason, 'exec_id' => $d->exec_id,
                    'unbacked' => self::unbacked($r->options, Evidence::read($user, 'decisions', $d->id, true))] + $by]);
            hub_audit(self::AUDIT_ACTION, 'decisions', $d->id, 'اعتماد: ' . $d->title, ['after' => ['round' => $r->round,
                'option' => $r->options->firstWhere('id', $r->chosen_option_id)->name, 'expected' => $r->expected_value, 'review_on' => $r->review_on->toDateString()]]);

            return $r;
        });
    }

    /** النافذُ لا يُعدَّل بل يُنسخ: جولةٌ جديدة بخياراته ودليلها، والقديمةُ تبقى كما اعتُمدت */
    public static function reopen(User $user, Decision $d, string $why): DecisionRound
    {
        abort_unless(self::mayAgree($user, $d), 403, 'يعيد فتح القرار صاحبُه أو من يملك راية الاعتماد');

        return DB::transaction(function () use ($user, $d, $why) {
            Decision::whereKey($d->id)->lockForUpdate()->first(['id']);
            $old = self::current($d->id);
            abort_unless($old && in_array($old->state, ['agreed', 'judged'], true), 422, 'هذا القرار مفتوح أصلاً');
            $new = DecisionRound::create(['decision_id' => $d->id, 'round' => $old->round + 1, 'created_by' => $user->id, 'reopened_why' => $why]
                + $old->only(['currency', 'cash_available', 'measure', 'measure_unit', 'before_value', 'expected_value', 'higher_is_better', 'tolerance']));
            foreach ($old->options as $o) {
                $copy = DecisionOption::create(['round_id' => $new->id] + collect($o->getAttributes())->except(['id', 'round_id', 'created_at', 'updated_at'])->all());
                foreach (EvidenceLink::where('module', 'decisions')->where('record_id', $d->id)->where('option_id', $o->id)->whereNull('withdrawn_at')->orderBy('id')->get() as $e) {
                    EvidenceLink::create(['option_id' => $copy->id, 'digest' => Evidence::digest(['option_id' => $copy->id] + $e->getAttributes())]
                        + collect($e->getAttributes())->except(['id', 'option_id', 'digest', 'updated_at'])->all());
                }
            }
            if ($old->state === 'agreed') $old->update(['state' => 'replaced']);
            hub_audit(self::AUDIT_ACTION, 'decisions', $d->id, 'إعادة فتح: ' . $d->title, ['after' => ['round' => $new->round, 'why' => $why]]);

            return $new;
        });
    }

    /** النتيجةُ تُسجَّل مرةً واحدة، من يوم المراجعة فصاعداً، وبالوحدة التي اتُّفق عليها */
    public static function outcome(User $user, Decision $d, string $actual, ?string $unit, ?string $note): DecisionRound
    {
        abort_unless(self::mayWrite($user), 403);

        return DB::transaction(function () use ($user, $d, $actual, $unit, $note) {
            Decision::whereKey($d->id)->lockForUpdate()->first(['id']);
            $r = self::current($d->id);
            abort_unless($r?->state === 'agreed', 422, 'تُسجَّل النتيجة لقرار معتمد لم تُسجَّل نتيجته بعد');
            abort_if($r->review_on->gt(today()), 422, 'يوم المراجعة لم يحن بعد: ' . $r->review_on->toDateString());
            if (trim((string) $unit) !== trim((string) $r->measure_unit) && ! Currency::same($unit, $r->measure_unit)) {
                throw ValidationException::withMessages(['unit' => 'اتُّفق على القياس بوحدة «' . $r->measure_unit . '»، ولا يقارَن رقمان بوحدتين.']);
            }
            $r->update(['state' => 'judged', 'actual_value' => $actual, 'outcome' => self::judge($r, $actual)['outcome'],
                'outcome_note' => $note, 'outcome_by' => $user->id, 'outcome_at' => now()]);
            hub_audit(self::AUDIT_ACTION, 'decisions', $d->id, 'نتيجة: ' . $d->title . '، ' . self::OUTCOMES[$r->outcome],
                ['after' => ['expected' => $r->expected_value, 'actual' => $r->actual_value]]);

            return $r;
        });
    }

    /**
     * ما حدث مقابل ما كان متوقعاً، بالهامش الذي اتُّفق عليه قبله.
     *
     * @return array{variance: string, off_percent: ?string, outcome: string}
     */
    public static function judge(DecisionRound $r, string $actual): array
    {
        $expected = BigDecimal::of($r->expected_value);
        $variance = BigDecimal::of($actual)->minus($expected);
        $span = $expected->abs()->multipliedBy($r->tolerance)->dividedBy(100, 6, RoundingMode::HALF_UP);

        return ['variance' => (string) $variance,
            'off_percent' => $expected->isZero() ? null : (string) $variance->multipliedBy(100)->dividedBy($expected->abs(), 2, RoundingMode::HALF_UP),
            'outcome' => match (true) {
                $variance->abs()->isLessThanOrEqualTo($span) => 'as_expected',
                $variance->isPositive() === $r->higher_is_better => 'better',
                default => 'worse',
            }];
    }

    /* ── القراءة ── */

    /** كلُّ ما تعرضه صفحةُ القرار، بعين هذا القارئ @return array<string, mixed>|null */
    public static function page(User $user, Decision $d): ?array
    {
        if (! self::here()) return null;
        $round = self::current($d->id);
        $words = hub_field_mode($user, 'decisions', 'reason') !== 'hide';
        $evidence = Evidence::read($user, 'decisions', $d->id, $words);
        $by = $round?->agreed ? ['weights' => Weights::ordered($round->agreed['weights']), 'least' => (string) $round->agreed['least'],
            'version' => $round->agreed['version']] : Weights::inForce();
        $options = $round ? $round->options : collect();
        // ما اعتُمد يُقرأ بدليله يومَ اعتُمد: سحبُ دليلٍ بعده يظهر في الأدلّة ولا يغيّر ما قيل للموقّع
        $unbacked = $round?->agreed['unbacked'] ?? self::unbacked($options, $evidence);
        $tasks = hub_read('tasks', $user)?->where('decision_id', $d->id)->orderBy('created_at')->orderBy('id')->limit(100)->get(['id', 'title', 'status']);

        return ['round' => $round, 'options' => $options, 'evidence' => $evidence, 'by' => $by, 'words' => $words,
            'weighing' => $round ? Weighing::of($options, $by['weights'], $by['least'], $round->cash_available, $unbacked) : null,
            'lacks' => $round && $round->state !== 'draft' ? [] : self::notReady($d, $round),
            'judged' => $round?->actual_value !== null ? self::judge($round, $round->actual_value) : null,
            'before' => DecisionRound::where('decision_id', $d->id)->where('round', '<', $round->round ?? 0)->with('options')->orderByDesc('round')->get(),
            'tasks' => $tasks, 'mayWrite' => self::mayWrite($user), 'mayAgree' => self::mayAgree($user, $d),
            'waiting' => Weights::mayPropose($user) ? Weights::waiting() : null];
    }

    /** خياراتٌ بلا دليلٍ يسندها @return list<string> */
    private static function unbacked($options, array $evidence): array
    {
        return $options->reject->is_nothing->filter(fn ($o) => ($evidence['strength'][$o->id]['level'] ?? Evidence::UNKNOWN) === Evidence::UNKNOWN)->pluck('id')->values()->all();
    }

    /** قراراتٌ حان يومُ مراجعتها ولم تُسجَّل نتيجتُها، في نطاق هذا القارئ */
    public static function toReview($user): int
    {
        return self::dueBy($user, today()->toDateString())?->count() ?? 0;
    }

    /** ما يُراجَع إلى هذا اليوم ولم تُسجَّل نتيجتُه. وبلا يوم: كلُّ نافذٍ ينتظر مراجعته @return \Illuminate\Database\Query\Builder|null */
    public static function dueBy($user, ?string $day = null)
    {
        $mine = self::here() ? hub_read('decisions', $user) : null;
        $rounds = DecisionRound::where('state', 'agreed')->select('decision_id');
        if ($day !== null) $rounds->where('review_on', '<', \Carbon\CarbonImmutable::parse($day)->addDay()->toDateString());

        return $mine?->whereIn('id', $rounds);
    }
}
