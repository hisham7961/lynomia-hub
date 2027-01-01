<?php

namespace Tests\Feature\AskHub;

use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\Metrics\MirrorFixture;

/** «هل البياناتُ محدَّثة؟»: جوابُ شاشة جودة المصادر، ولكلٍّ شركاتُه ومجالاتُه */
class AskDataQualityToolTest extends AskReadyCase
{
    use MirrorFixture;

    private const TOOL = 'hub_data_quality';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 12:00:00');
        $this->co = $this->alpha;
        foreach ([$this->beta, $this->alpha] as $c) {
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
            $s = $this->source($c, 'KWD');   // المعرّفُ نفسُه في الحسابين
            // ألف وصل حتى التاسعة، وباء توقّف منذ أسبوع
            $this->synced($s, $c->is($this->alpha) ? '2026-12-31 06:00:00' : '2026-12-24 06:00:00');
            $this->booksOn($c, $s, '2026-12-29 06:00:00');
        }
    }

    /** @return array<string, array<string, mixed>> بأسماء المجالات */
    private function parts(User $u, array $args = []): array
    {
        $r = AskTools::run(self::TOOL, $args, $u);
        $this->assertTrue($r['ok'], (string) $r['error']);

        return array_column($r['rows'], null, 'part');
    }

    private function offered(User $u): bool
    {
        return in_array(self::TOOL, array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u)), true);
    }

    public function test_حالُ_كلِّ_مجالٍ_كما_في_الشاشة(): void
    {
        $p = $this->parts($this->asker);
        $this->assertSame(['شركةُ ألِف', 'مكتمل', '2026-12-31 09:00', '2020-01-01', null, 'لم تُقارَن بعد'],
            [$p['أوامر البيع']['company'], $p['أوامر البيع']['state'], $p['أوامر البيع']['complete_through'], $p['أوامر البيع']['first_day'], $p['أوامر البيع']['missing'], $p['أوامر البيع']['match_with_odoo']]);
        $this->assertSame(['توقّف التحديث', '2026-12-29 09:00', 'ما حدث في أودو بعد هذا الوقت لم يصل'], [$p['الدفعات']['state'], $p['الدفعات']['complete_through'], $p['الدفعات']['missing']]);
        $this->assertSame(['غيرُ مفعَّل', null], [$p['المخزون']['state'], $p['المخزون']['complete_through']]);

        $m = AskTools::run(self::TOOL, [], $this->asker)['measured'];
        $this->assertSame(['4', '2'], array_column($m, 'value'));
        $this->actingAs($this->asker)->get($m[0]['source'])->assertOk()->assertSee('توقّف التحديث')->assertSee('2026-12-29 09:00');
    }

    public function test_ما_لا_يطابق_أودو_يُسمّى_ولو_طابق_سواه(): void
    {
        $src = \App\Models\Mirror\OdooCompany::where('company_id', $this->alpha->id)->firstOrFail();
        $check = fn (string $measure, string $status) => \Illuminate\Support\Facades\DB::table('odoo_checks')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'connection_id' => $src->connection_id, 'odoo_company_id' => $src->id,
            'measure' => $measure, 'from_day' => '2026-11-01', 'to_day' => '2026-11-30', 'status' => $status, 'checked_at' => now()]);
        $check('orders', 'agrees');
        $this->assertSame('لا فرقَ حقيقيّ', $this->parts($this->asker)['أوامر البيع']['match_with_odoo']);
        $check('ledger', 'differs');
        $this->assertStringStartsWith('لا يطابق: ', $this->parts($this->asker)['الدفتر والتسويات']['match_with_odoo']);
    }

    public function test_لا_يرى_شركةَ_غيره_ولا_مجالاً_ليس_له(): void
    {
        $this->assertStringNotContainsString('باء', json_encode($this->parts($this->asker), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('2026-12-24', json_encode($this->parts($this->asker), JSON_UNESCAPED_UNICODE));
        $this->assertSame(['شركةُ ألِف'], array_column(AskTools::run(self::TOOL, ['company' => (string) $this->beta->id], $this->asker)['rows'], 'company'), 'اسمٌ خارجَ نطاقه يعيد قائمتَه هو');
        $this->assertSame(['شركةُ باء', '2026-12-24 09:00'], array_values(array_intersect_key($this->parts($this->scopedUser('beta@ask.local', [$this->beta->id]))['أوامر البيع'], ['company' => 1, 'complete_through' => 1])));

        // بلا القيود: لا دفترَ ولا دفعات. وبلا المالية: لا أداة
        $this->assertSame(['أوامر البيع', 'الفواتير', 'الأصناف', 'العملاء'], array_keys($this->parts($this->scopedUser('seller@ask.local', [$this->alpha->id], ['fin', 'projects']))));
        $none = $this->scopedUser('none@ask.local', [$this->alpha->id], ['projects', 'stock']);
        $this->assertFalse($this->offered($none));
        $this->assertFalse(AskTools::run(self::TOOL, [], $none)['ok']);
    }

    public function test_والمالكُ_يرى_الشركتين_معاً(): void
    {
        $r = AskTools::run(self::TOOL, [], $this->owner);
        $this->assertSame(['شركةُ ألِف', 'شركةُ باء'], array_values(array_unique(array_column($r['rows'], 'company'))));
        $this->assertCount(16, $r['rows']);
    }

    public function test_وتختفي_بإطفاء_القدرة(): void
    {
        $this->assertTrue($this->offered($this->asker));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertFalse($this->offered($this->asker));
    }

    public function test_وجوابُها_المحفوظ_يسقط_بسقوط_حقٍّ_بُني_عليه(): void
    {
        $said = ['kind' => 'answer', 'answer' => 'آخرُ ما وصل من أوامر البيع 2026-12-31 09:00، والدفعاتُ متوقّفةٌ منذ 2026-12-29 [#1].', 'sources' => [1]];
        $ask = fn (User $u) => AskPipeline::ask('متى آخرُ مزامنة؟', $u, new ScriptedGenerator([['kind' => 'tool', 'tool' => self::TOOL, 'args' => []], $said, $said]));
        $r = $ask($this->asker);
        $this->assertSame([true, $said['answer']], [$r['ok'], $r['answer']], (string) $r['message']);
        $t = AskMemory::record($this->asker, null, 'متى آخرُ مزامنة؟', $r);
        $hidden = fn () => AskMemory::turns($this->asker->fresh(), $t)[0]['hidden'];
        $this->assertFalse($hidden());

        $role = $this->asker->role;
        $was = $role->matrix;
        $role->forceFill(['matrix' => ['entries' => ['v' => 0]] + $was])->save();
        $this->assertTrue($hidden(), 'الدفعاتُ لم تعد له');
        $role->forceFill(['matrix' => $was])->save();
        $this->assertFalse($hidden());
        $this->asker->forceFill(['companies' => [$this->beta->id]])->save();
        $this->assertTrue($hidden(), 'الشركةُ لم تعد له');

        // وصاحبُ شركتين أُوقف استيرادُ إحداهما: جوابٌ ذكرها لا يبقى
        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $t = AskMemory::record($both, null, 'متى آخرُ مزامنة؟', $ask($both));
        $this->assertFalse(AskMemory::turns($both, $t)[0]['hidden']);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->beta->id, false, 'إيقاف');
        $this->assertTrue(AskMemory::turns($both, $t)[0]['hidden']);
    }
}
