<?php

namespace Tests\Feature\AiHub;

use App\Models\AiProfileModel;
use App\Support\Ai\Benchmark\Advice;
use App\Support\Ai\Benchmark\Score;
use App\Support\Ai\Benchmark\Tally;
use App\Support\Ai\Routing\AiProfiles;
use PHPUnit\Framework\Attributes\DataProvider;

/** اقتراحُ القياس (C-054): ما تجاوز الصدفةَ وحدَه، ولا يغيّر الترتيبَ قبل قبولِ المالكِ ما رآه */
class BenchmarkAdviceTest extends BenchmarkCase
{
    /** @return array<string, array{0: array{0: int, 1: int, 2: int}, 1: array{0: int, 1: int, 2: int}, 2: bool}> */
    public static function results(): array
    {
        // [صحّ، سُئل، كلفةُ السؤال] للأوّلِ الآن، ثم للآخر
        return [
            'أصاب أكثرَ بوضوح' => [[20, 40, 1000], [38, 40, 1000], true],
            'أصاب أكثرَ بما قد يكون صدفة' => [[34, 40, 1000], [37, 40, 1000], false],
            'مثلُه وأقلُّ كلفةً بخُمس' => [[36, 40, 1000], [36, 40, 800], true],
            'مثلُه وأقلُّ كلفةً بخمسةٍ من مئة' => [[36, 40, 1000], [36, 40, 950], false],
            'أرخصُ وأقلُّ صواباً' => [[36, 40, 1000], [34, 40, 100], false],
            'أغلى ومثلُه' => [[36, 40, 1000], [36, 40, 3000], false],
            'أصوبُ بوضوحٍ وأغلى' => [[15, 40, 1000], [39, 40, 5000], true],
            'أسئلةٌ لا تكفي للحكم' => [[5, 40, 1000], [29, 29, 100], false],
            'ثلاثون تكفي' => [[5, 40, 1000], [30, 30, 100], true],
        ];
    }

    #[DataProvider('results')]
    public function test_متى_يُقترح_نموذجٌ_مكانَ_الأوّل(array $first, array $second, bool $suggested): void
    {
        $advice = Advice::of($this->finished([$this->first->id => $first, $this->second->id => $second]));

        $this->assertSame($suggested, $advice['better']?->is($this->second) ?? false, (string) $advice['keeps']);
        $this->assertSame($suggested, $advice['digest'] !== null);
        $this->assertSame($suggested, $advice['why'] !== []);
        $this->assertSame(! $suggested, $advice['keeps'] !== null);
        $this->assertSame(['fake-chat', 'second-chat'], $this->chain(), 'العرضُ لا يغيّر الترتيب');
    }

    public function test_يُقارَنان_على_ما_أجابا_عنه_معاً(): void
    {
        // الأوّلُ أصاب في الثلاثين الأولى كلِّها وأخطأ بعدها، والثاني لم يُسأل عمّا بعدها
        $run = $this->finished([$this->first->id => [30, 40, 1000], $this->second->id => [30, 30, 1000]]);

        $this->assertNull(Advice::of($run)['better']);
        $t = Tally::of($run->cases()->with('model')->get());
        $this->assertSame([75.0, 100.0], [$t[$this->first->id]['right']['share'], $t[$this->second->id]['right']['share']]);
        $this->assertSame([$this->second->id, $this->first->id], array_keys($t));
    }

    public function test_بأيِّ_شيءٍ_يُقال_إنّه_أولى(): void
    {
        $why = implode(' ', Advice::of($this->finished([$this->first->id => [20, 40, 2000], $this->second->id => [38, 40, 500]]))['why']);
        $this->assertStringContainsString('من 40 سؤالاً أجابا عنها معاً أصاب في 38، والأول الآن في 20', $why);
        $this->assertStringContainsString('0.50 دولار', $why);
        $this->assertStringContainsString('2.00 دولار', $why);
    }

    public function test_لماذا_لا_اقتراح(): void
    {
        $good = [$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]];
        $keeps = fn ($run) => (string) Advice::of($run)['keeps'];

        $this->assertStringContainsString('لم يُقَس معه نموذج آخر', $keeps($this->finished([$this->first->id => [20, 40, 1000]])));
        $this->assertStringContainsString('لم يُقَس في هذه الجولة', $keeps($this->finished([$this->second->id => [38, 40, 1000]])));
        $this->assertStringContainsString('30 سؤالاً مشتركاً', $keeps($this->finished([$this->first->id => [5, 40, 1000], $this->second->id => [20, 20, 1000]])));

        $changed = $this->finished($good);
        $changed->forceFill(['questions_version' => 'قديمة'])->save();
        $this->assertStringContainsString('تغيّرت أسئلة القياس', $keeps($changed));

        $old = $this->finished($good);
        $old->forceFill(['created_at' => now()->subDays(Advice::MOST_DAYS + 1)])->save();
        $this->assertStringContainsString('ستة أشهر', $keeps($old));

        // ما وراء الاسمِ تبدّل بعد القياس: نتيجتُه ليست نتيجتَه
        $run = $this->finished($good);
        $this->second->forceFill(['upstream_model' => 'other/one'])->save();
        $this->assertNull(Advice::of($run)['better']);

        AiProfileModel::query()->where('profile_id', $this->profile()->id)->update(['enabled' => false]);
        $this->assertStringContainsString('لا نموذج صالحاً', $keeps($this->finished($good)));
    }

    public function test_أفضلُ_ليس_في_السلسلةِ_يُذكر_ولا_يُقترح(): void
    {
        $out = $this->model('outside', 'من خارجها', false);
        $advice = Advice::of($this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [20, 40, 1000], $out->id => [39, 40, 1000]]));

        $this->assertSame([null, null, 'من خارجها'], [$advice['better'], $advice['digest'], $advice['beside']]);
    }

    public function test_الأصوبُ_من_اثنين_أولى(): void
    {
        $third = $this->model('third-chat', 'النموذج الثالث');
        $advice = Advice::of($this->finished([$this->first->id => [10, 40, 1000], $this->second->id => [30, 40, 100], $third->id => [39, 40, 900]]));

        $this->assertTrue($advice['better']->is($third));
    }

    public function test_القبولُ_يقدّم_النموذجَ_ويُبقي_غيرَه_ولا_يقع_مرّتين(): void
    {
        $third = $this->model('third-chat', 'النموذج الثالث');
        AiProfiles::setLinkEnabled(AiProfileModel::query()->where('model_id', $third->id)->firstOrFail(), false);
        $run = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $digest = (string) Advice::of($run)['digest'];

        $this->actingAs($this->owner);
        $this->assertNull(Advice::accept($run, $digest));
        $this->assertSame(['second-chat', 'fake-chat', 'third-chat'], $this->chain());
        $this->assertDatabaseHas('audits', ['action' => Advice::ACCEPTED]);

        $this->assertNotNull(Advice::accept($run, $digest));
        $this->assertSame(['second-chat', 'fake-chat', 'third-chat'], $this->chain());
    }

    public function test_لا_يُقبل_غيرُ_ما_عُرض(): void
    {
        $run = $this->finished([$this->first->id => [20, 40, 1000], $this->second->id => [38, 40, 1000]]);
        $digest = (string) Advice::of($run)['digest'];
        $this->actingAs($this->owner);

        $this->assertNotNull(Advice::accept($run, ''));
        $this->assertNotNull(Advice::accept($run, str_repeat('0', 64)));

        // السلسلةُ تغيّرت بعد أن رآها: أُضيف إليها نموذج
        $this->model('third-chat', 'النموذج الثالث');
        $this->assertNotNull(Advice::accept($run, $digest));
        $this->assertSame(['fake-chat', 'second-chat', 'third-chat'], $this->chain());

        // وتغيّرت النتيجةُ بعد أن رآها
        $digest = (string) Advice::of($run)['digest'];
        $run->cases()->where('model_id', $this->second->id)->where('position', '>=', 78)->reorder()->update(['passed' => true, 'cost_micro' => 1]);
        $this->assertNotNull(Advice::accept($run, $digest));
        $this->assertSame(['fake-chat', 'second-chat', 'third-chat'], $this->chain());
    }

    public function test_النسبةُ_ومعها_كم_تكون_صدفة(): void
    {
        $this->assertSame(['of' => 0, 'passed' => 0, 'share' => null, 'margin' => null], Score::share(0, 0));
        // Wilson: 20 من 40 بين 35.2 و64.8
        $this->assertSame([50.0, 14.8], [Score::share(40, 20)['share'], Score::share(40, 20)['margin']]);
        $this->assertGreaterThan(0, Score::share(40, 40)['margin']);
        $this->assertGreaterThan(Score::share(40, 20)['margin'], Score::share(10, 5)['margin']);
    }
}
