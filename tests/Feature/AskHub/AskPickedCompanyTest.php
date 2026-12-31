<?php

namespace Tests\Feature\AskHub;

use App\Models\Company;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use Tests\TestCase;

/** من اختار شركةً من مبدّل الويب وسأل «اسأل Hub» يقرأ عنها وحدَها، لا عددَ شركتيه تحت اسمها */
class AskPickedCompanyTest extends TestCase
{
    private Company $alpha;

    private Company $beta;

    private User $both;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        [$this->alpha, $this->beta] = [Company::create(['name_ar' => 'ألفا']), Company::create(['name_ar' => 'بيتا'])];
        foreach ([$this->alpha, $this->beta, $this->beta] as $i => $c) Project::create(['name' => 'مشروع ' . $i, 'company_id' => $c->id]);
        $role = Role::create(['name' => 'سائل', 'scope' => 'all', 'flags' => [AskPolicy::FLAG => 1],
            'matrix' => collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1]])->all()]);
        $this->both = User::create(['name' => 'سائل', 'email' => 'picked@ask.local', 'password' => 'Secret!2026x', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->alpha->id, $this->beta->id]]);
    }

    private function pick(string $company, ?User $u = null): void
    {
        $this->actingAs($u ?? $this->both);
        session(['hub.company' => $company]);
    }

    private function run_(string $tool, string $module, array $filters = []): array
    {
        $r = AskTools::run($tool, ['module' => $module, 'filters' => $filters], auth()->user());
        $this->assertTrue($r['ok'], (string) $r['error']);

        return $r;
    }

    private function count_(string $module, array $filters = []): int
    {
        return (int) $this->run_('hub_count', $module, $filters)['count'];
    }

    /** كما يقرؤه النموذج */
    private function told(array $result): string
    {
        $c = AskContext::open();
        $c->addResult($result);

        return $c->render();
    }

    public function test_العدُّ_والقائمةُ_عن_المختارة_وحدَها_ويُقال_ذلك(): void
    {
        foreach ([$this->both, $this->owner] as $u) {
            $this->pick('', $u);
            $this->assertSame(3, $this->count_('projects'));
            $this->assertStringNotContainsString('المختارة', $this->told($this->run_('hub_count', 'projects')));

            $this->pick((string) $this->alpha->id, $u);
            $this->assertSame(1, $this->count_('projects'));
            $list = $this->run_('hub_list', 'projects');
            $this->assertSame(['مشروع 0'], array_column($list['rows'], 'name'));
            foreach ([$list, $this->run_('hub_count', 'projects')] as $r) $this->assertStringContainsString('ولشركة «ألفا» المختارة وحدَها', $this->told($r));
        }
    }

    /** سؤالٌ يسمّي شركةً أخرى جوابُه عنها، لا «صفر» */
    public function test_من_سمّى_شركةً_تُقرأ_هي(): void
    {
        $this->pick((string) $this->alpha->id);
        $by = [['field' => 'companyId', 'op' => 'eq', 'value' => (string) $this->beta->id]];
        $this->assertSame(2, $this->count_('projects', $by));
        $this->assertCount(2, $this->run_('hub_list', 'projects', $by)['rows']);
        $this->assertStringNotContainsString('المختارة', $this->told($this->run_('hub_count', 'projects', $by)));
    }

    /** ووحدةٌ لا شركةَ لصفوفها، أو هي الشركاتُ نفسُها، تُقرأ كما كانت */
    public function test_ما_ليس_لشركةٍ_لا_يُضيَّق(): void
    {
        $read = fn () => array_map(fn (string $m) => $this->count_($m), ['companies', 'users', 'incidents']);
        $this->pick('');
        $all = $read();
        $this->pick((string) $this->alpha->id);
        $this->assertSame($all, $read());
        $this->assertGreaterThan(1, $all[0]);
        $this->assertGreaterThan(0, $all[1]);
        $this->assertStringNotContainsString('المختارة', $this->told($this->run_('hub_count', 'companies')));
    }

    /** شركةٌ خرجت من نطاقه لا تبقى مختارة، والمختارةُ لا تسحب حقّاً: سجلُّ الأخرى يُقرأ بمعرّفه ويبقى جوابُه المحفوظ */
    public function test_تضييقُ_عرضٍ_لا_حقّ(): void
    {
        $this->pick((string) Company::create(['name_ar' => 'جاما'])->id);
        $this->assertSame(3, $this->count_('projects'));

        $this->pick((string) $this->alpha->id);
        $other = (string) Project::query()->where('company_id', $this->beta->id)->orderBy('id')->value('id');
        $this->assertTrue(AskTools::stillVisible($this->both, 'projects', [$other]));
        $this->assertTrue(AskTools::run('hub_record', ['module' => 'projects', 'id' => $other], $this->both)['ok']);
    }
}
