<?php

namespace App\Support\Insights\Strategy\Worth;

use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\User;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * ما يفعله النظامُ في أيام القياس: يقرأ المقياسَ بعد أن تنتهي، وينبّه حين يُقاس تحسينٌ وينتظر تصديقاً، أو تنتهي أيامُه
 * ولا يُقرأ، أو يتغيّر رقمُ مصدره بعد تصديقه. ولا يصدّق شيئاً: المتوقَّعُ لا يصير متحقِّقاً بمرور الوقت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Value/{Results,AfterTheirDays}.php
 */
final class WorthWatch
{
    public const DOMAIN = 'value';

    /** بعد نهاية الأيام بهذا العدد لا تصلح قيمةُ اليوم جواباً عنها */
    public const LATE = 14;

    /** يُراجَع رقمُ المصدر بعد التصديق هذه المدة */
    private const FOLLOWED = 180;

    /** أيامٌ يُنتظر فيها المصدرُ قبل أن يُقال إن المقياسَ لم يُقرأ */
    private const PATIENCE = 3;

    /** من يُسأل أن يصدّق: أوّلُ من يملك ذلك، لا كلُّهم */
    private const ASKED = 5;

    /** ما يُفحص في الشركات المفعَّلة، وما بقي له تنبيهٌ مفتوح @return list<string> */
    public static function improvements(): array
    {
        $q = Improvement::query()->where('state', 'open');
        $live = $q->whereIn('company_id', CompanyFeatures::onlyEnabled(SectionAccess::VALUE))->orderBy('id')->pluck('id');
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('dedup_key', 'like', self::DOMAIN . ':im:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('subject');

        return array_values(array_unique([...$live->map('strval')->all(), ...$open->map('strval')->all()]));
    }

    /** @return 'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function check(string $id): string
    {
        $i = Improvement::query()->find($id);
        if ($i === null || $i->state !== 'open' || ! CompanyFeatures::on(SectionAccess::VALUE, $i->company_id)) return self::tell($id, null, []);
        $why = self::measure($i);
        self::reviewed($i);
        $s = Stage::of($i);

        return match (true) {
            $s->name === 'measured' => self::tell($id, 'attest', ['title' => "قيس تحسينُ «{$i->name}» وينتظر تصديقاً", 'body' => "انتهت أيامُ قياسه في {$s->to}. يصدّق قيمتَه من لم يعمل فيه.", 'recipients' => self::attesters($i)] + self::about($i)),
            $s->name === 'moved' => self::tell($id, 'moved', ['title' => "تغيّر رقمُ المصدر بعد تصديق «{$i->name}»", 'body' => 'ما صُدِّق يبقى كما كُتب. اقرأ المقياسَ من جديد إن أردت أن يُصدَّق على رقمه اليوم.', 'recipients' => array_filter([$i->created_by, $s->attested?->written_by])] + self::about($i)),
            $s->name === 'unread' && ($s->to === null || $s->to < today()->subDays(self::PATIENCE)->toDateString()) => self::tell($id, 'unread', ['title' => "لم يُقَس تحسينُ «{$i->name}»", 'body' => ($why ?? $s->why ?? 'لم يُقرأ مقياسُه') . '.', 'recipients' => [$i->created_by]] + self::about($i)),
            default => self::tell($id, null, []),
        };
    }

    /**
     * يقرأ المقياسَ إن انتهت أيامُه، ويكتب ما كان نسخةً. الرقمُ نفسُه لا يُكتب مرتين
     *
     * @param  bool  $asked  طلبه إنسان: يُقرأ من جديد ولو قيس من قبل أو صُدِّق
     * @return ?string لِمَ لم يُقرأ، وnull إن قُرئ أو لم يحن
     */
    public static function measure(Improvement $i, bool $asked = false): ?string
    {
        return DB::transaction(function () use ($i, $asked) {
            $i = self::row($i->id);
            $s = Stage::of($i);
            // ما يُقرأ في يومه يُقرأ مرةً: قيمتُه بعد أسبوعٍ ليست جواباً أصحَّ عن أيامه
            $due = $s->name === 'unread' || ($s->measured !== null && $i->state === 'open' && ($asked || ($s->name === 'measured' && self::sums($i))));
            if (! $due) return null;
            if ($s->from === null || $s->to === null) return $s->why;
            $r = self::read($i, $s->from, $s->to, $s->doneOn);
            if (is_string($r)) return $r;
            if ($s->measured !== null && BigDecimal::of($s->measured->amount)->isEqualTo($r['amount'])) {
                if ($s->measured->moved_at !== null) $s->measured->update(['moved_to' => null, 'moved_at' => null]);

                return null;
            }
            self::write($i, 'measured', ['amount' => $r['amount'], 'ground' => $r['ground']]);

            return null;
        });
    }

    /** نسخةٌ بعدها تُنهي ما قبلها @param array<string, mixed> $of */
    public static function write(Improvement $i, string $kind, array $of): ImprovementValue
    {
        $q = ImprovementValue::query()->where('improvement_id', $i->id)->where('kind', $kind);
        $q->orderByDesc('version');
        $last = $q->first();
        if ($last !== null && $last->ended_at === null) $last->update(['ended_at' => now()]);

        return ImprovementValue::query()->create($of + ['improvement_id' => $i->id, 'company_id' => $i->company_id, 'kind' => $kind, 'version' => ($last->version ?? 0) + 1]);
    }

    /** التحسينُ يُقفل قبل قراءة أيِّ شيءٍ عنه */
    public static function row(string $id): Improvement
    {
        $q = Improvement::query()->whereKey($id);
        $q->lockForUpdate();

        return $q->firstOrFail();
    }

    /** بعد التصديق: أما زال المصدرُ يقول ما قاله؟ ما صُدِّق لا يُغيَّر، بل يُقال إن رقمَه تغيّر */
    private static function reviewed(Improvement $i): void
    {
        if (! self::sums($i)) return;
        DB::transaction(function () use ($i) {
            $i = self::row($i->id);
            $s = Stage::of($i);
            $m = $s->measured;
            if ($m === null || ! in_array($s->name, ['attested', 'moved'], true) || $s->attested?->created_at?->lt(today()->subDays(self::FOLLOWED))) return;
            $r = self::read($i, (string) $s->from, (string) $s->to, $s->doneOn);
            if (is_string($r)) return;   // ما لا يُقرأ الآن لم يقل شيئاً آخر
            $to = BigDecimal::of($m->amount)->isEqualTo($r['amount']) ? null : $r['amount'];
            if ($to === null ? $m->moved_at === null : $m->moved_to !== null && BigDecimal::of($m->moved_to)->isEqualTo($to)) return;
            $m->update(['moved_to' => $to, 'moved_at' => $to === null ? null : now()]);
        });
    }

    /** لِمَ لا يُقرأ مقياسُه الآن؟ null = يُقرأ */
    public static function blocked(Improvement $i, Stage $s): ?string
    {
        if ($s->from === null || $s->to === null) return $s->why;
        $r = self::read($i, $s->from, $s->to, $s->doneOn);

        return is_string($r) ? $r : null;
    }

    private static function sums(Improvement $i): bool
    {
        return str_starts_with($i->gauge, 'figure:');
    }

    /**
     * قبلُ وبعدُ من المقياس نفسِه: الأيامُ بعددها لما يُجمع (وما قبلُ يُقرأ من جديد: قد يكتمل مصدرُه بعد كتابته)، وخطُّ
     * الأساس المكتوبُ لما عداه
     *
     * @return array{amount: string, ground: array<string, mixed>}|string
     */
    private static function read(Improvement $i, string $from, string $to, ?string $doneOn): array|string
    {
        $g = Gauge::find($i->gauge, $i->company_id);
        if ($g === null) return 'المقياسُ لم يعد قائماً، أو صارت قيمتُه تُكتب باليد';
        if ($g->print() !== $i->gauge_print) return 'تغيّر ما يحسبه المقياسُ بعد كتابة خطِّ الأساس، فلا يُقارَن ما قبلُ بما بعدُ';
        if ($g->sums()) {
            $after = $g->over($from, $to);
            if ($after['value'] !== null && $after['to'] < $to) return "لم يكتمل استيرادُ هذه الأيام: وصل المصدرُ حتى {$after['to']}";
            $before = $g->over((string) $i->base_from?->toDateString(), $i->base_to->toDateString());
        } else {
            if ($to < today()->subDays(self::LATE)->toDateString()) return 'فاتت أيامُه ولم يُقرأ في وقتها، وقيمةُ اليوم ليست جواباً عنها';
            $after = $g->now();
            if ($after['value'] !== null && $after['to'] < $to) return "آخرُ ما سُجّل منه في {$after['to']}، قبل نهاية أيام القياس";
            $before = ['value' => $i->base, 'unit' => $i->unit, 'from' => null, 'to' => $i->base_to->toDateString(), 'why' => null, 'notes' => []];
        }
        foreach ([$before, $after] as $one) if ($one['value'] === null) return (string) $one['why'];
        foreach ([$before, $after] as $one) if (($one['unit'] === null ? null : hub_fit($one['unit'], 40)) !== $i->unit) return 'تغيّرت وحدةُ المقياس أو عملتُه بعد كتابة خطِّ الأساس';
        $won = BigDecimal::of((string) $after['value'])->minus((string) $before['value']);
        $kept = fn (array $x) => ['value' => PlanStanding::plain($x['value']), 'from' => $x['from'], 'to' => $x['to']];

        return ['amount' => (string) ($i->better === 'down' ? $won->negated() : $won)->toScale(6, RoundingMode::HALF_UP),
            'ground' => ['before' => $kept($before), 'after' => ['from' => $from, 'to' => $to] + $kept($after), 'done' => $doneOn, 'notes' => array_values(array_unique([...$before['notes'], ...$after['notes']]))]];
    }

    /** من يملك أن يصدّق ولم يعمل فيه @return list<string> */
    private static function attesters(Improvement $i): array
    {
        $out = [];
        $hands = WorthDesk::hands($i);
        $q = User::query()->with('role');
        $q->where('status', User::STATUS_ACTIVE)->orderBy('id');
        foreach ($q->get() as $u) {
            if (count($out) === self::ASKED) break;
            if (WorthDesk::bar($u, $i, $hands) === null) $out[] = (string) $u->id;
        }

        return $out;
    }

    /** خبرٌ واحدٌ مفتوحٌ لكلِّ تحسين: ما سبقه يُغلق @param array<string, mixed> $finding @return 'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    private static function tell(string $id, ?string $kind, array $finding): string
    {
        foreach (['attest', 'moved', 'unread'] as $k) if ($k !== $kind) AlertEngine::settle(self::DOMAIN . ":im:{$k}:{$id}");

        return $kind === null ? 'fine' : AlertEngine::raise(self::DOMAIN . ":im:{$kind}:{$id}", $finding)['outcome'];
    }

    /** يقرؤه من يقرأ القسمَ والسجلَّ وحالَه. ولا رقمَ في نصِّه: المقياسُ قد لا يظهر لمن يقرأ الخبر @return array<string, mixed> */
    private static function about(Improvement $i): array
    {
        return ['module' => $i->module, 'record_id' => $i->record_id, 'fields' => ['status'], 'company_id' => $i->company_id, 'severity' => 'medium', 'domain' => self::DOMAIN, 'subject' => $i->id, 'link' => WorthDesk::link($i), 'reopen_after_min' => 7 * 1440];
    }
}
