<?php

namespace Tests\Feature\Review33;

use App\Models\{AiBudget, AiUsageEvent};
use App\Support\Ai\Governance\{AiBudgets, AiGovernance, AiLedger};
use App\Support\Ai\Workforce\{Orders, Runner};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Workforce\DigitalCase;

/** حياةُ النداء على السقوف بكلِّ ترتيب: حجزٌ وجوابٌ وفاتورةٌ وانتهاءٌ وإفراجٌ وتكرارٌ وموت. والحسابُ يُعاد من جديدٍ خارج الشيفرة بعد كلِّ خطوة */
class BudgetLifeTest extends DigitalCase
{
    private static int $adopted = 0;

    /** @return array<string, array{0:int}> */
    public static function seeds(): array
    {
        return array_combine(array_map(fn ($i) => "seed {$i}", range(1, 30)), array_map(fn ($i) => [$i], range(1, 30)));
    }

    #[DataProvider('seeds')]
    public function test_ما_على_السقوف_هو_ما_وقع(int $seed): void
    {
        mt_srand($seed);
        $orders = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $office = (string) Str::uuid();
        $co = (string) $this->alpha->id;
        $mk = fn (string $type, ?string $id, string $period, ?int $lim, bool $enforce = true) => AiBudget::create(['key' => $type . Str::random(5), 'label' => $type, 'scope_type' => $type, 'scope_id' => $id, 'period' => $period, 'limit_micro' => $lim, 'enforce' => $enforce, 'enabled' => true]);
        $caps = [$mk('global', null, 'daily', 60_000), $mk('company', $co, 'monthly', 90_000), $mk('purpose', 'workforce', 'monthly', 500, false), $mk('office', $office, 'monthly', 40_000), $mk('order', $orders[0], 'total', 9_000)];
        $limits = [];
        foreach ($caps as $b) if ($b->enforce) $limits[(string) $b->id] = (int) $b->limit_micro;
        $work = array_map(fn ($b) => (string) $b->id, array_slice($caps, 3));
        $runs = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        foreach ($runs as $r) { $limits[$r] = 12_000; $work[] = $r; }
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-31 20:00', config('app.timezone')));
        $die = false;
        AiUsageEvent::updated(function () use (&$die) { if ($die) throw new \Error('مات'); });

        /** @var array<string, array<string, mixed>> $x */
        $x = [];
        $trail = [];
        for ($i = 0; $i < 70; $i++) {
            $this->travel(mt_rand(0, 40))->minutes();
            $id = $x === [] ? null : array_keys($x)[mt_rand(0, count($x) - 1)];
            $op = $id === null ? 'open' : ['cap', 'open', 'open', 'ok', 'tokens', 'blank', 'timeout', 'away', 'abandon', 'bill', 'bill', 'expire', 'dies'][mt_rand(0, 12)];
            $trail[] = $op . ($id === null ? '' : ' ' . substr($id, 0, 4));
            $e = $id === null ? null : AiUsageEvent::query()->findOrFail($id);
            $live = $id !== null && in_array($x[$id]['s'], ['held', 'expired'], true);
            // ما في يد العامل حجوزاتُه كما أُخذت، لا كما صارت
            $h = $id === null ? [] : $x[$id]['holds'];
            $c = mt_rand(0, 6_000);
            if ($op === 'cap') {
                // سقفٌ يوضع على مهمّةٍ جرت نداءاتُها، ويُخفض، ويُعطَّل ويعود، ويُحذف ويعود: ما عليه دفترُ نداءاتها في كلِّ حال
                $of = $orders[mt_rand(0, 2)];
                $b = AiBudget::withTrashed()->where('scope_type', 'order')->where('scope_id', $of)->first();
                $new = $b === null || $b->trashed() || ! $b->enabled;
                if ($b === null) $b = $mk('order', $of, 'total', mt_rand(5_000, 30_000));
                elseif ($new) $b->forceFill(['enabled' => true, 'deleted_at' => null])->save();
                else match (mt_rand(0, 3)) { 0 => $b->update(['enabled' => false]), 1 => $b->delete(), default => $b->update(['limit_micro' => (int) ($b->limit_micro * 0.9)]) };
                $limits[(string) $b->id] = (int) $b->limit_micro;
                $work = array_values(array_unique([...$work, (string) $b->id]));
                if ($new) foreach ($x as $k => $v) if ($v['of'] === $of && $v['s'] !== 'none' && ! in_array((string) $b->id, array_column([...$v['holds'], ...$v['later']], 'budget_id'), true)) $x[$k]['later'][] = ['budget_id' => (string) $b->id, 'period_key' => 'total'];
            } elseif ($op === 'open') {
                $est = mt_rand(1, 4_000);
                $r = AiBudgets::reserve(['company_id' => $co, 'purpose' => 'workforce', 'office_id' => $office, 'order_id' => $of = $orders[mt_rand(0, 2)], 'purses' => [AiBudgets::purse($runs[mt_rand(0, 2)], 'run', 'جولة', 12_000, 0)]], $est);
                // الانتهاءُ يقع داخل الحجز أيضاً
                foreach (AiUsageEvent::query()->where('status', 'expired')->pluck('id') as $k) if ($x[(string) $k]['s'] === 'held') $x[(string) $k]['s'] = 'expired';
                if ($r['ok']) {
                    $n = AiLedger::open(['company_id' => $co, 'estimate_micro' => $est, 'reserved_micro' => $est, 'holds' => $r['holds'], 'work' => ['order_id' => $of]]);
                    $x[(string) $n->id] = ['s' => 'held', 'est' => $est, 'holds' => $r['holds'], 'of' => $of, 'later' => []];
                    foreach (DB::table('ai_budget_periods')->get() as $p) if (isset($limits[$p->budget_id]) && in_array([$p->budget_id, $p->period_key], array_map(fn ($o) => [$o['budget_id'], $o['period_key']], $r['holds']), true)) $this->assertLessThanOrEqual($limits[$p->budget_id], $p->spent_micro + $p->reserved_micro, "قُبل فوق السقف {$seed}: " . implode(' ', $trail));
                } else $this->assertSame([], $r['holds']);
            } elseif ($op === 'ok') {
                AiGovernance::settleOk($e, $h, ['cost' => $c / 1e6, 'tokens' => 7], [], 5);
                if ($live) $x[$id] = ['s' => 'final', 'c' => $c] + $x[$id];
            } elseif ($op === 'tokens' || $op === 'blank' || $op === 'timeout') {
                $op === 'timeout' ? AiGovernance::settleFailed($e, $h, 'timeout', 'read', null, 5) : AiGovernance::settleOk($e, $h, [], [], 5);
                if ($live) $x[$id] = ['s' => 'guess'] + $x[$id];
            } elseif ($op === 'away') {
                AiGovernance::settleFailed($e, $h, 'rate_limited', 'x', 429, 5);
                if ($live) $x[$id] = ['s' => 'away'] + $x[$id];
            } elseif ($op === 'abandon') {
                AiGovernance::abandon($e, $h, 'x');
                if ($live) $x[$id] = ['s' => 'none'] + $x[$id];
            } elseif ($op === 'bill') {
                $did = AiGovernance::billed($e, $c, 9);
                $may = in_array($x[$id]['s'], ['expired', 'guess'], true);
                $this->assertSame($may, $did, $x[$id]['s']);
                if ($may) $x[$id] = ['s' => 'final', 'c' => $c] + $x[$id];
            } elseif ($op === 'dies') {
                $die = true;
                try { AiGovernance::settleOk($e, $h, ['cost' => $c / 1e6], [], 5); } catch (\Error) {}
                $die = false;
            } else {
                AiLedger::expireStale();
                foreach (AiUsageEvent::query()->where('status', 'expired')->pluck('id') as $k) if ($x[(string) $k]['s'] === 'held') $x[(string) $k]['s'] = 'expired';
            }
            $this->same($x, $work, "seed {$seed}: " . implode(' · ', $trail));
        }
        $this->assertGreaterThan(3, count($x));
        self::$adopted += count(array_filter($x, fn ($e) => $e['later'] !== []));
        if ($seed === 30) $this->assertGreaterThan(30, self::$adopted, 'لم يوضع سقفٌ بعد نداء');
    }

    /** @param array<string, array<string, mixed>> $x @param list<string> $work */
    private function same(array $x, array $work, string $why): void
    {
        $must = [];
        foreach ($x as $e) foreach ([...$e['holds'], ...$e['later']] as $h) {
            $k = $h['budget_id'] . '|' . $h['period_key'];
            $must[$k] ??= [0, 0, 0, 0];
            $kept = in_array($h['budget_id'], $work, true);
            [$r, $s, $n, $u] = match ($e['s']) {
                'held' => [$e['est'], 0, 1, 0], 'final' => [0, $e['c'], 1, 0], 'guess' => [0, $e['est'], 1, 1], 'away' => [0, 0, 1, 1], 'none' => [0, 0, 0, 0],
                'expired' => $kept ? [0, $e['est'], 1, 1] : [0, 0, 0, 0],
            };
            $must[$k] = [$must[$k][0] + $r, $must[$k][1] + $s, $must[$k][2] + $n, $must[$k][3] + $u];
        }
        $is = [];
        foreach (DB::table('ai_budget_periods')->get() as $p) $is[$p->budget_id . '|' . $p->period_key] = [(int) $p->reserved_micro, (int) $p->spent_micro, (int) $p->requests, (int) $p->unknown_cost_events];
        foreach ($must as $k => $v) $this->assertSame($v, $is[$k], $why);
        foreach (array_diff_key($is, $must) as $v) $this->assertSame([0, 0, 0, 0], $v, $why);
    }

    /** سُحبت المهمّة ونداؤها في الطريق، ثم أُسندت بسقفٍ أخفض: النداءُ يُحسب مرّةً */
    public function test_خفضُ_السقف_والنداءُ_في_الطريق_لا_يحسبه_مرّتين(): void
    {
        $d = $this->hired();
        $t = Orders::place($this->lead, $d, ['title' => 'ماذا سينفد؟', 'cap' => '1'])['task'];
        $this->replies = [function () use ($t, $d) {
            $this->assertTrue(Orders::take($this->lead->fresh(), (string) $t->id)['ok']);
            $r = Orders::place($this->lead->fresh(), $d->fresh(), ['task' => (string) $t->id, 'cap' => '0.9']);
            $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

            return self::DRAFT;
        }];
        Runner::tick();
        $e = AiUsageEvent::query()->where('order_id', $t->id)->oldest('started_at')->firstOrFail();
        $this->assertNotNull($e->cost_micro);
        $all = (int) AiUsageEvent::query()->where('order_id', $t->id)->sum('cost_micro');
        $p = DB::table('ai_budget_periods')->where('budget_id', AiBudget::query()->where('scope_type', 'order')->sole()->id)->sole();
        $this->assertSame([$all, 0], [(int) $p->spent_micro, (int) $p->reserved_micro], 'نداءات: ' . AiUsageEvent::query()->count());
    }

    /** سقفٌ حُذف من شاشة الميزانيّات ثم وُضع لها سقفٌ جديد: يعود هو نفسُه بما حُسب عليه، ولا يُحسب ما سبق مرّتين */
    public function test_سقفٌ_حُذف_ثم_وُضع_يعود_بدفتره(): void
    {
        $d = $this->hired();
        $t = Orders::place($this->lead, $d, ['title' => 'ماذا سينفد؟', 'cap' => '1'])['task'];
        Runner::tick();
        $b = AiBudget::query()->where('scope_type', 'order')->sole();
        $b->delete();
        $this->assertTrue(Orders::take($this->lead->fresh(), (string) $t->id)['ok']);
        $this->assertTrue(Orders::place($this->lead->fresh(), $d->fresh(), ['task' => (string) $t->id, 'cap' => '2'])['ok']);
        Runner::tick();
        $now = AiBudget::query()->where('scope_type', 'order')->sole();
        $this->assertSame([(string) $b->id, 2_000_000], [(string) $now->id, $now->limit_micro]);
        $all = (int) AiUsageEvent::query()->where('order_id', $t->id)->sum('cost_micro');
        $this->assertGreaterThan(0, $all);
        $s = AiBudgets::status($now);
        $this->assertSame([$all, 0, AiUsageEvent::query()->where('order_id', $t->id)->count()], [$s['spent_micro'], $s['reserved_micro'], $s['requests']]);
    }

    /** بين حجز النداء وفتح صفِّه في الدفتر وُضع السقف: لا يفلت منه النداءُ ولا جوابُه */
    public function test_سقفٌ_وُضع_بين_الحجز_وفتح_الصفّ_يبلغه_النداء(): void
    {
        $t = $this->given($this->hired());
        $b = null;
        AiUsageEvent::creating(function () use (&$b, $t) {
            $b ??= AiBudget::create(['key' => 'late', 'label' => 'x', 'scope_type' => 'order', 'scope_id' => (string) $t->id, 'period' => 'total', 'limit_micro' => 9_000_000, 'enforce' => true, 'enabled' => true]);
        });
        Runner::tick();
        $q = AiUsageEvent::query()->where('order_id', $t->id);
        $this->assertGreaterThan(0, (int) (clone $q)->sum('cost_micro'));
        $s = AiBudgets::status(AiBudget::query()->where('key', 'late')->sole());
        $this->assertSame([(int) (clone $q)->sum('cost_micro'), 0, $q->count()], [$s['spent_micro'], $s['reserved_micro'], $s['requests']]);
    }

    /** وُضع السقفُ والنداءُ الأوّلُ مجهولُ الكلفة، ثم وصلت فاتورتُه أكبرَ من تقديره: السقفُ يعرفها */
    public function test_فاتورةُ_نداءٍ_سبق_السقفَ_تبلغ_السقف(): void
    {
        $d = $this->hired();
        $t = $this->given($d);
        $this->replies = [500];
        Runner::tick();
        // نداءان في الثانية نفسِها: يُعرف الأوّلُ بحاله لا بوقته
        $e = AiUsageEvent::query()->where('order_id', $t->id)->where('cost_source', 'estimated')->sole();
        $this->assertTrue(Orders::take($this->lead->fresh(), (string) $t->id)['ok']);
        $this->assertTrue(Orders::place($this->lead->fresh(), $d->fresh(), ['task' => (string) $t->id, 'cap' => '0.9'])['ok']);
        $this->assertTrue(AiGovernance::billed($e, 850_000, 10));
        $all = (int) AiUsageEvent::query()->where('order_id', $t->id)->sum('cost_micro');
        $p = DB::table('ai_budget_periods')->where('budget_id', AiBudget::query()->where('scope_type', 'order')->sole()->id)->sole();
        $this->assertSame($all, (int) $p->spent_micro + (int) $p->reserved_micro);
    }
}
