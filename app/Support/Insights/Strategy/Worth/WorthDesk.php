<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\Remediation;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Value/{Improvements,Results,Hands}.php
 *
 * ما يفعله الناسُ بتحسين: يعلّقونه بسجلٍّ لم يبدأ، ويقولون ما ينتظرونه، ثم يصدّق قيمتَه من لم يعمل فيه. خطُّ الأساس
 * يقرؤه النظامُ يومَ يُعلَّق ولا يكتبه أحد، والمصدَّقُ لا يزيد على ما قيس.
 */
final class WorthDesk
{
    use Refuses;

    public const AUDIT_ACTION = 'قيمة التحسينات';

    /** أيامُ القياس بعد التنفيذ، ومثلُها قبله لما يُجمع */
    public const DAYS = [7 => 'أسبوع', 14 => 'أسبوعان', 30 => 'شهر', 60 => 'شهران', 90 => 'ثلاثة أشهر', 180 => 'ستة أشهر'];

    /** @param array{name: string, module: string, record: string, gauge: string, days: int|string, expected?: ?string, note?: ?string} $in */
    public static function open(User $u, string $companyId, array $in): Improvement
    {
        SectionAccess::demandWrite(SectionAccess::VALUE, $u, $companyId);
        [$module, $record, $days] = [$in['module'], $in['record'], (int) $in['days']];
        self::refuse(! self::mayHang($u, $module, $record, $companyId), 'اختر السجلَّ من القائمة.', 'on');
        $g = Gauge::find($in['gauge'], $companyId);
        if ($g === null || ! $g->seenBy($u)) throw self::no('اختر المقياسَ من القائمة.', 'gauge');
        self::expects($in);
        $base = $g->before($days);
        self::refuse($base['value'] === null, 'لا يُقرأ هذا المقياسُ الآن: ' . $base['why'] . '. اختر غيرَه، أو عُد حين يُقرأ.', 'gauge');

        return DB::transaction(function () use ($u, $companyId, $in, $module, $record, $days, $g, $base) {
            // السجلُّ يُقفل أولاً: لا يبدأ تنفيذُه، ولا يُعلَّق به تحسينٌ ثانٍ، بين الفحص والكتابة
            DB::table(hub_mod($module)['table'])->where('id', $record)->lockForUpdate()->value('id');
            $w = Work::one($module, $record);
            self::refuse($w->state !== 'waiting', $w->said() . '، وخطُّ الأساس يُكتب قبل أن يبدأ التنفيذ.', 'on');
            self::refuse(Work::everDone($module, $record), 'نُفِّذ هذا السجلُّ مرةً ثم أُعيد فتحُه، فلا قبلَ له يُقاس.', 'on');
            self::refuse(Improvement::query()->where('module', $module)->where('record_id', $record)->where('gauge', $g->key())->where('state', 'open')->exists(), 'لهذا السجل تحسينٌ مفتوحٌ بالمقياس نفسِه.', 'gauge');
            $i = Improvement::query()->create(['company_id' => $companyId, 'name' => $in['name'], 'module' => $module, 'record_id' => $record, 'gauge' => $g->key(), 'gauge_name' => hub_fit($g->name, 200), 'gauge_print' => $g->print(),
                'unit' => $base['unit'] === null ? null : hub_fit($base['unit'], 40), 'better' => $g->better, 'days' => $days, 'base' => (string) BigDecimal::of((string) $base['value'])->toScale(6, \Brick\Math\RoundingMode::HALF_UP), 'base_from' => $base['from'], 'base_to' => $base['to'], 'created_by' => $u->id]);
            self::log($i, 'خطُّ أساس');
            self::expected($u, $i, $in);

            return $i;
        });
    }

    /** ما ننتظره، قبل أن يبدأ التنفيذ. ما يتغيّر نسخةٌ بعدها @param array{expected?: ?string, note?: ?string} $in */
    public static function expect(User $u, Improvement $i, array $in): void
    {
        self::expects($in, true);
        self::locked($u, $i, function (Improvement $i) use ($u, $in) {
            $s = Stage::of($i);
            self::refuse($s->name !== 'waiting' || $s->work->state !== 'waiting', 'المتوقَّعُ يُكتب قبل أن يبدأ التنفيذ. ما بعده يُقاس.', 'expected');
            self::expected($u, $i, $in, $s->expected);
        });
    }

    /** ما قيس لا يُترك: خسارتُه تُقال كربحه */
    public static function drop(User $u, Improvement $i, string $why): void
    {
        self::locked($u, $i, function (Improvement $i) use ($u, $why) {
            if ($i->state === 'dropped') return;
            self::refuse(Stage::of($i)->measured !== null, 'قيس هذا التحسين، فلا يُترك. صدّق ما كان منه ولو كان خسارة.', 'why');
            $i->update(['state' => 'dropped', 'dropped_why' => $why, 'dropped_by' => $u->id, 'dropped_on' => today()->toDateString()]);
            self::log($i, 'ترك التحسين');
        });
    }

    /** ما تعلّمناه ممّا انتهى أمرُه: يُقرأ حين يُعلَّق تحسينٌ بعده. وما يُكتب ثانيةً يحلُّ محلَّ الأول */
    public static function learn(User $u, Improvement $i, string $lesson): void
    {
        self::locked($u, $i, function (Improvement $i) use ($u, $lesson) {
            self::refuse(! WorthBook::seesNumbers($u, $i), 'لا تقرأ ما قيس به هذا التحسين.', 'lesson');
            self::refuse(! in_array(Stage::of($i)->name, WorthBook::LEARNS, true), 'يُكتب ما تعلّمناه بعد أن تُصدَّق القيمةُ أو يُترك التحسين.', 'lesson');
            if ($i->lesson === $lesson) return;
            $i->update(['lesson' => $lesson, 'lesson_by' => $u->id, 'lesson_on' => today()->toDateString()]);
            self::log($i, 'ما تعلّمناه');
        });
    }

    /** يقرأ المقياسَ الآن. لا يكتب أحدٌ رقماً بيده */
    public static function measure(User $u, Improvement $i): void
    {
        self::demand($u, $i);
        $s = Stage::of($i);
        self::refuse(! in_array($s->name, ['unread', 'measured', 'moved', 'attested'], true), 'لم تنتهِ أيامُ القياس بعد.', 'measure');
        $why = WorthWatch::measure($i, asked: true);
        self::refuse($why !== null, "لم يُقَس: {$why}.", 'measure');
        WorthWatch::check($i->id);
    }

    /** الحقُّ قبل أيِّ شيء، ثم ما يُصدَّق: ٤٠٤ لمن لا يراه، و٤٠٣ لمن لا يصدّقه */
    public static function demandAttest(User $u, Improvement $i): Stage
    {
        abort_unless(WorthBook::sees($u, $i), 404);
        $bar = self::bar($u, $i);
        abort_if($bar !== null, 403, (string) $bar);
        $s = Stage::of($i);
        self::refuse($s->measured === null, 'لم يُقَس بعد، فلا شيءَ يُصدَّق.', 'amount');
        self::refuse($s->name === 'moved', 'تغيّر رقمُ المصدر بعد القياس. اقرأه من جديد ثم صدّق.', 'amount');
        self::refuse($s->name !== 'measured', 'صُدِّقت هذه القراءةُ من قبل.', 'amount');

        return $s;
    }

    /**
     * قيمةُ التحسين كما يراها من لم يعمل فيه: ما قيس كلُّه أو بعضُه أو لا شيء منه، ومعه ما حدث غيرُه في تلك الأيام
     *
     * @param  array{amount: string, cost?: ?string, cost_currency?: ?string, beside: string, note?: ?string}  $in
     * @param  string  $seen  `WorthBook::sum` كما كانت أمام من صدّق
     */
    public static function attest(User $u, Improvement $i, array $in, string $seen): ImprovementValue
    {
        $v = DB::transaction(function () use ($u, $i, $in, $seen) {
            $i = WorthWatch::row($i->id);
            $s = self::demandAttest($u, $i);
            $m = $s->measured;
            self::refuse($m === null || ! hash_equals(WorthBook::sum($i, $s), $seen), 'تغيّر ما قيس بعد أن فتحت الصفحة. اقرأه ثم صدّق.', 'amount');
            [$won, $all] = [BigDecimal::of($in['amount']), BigDecimal::of((string) $m?->amount)];
            self::refuse($won->abs()->isGreaterThan($all->abs()) || (! $won->isZero() && $won->getSign() !== $all->getSign()), 'لا يُصدَّق أكثرُ مما قيس: ' . Words::change((string) $all, $i->unit) . '.', 'amount');
            self::refuse(! $won->isEqualTo($all) && blank($in['note'] ?? null), 'اكتب لماذا لا تنسب إليه كلَّ ما قيس.', 'note');
            $cost = filled($in['cost'] ?? null) ? $in['cost'] : null;
            self::refuse($cost !== null && blank($in['cost_currency'] ?? null), 'اختر عملةَ الكلفة.', 'cost_currency');
            $v = WorthWatch::write($i, 'attested', ['amount' => (string) $won->toScale(6), 'cost' => $cost, 'cost_currency' => $cost === null ? null : $in['cost_currency'], 'ground' => ['value' => $m?->id],
                'beside' => $in['beside'], 'note' => filled($in['note'] ?? null) ? $in['note'] : null, 'written_by' => $u->id]);
            self::log($i, "تصديق القيمة، النسخة {$v->version}");
            // المالكُ وحدَه يصدّق ما عمل فيه، ويُكتب ذلك استثناءً باسمه
            if (in_array((string) $u->id, self::hands($i), true)) self::log($i, "تصديق القيمة، النسخة {$v->version}", TwoPeople::AUDIT_OWNER_SELF, 'عمل في التحسين وصدّق قيمتَه، وهذا مسموحٌ للمالك وحدَه');

            return $v;
        });
        WorthWatch::check($i->id);

        return $v;
    }

    /** ما انتهت أيامُه ولم يُقَس: مهمةٌ واحدة لمن يبحث عن سببه @return array{task: Task, created: bool} */
    public static function task(User $u, Improvement $i): array
    {
        abort_unless(WorthBook::sees($u, $i), 404);
        $s = Stage::of($i);
        self::refuse($s->name !== 'unread', 'لا يحتاج قياسُه عملاً الآن.', 'measure');

        return Remediation::open(['kind' => 'value', 'module' => $i->module, 'record' => $i->record_id, 'key' => "value:unread:{$i->id}", 'title' => "تحسينُ «{$i->name}» لم يُقَس", 'body' => (WorthWatch::blocked($i, $s) ?? 'لم يُقرأ مقياسُه بعد') . '. أصلح ما يمنع القياس، ثم اقرأه من صفحة التحسين.',
            'company_id' => $i->company_id, 'project_id' => null, 'name' => $i->name, 'link' => self::link($i)], [], $u);
    }

    /** لِمَ لا يصدّق هذا الحسابُ قيمةَ التحسين؟ null = يصدّقها @param list<string>|null $hands */
    public static function bar(User $u, Improvement $i, ?array $hands = null): ?string
    {
        return match (true) {
            ! TwoPeople::isPerson($u) || ! hub_flag($u, 'approve') => 'التصديقُ لمن يحمل رايةَ الاعتماد',
            ! SectionAccess::mayWrite(SectionAccess::VALUE, $u, $i->company_id) => 'التصديقُ لمن يعدّل الأهداف في هذه الشركة',
            ! WorthBook::sees($u, $i) => 'لا تقرأ السجلَّ الذي عُلِّق به هذا التحسين',
            ! WorthBook::seesNumbers($u, $i) => 'لا تقرأ ما قيس به هذا التحسين، فلا تصدّقه',
            ! hub_is_owner($u) && in_array((string) $u->id, $hands ?? self::hands($i), true) => 'عملتَ في هذا التحسين، فيصدّقه غيرُك',
            TwoPeople::oneOf($u, $hands ?? self::hands($i)) !== null => 'حسابُك وحسابُ من عمل في هذا التحسين يدخلهما شخصٌ واحد، فيصدّقه غيرُكما',
            default => null,
        };
    }

    /** @return list<string> */
    public static function hands(Improvement $i): array
    {
        return self::handsOf([$i])[$i->id];
    }

    /** من له يدٌ في كلٍّ منها: من علّقه، ومن قال ما ينتظره منه، ومن عمل في سجله يوماً @param list<Improvement> $all @return array<string, list<string>> بمعرّف التحسين */
    public static function handsOf(array $all): array
    {
        $said = $ids = $out = [];
        foreach ($all as $i) $ids[$i->module][$i->record_id] = $i->record_id;
        foreach (ImprovementValue::query()->whereIn('improvement_id', array_map(fn (Improvement $i) => $i->id, $all))->where('kind', 'expected')->whereNotNull('written_by')->orderBy('id')->get(['improvement_id', 'written_by']) as $v) $said[$v->improvement_id][] = (string) $v->written_by;
        $worked = Work::hands(array_map(array_values(...), $ids));
        foreach ($all as $i) $out[$i->id] = array_values(array_unique([$i->created_by, ...$said[$i->id] ?? [], ...$worked["{$i->module}:{$i->record_id}"]]));

        return $out;
    }

    /** أيصلح هذا السجلُّ ليُعلَّق به؟ يقرؤه الكاتبُ هو وحالَه في هذه الشركة */
    public static function mayHang(User $u, string $module, string $record, string $companyId): bool
    {
        return isset(Work::KINDS[$module]) && hub_field_mode($u, $module, 'status') !== 'hide' && (bool) Work::open($u, $module, $companyId)?->where('id', $record)->exists();
    }

    /** رابطُ التحسين داخليّاً، ومعه الشركة: به يُعرف من يقرأ إشعارَه */
    public static function link(Improvement $i): string
    {
        return route('value.show', ['id' => $i->id, 'company' => $i->company_id], false);
    }

    /** @param array{expected?: ?string, note?: ?string} $in */
    private static function expects(array $in, bool $need = false): void
    {
        $n = $in['expected'] ?? null;
        self::refuse($need && blank($n), 'اكتب كم ننتظر أن يتحسّن.', 'expected');
        if (blank($n)) return;
        self::refuse(! BigDecimal::of($n)->isPositive(), 'اكتب كم ننتظر أن يتحسّن، رقماً أكبر من صفر.', 'expected');
        self::refuse(blank($in['note'] ?? null), 'اكتب على أيِّ أساسٍ ننتظر هذا.', 'note');
    }

    /** @param array{expected?: ?string, note?: ?string} $in */
    private static function expected(User $u, Improvement $i, array $in, ?ImprovementValue $last = null): void
    {
        if (blank($in['expected'] ?? null)) return;
        // ضغطتان على «احفظ» قولٌ واحد
        if ($last !== null && $last->note === $in['note'] && BigDecimal::of($last->amount)->isEqualTo($in['expected'])) return;
        $v = WorthWatch::write($i, 'expected', ['amount' => (string) BigDecimal::of($in['expected'])->toScale(6), 'note' => $in['note'] ?? null, 'written_by' => $u->id]);
        self::log($i, "ما ننتظره، النسخة {$v->version}");
    }

    private static function demand(User $u, Improvement $i): void
    {
        abort_unless(WorthBook::sees($u, $i), 404);
        SectionAccess::demandWrite(SectionAccess::VALUE, $u, $i->company_id);
    }

    /** @param callable(Improvement): void $do */
    private static function locked(User $u, Improvement $i, callable $do): void
    {
        self::demand($u, $i);
        DB::transaction(fn () => $do(WorthWatch::row($i->id)));
        WorthWatch::check($i->id);
    }

    /** عند الشركة لا على السجل، وبلا اسم التحسين ولا ما كُتب معه: تاريخُ السجل وآخرُ النشاط يقرؤهما من لا يقرأ التحسين */
    private static function log(Improvement $i, string $what, string $action = self::AUDIT_ACTION, ?string $why = null): void
    {
        hub_audit($action, SectionAccess::module(SectionAccess::VALUE), null, $what, ['company_id' => $i->company_id, 'reason' => $why, 'after' => ['improvement' => $i->id]]);
    }

    /** أهي عملةُ المقياس نفسُها؟ ما عداها يُكتب بجانبه ولا يُطرح منه */
    public static function sameMoney(?string $unit, ?string $currency): bool
    {
        return filled($unit) && filled($currency) && Currency::same($unit, $currency);
    }
}
