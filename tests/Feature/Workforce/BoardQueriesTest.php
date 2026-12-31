<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\User;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** القسمُ يُفتح بعددِ استعلاماتٍ لا يتبع عددَ الموظفين الرقميين. وما يُقرأ دفعةً هو ما يُقرأ واحداً واحداً */
class BoardQueriesTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    /** فريقٌ فيه كلُّ حال: عاملٌ، ومن عليه عملٌ، وموقوفٌ، ومن تنتظر شروطُه، ومن انتهى عملُه */
    private function team(int $of, string $name): void
    {
        foreach (range(1, $of) as $i) {
            $d = $this->hired(['name' => "{$name} {$i}"]);
            match ($i % 5) {
                1 => $this->given($d, "عمل {$name} {$i}"),
                2 => HoldBook::place($this->boss, 'deployment', 'مراجعة', null, $d),
                3 => $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['name' => $d->name, 'run_cap' => '2']))['ok']),
                4 => $this->assertTrue(Staff::retire($this->boss, $d, 'انتهى')['ok']),
                default => null,
            };
        }
    }

    private function queries(User $u, string $url): int
    {
        $n = 0;
        $on = true;
        DB::listen(function () use (&$n, &$on) {
            if ($on) $n++;
        });
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->tokens[$u->id] ??= $this->mobileLogin($u)['access_token']));
        $n = 0;
        $this->getJson($url)->assertOk();
        $on = false;

        return $n;
    }

    /** @var array<string, string> */
    private array $tokens = [];

    public function test_the_section_opens_with_the_same_queries_for_a_team_five_times_as_large(): void
    {
        $this->team(5, 'أول');
        foreach ([$this->boss, $this->lead, $this->owner] as $u) $this->queries($u, '/api/mobile/v1/ops/workforce');
        $small = array_map(fn (User $u) => $this->queries($u, '/api/mobile/v1/ops/workforce'), [$this->boss, $this->lead, $this->owner]);
        $this->team(20, 'ثانٍ');
        $big = array_map(fn (User $u) => $this->queries($u, '/api/mobile/v1/ops/workforce'), [$this->boss, $this->lead, $this->owner]);
        foreach ($small as $i => $n) $this->assertLessThanOrEqual($n + 5, $big[$i], "القارئ {$i}: {$n} ثم {$big[$i]}");
    }

    public function test_read_together_is_read_one_by_one(): void
    {
        $this->team(5, 'أول');
        $other = $this->person('مسؤول ثانٍ', [$this->alpha->id]);
        $this->hired(['name' => 'لمسؤول ثانٍ', 'responsible' => (string) $other->id]);
        $this->setRole($other, ['matrix' => ['tasks' => ['v' => 1, 'a' => 1, 'e' => 1]]]);
        $all = AiDeployment::query()->with(['version.responsible', 'responsible', 'company'])->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(6, $all);
        foreach ([$this->boss, $this->lead, $this->owner, $other] as $u) {
            $u = User::findOrFail($u->id);
            $this->assertSame($all->map(fn (AiDeployment $d) => Board::card($u, $d->fresh(['version.responsible', 'responsible', 'company'])))->all(), Board::cards($u, $all), (string) $u->name);
        }
        foreach ([Acts::DRAFT, Acts::READ, Acts::PROPOSE, Acts::OWN_ROUND, 'send_message'] as $act) {
            $together = Judge::many([...$all->pluck('id')->all(), 'لا وجودَ له'], $act, 'hub_stock_cover');
            foreach ($together as $id => $v) $this->assertEquals(Judge::of((string) $id, $act, 'hub_stock_cover'), $v, $act);
        }
        // وفيها كلُّ جواب: يعمل، وموقوف، وانتهى، ومسؤولٌ لم يعد يرى ما يقرؤه
        $codes = array_map(fn ($v) => $v->code, Judge::many($all->pluck('id')->all(), Acts::DRAFT));
        $this->assertEqualsCanonicalizing([null, 'held', null, 'not_employed', null, 'person'], array_values($codes));
        $this->assertSame('not_employed', Judge::of('لا وجودَ له', Acts::DRAFT)->code);
        HoldBook::place($this->owner, 'everything', 'الكل');
        $this->assertSame(['held'], array_values(array_unique(array_map(fn ($v) => $v->code, Judge::many($all->pluck('id')->all(), Acts::DRAFT)))));
        $this->assertSame(['everything'], array_values(array_unique(array_column(array_column(Board::cards($this->boss->fresh(), $all), 'hold'), 'scope'))));
    }
}
