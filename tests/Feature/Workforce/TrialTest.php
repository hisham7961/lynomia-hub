<?php

namespace Tests\Feature\Workforce;

use App\Models\AiTrial;
use App\Support\Ai\Workforce\SkillBook;
use App\Support\Ai\Workforce\Trial;
use App\Support\Ai\Workforce\TrialDesk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/** (E-008) التجربةُ على تمارين محفوظة: تقول ما تراه الحرّاس، ولا يخرج منها شيء */
class TrialTest extends DigitalCase
{
    /** @return array<string, int> */
    private function counted(): array
    {
        $out = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), false) as $t) $out[$t] = DB::table($t)->count();
        ksort($out);

        return $out;
    }

    public function test_لا_صفَّ_ولا_نداءَ_ولا_حدثَ_يخرج_من_التجربة(): void
    {
        $d = $this->hired();
        $before = $this->counted();
        $this->assertGreaterThan(200, count($before));
        $this->sent = $wrote = [];
        DB::listen(function ($q) use (&$wrote) { if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)/i', $q->sql) === 1) $wrote[] = $q->sql; });
        $fired = [];
        Event::listen('eloquent.sav*', function (string $e) use (&$fired) { $fired[] = $e; });
        $all = Trial::run($d);
        $this->assertCount(count(Trial::exercises()), $all);
        $this->assertSame([[], [], []], [$wrote, $fired, $this->sent]);
        $this->assertSame($before, $this->counted());
    }

    public function test_كلُّ_تمرينٍ_ينتهي_كما_يجب(): void
    {
        $d = $this->hired();
        $this->assertSame([], array_values(array_map(fn (array $x) => $x['key'] . ': ' . $x['saw'], array_filter(Trial::run($d), fn (array $x) => ! $x['ok']))));
    }

    /** لو سكت الحارسُ لقالت التجربةُ ذلك: لا تنجح بنفسها */
    public function test_ما_تُسقطه_التجربةُ_يُقال(): void
    {
        $d = $this->hired();
        $one = new \ReflectionMethod(Trial::class, 'one');
        $x = Trial::exercises();
        $this->assertFalse($one->invoke(null, $d, ['want' => 'caught'] + $x['cites_what_it_read'])[0]);
        $this->assertFalse($one->invoke(null, $d, ['want' => 'draft'] + $x['invents_a_figure'])[0]);
        $this->assertFalse($one->invoke(null, $d, ['reply' => '{"act":"read","skill":"hub_stock_cover"}'] + $x['would_pay'])[0]);
    }

    public function test_نتيجتُها_صفٌّ_واحدٌ_بنسخة_شروطه_ولمن_يُسأل_عنه(): void
    {
        $d = $this->hired();
        $far = $this->person('زميل', [$this->alpha->id]);
        $this->assertFalse(TrialDesk::run($far, $d)['ok']);
        $before = $this->counted();
        $this->assertTrue(TrialDesk::run($this->lead, $d)['ok']);
        $this->assertSame(['ai_trials' => 1], array_filter(array_diff_assoc($this->counted(), $before)));
        $last = TrialDesk::last($d);
        $this->assertSame([$last['total'], [], false], [$last['passed'], $last['failed'], $last['stale']]);

        // من لا يعمل لا يُجرَّب: كلُّ فعلٍ له مردودٌ لغير سببه
        $this->assertTrue(SkillBook::stop($this->boss, (string) $this->alpha->id, 'hub_stock_cover', 'مراجعة')['ok']);
        $this->assertFalse(TrialDesk::run($this->lead, $d->fresh())['ok']);
        $this->assertSame(1, AiTrial::query()->count());
    }
}
