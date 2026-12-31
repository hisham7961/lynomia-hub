<?php

namespace Tests\Feature\AskHub;

use App\Models\AskTurn;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\SalesComparison;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;

/** **«ليش انخفضت المبيعات؟»** — على حسابٍ وهميٍّ بشكلِ `SalesAnswer::toArray()`؛ والشركاتُ من `MirrorScope` الحقيقيّ، بحسابين لهما المعرّفُ نفسُه */
class AskSalesChangeToolTest extends AskReadyCase
{
    private object $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 00:30:00');   // بعد `complete_through` أدناه بنصف ساعة: مصدرٌ حديثٌ لا يُضاف إلى جوابه عمرُه
        foreach ([$this->alpha, $this->beta] as $c) {
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => $c->name_ar, 'company_id' => $c->id]);
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
        }
        $this->app->instance(SalesComparison::class, $this->sales = new class implements SalesComparison {
            /** @var list<array> */
            public array $asked = [];

            public array $over = [];

            public function compare(User $u, array $q): array
            {
                $this->asked[] = $q;
                $row = fn (string $l, string $now, string $was, string $d, string $s) => ['key' => $l, 'kind' => 'group', 'label' => $l, 'count' => 1,
                    'present_in' => 'both', 'current' => $now, 'previous' => $was, 'delta' => $d, 'share' => $s];

                return $this->over + ['state' => 'ok', 'reason' => null, 'metric' => $q['metric'], 'label' => 'أوامرُ البيع المؤكَّدة',
                    'definition' => 'إجماليُّ الأوامر المؤكَّدة قبل الضريبة', 'company_id' => $q['companyId'], 'currency' => 'KWD', 'decimals' => 3,
                    'period' => ['from' => $q['from'], 'to' => $q['to'], 'days' => 30], 'comparison' => ['mode' => $q['comparison'], 'from' => '2026-10-31', 'to' => '2026-11-29', 'days' => 30],
                    'current' => '8000.000', 'previous' => '10000.000', 'delta' => '-2000.000', 'pct' => '-20.00', 'pct_reason' => null, 'direction' => 'down', 'by' => $q['by'],
                    'groups' => $q['by'] === 'product'
                        ? [$row('قهوة مختصّة', '3000.000', '4700.000', '-1700.000', '85.0'), $row('غير ذلك (7)', '5000.000', '5300.000', '-300.000', '15.0')]
                        : [$row('المتجر الإلكتروني', '2000.000', '3900.000', '-1900.000', '95.0')],
                    'groups_reason' => null, 'complete_through' => '2026-12-29T23:59:00+03:00', 'partial_day' => false, 'notes' => ['يومٌ واحدٌ أقصر.'],
                    'source_link' => 'https://hub.test/company-sales'];
            }
        });
    }

    private function names(User $u): array
    {
        return array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u));
    }

    public function test_تُعلَن_لمن_يقرأ_أرقامَ_المصدرِ_وحدَه(): void
    {
        $this->assertContains('hub_sales_change', $this->names($this->asker));

        $noFin = $this->scopedUser('nofin@ask.local', [$this->alpha->id], ['projects']);
        $this->assertNotContains('hub_sales_change', $this->names($noFin));

        // حقلُ الإجماليّ محجوب
        $masked = $this->scopedUser('masked@ask.local', [$this->alpha->id]);
        $masked->role->forceFill(['field_rules' => ['fin' => ['total' => 'hide']]])->save();
        $masked = $masked->fresh();
        $this->assertNotContains('hub_sales_change', $this->names($masked));
        $this->assertFalse(AskTools::run('hub_sales_change', [], $masked)['ok']);

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertNotContains('hub_sales_change', $this->names($this->asker));
        $this->assertSame([], $this->sales->asked);

        // وبلا ربطٍ لا أداة
        $this->app->offsetUnset(SalesComparison::class);
        $this->assertNotContains('hub_sales_change', $this->names($this->owner));
    }

    public function test_تعيد_التغيّرَ_ومساهمتَه_وحداثتَه_وتعريفَه_وتفصل_المُثبَتَ_عن_الفرضيّة(): void
    {
        $this->travelTo('2026-12-30 09:00:00');
        $r = AskTools::run('hub_sales_change', [], $this->asker);

        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['product', '2026-11-30', '2026-12-29'], ['channel', '2026-11-30', '2026-12-29']],
            array_map(fn ($q) => [$q['by'], $q['from'], $q['to']], $this->sales->asked));
        $this->assertSame([(string) $this->alpha->id], array_values(array_unique(array_column($this->sales->asked, 'companyId'))));

        $this->assertSame(['8000.000', '10000.000', '-2000.000', '-20.00'], array_column($r['measured'], 'value'));
        $delta = $r['measured'][2];
        $this->assertSame(['currency', 'KWD', 'https://hub.test/company-sales', '2026-12-29T23:59:00+03:00'], [$delta['unit'], $delta['currency'], $delta['source'], $delta['as_of']]);
        $this->assertSame(['2026-10-31', '2026-11-29'], [$r['measured'][1]['period']['from'], $r['measured'][1]['period']['to']]);
        $this->assertSame([['المنتج', 'قهوة مختصّة', '85.0'], ['المنتج', 'غير ذلك (7)', '15.0'], ['القناة', 'المتجر الإلكتروني', '95.0']],
            array_map(fn ($x) => [$x['dimension'], $x['label'], $x['share_of_change_percent']], $r['rows']));
        foreach (['إجماليُّ الأوامر المؤكَّدة', 'فرضيّاتٌ لم تُثبَت', 'لم يُحدَّد نوعُ الرقم', 'يومٌ واحدٌ أقصر'] as $x) $this->assertStringContainsString($x, $r['note']);
    }

    public function test_السؤالُ_من_طرفِه_إلى_طرفِه_ورقمٌ_مخترَعٌ_يُمسَك(): void
    {
        $good = 'انخفضت أوامرُ البيع المؤكَّدة 2,000 د.ك (20%) إلى 8,000 د.ك. حمل التغيّرَ «قهوة مختصّة» بـ1,700 د.ك أي 85% منه [#1].';
        $r = AskPipeline::ask('ليش انخفضت المبيعات؟', $this->asker, $gen = $this->script($good));
        $this->assertStringContainsString('فرضيّاتٌ لم تُثبَت', $gen->everythingSeen(), 'ملاحظةُ الأداةِ وصلت النموذجَ مقصوصة');
        $this->assertSame([true, $good, false], [$r['ok'], $r['answer'], $r['partial']]);

        $r = AskPipeline::ask('ليش انخفضت المبيعات؟', $this->asker, $this->script($good . "\nوخسرنا 14 عميلاً لصالح منافس."));
        $this->assertStringContainsString('1,700', (string) $r['answer']);
        $this->assertStringNotContainsString('14', (string) $r['answer']);
    }

    public function test_شركتان_فتُسأل_أيُّهما_وشركةُ_غيرِه_لا_تُقرأ(): void
    {
        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $r = AskTools::run('hub_sales_change', [], $both);
        $this->assertSame([true, [], 2], [$r['ok'], $r['measured'], count($r['rows'])]);
        $this->assertSame([], $this->sales->asked);

        $this->assertNotSame([], AskTools::run('hub_sales_change', ['company' => (string) $this->beta->name_ar], $both)['measured']);
        $this->assertSame((string) $this->beta->id, $this->sales->asked[0]['companyId']);

        $this->sales->asked = [];
        $r = AskTools::run('hub_sales_change', ['company' => (string) $this->beta->name_ar], $this->asker);
        $this->assertSame([], $r['measured']);
        $this->assertStringNotContainsString((string) $this->beta->name_ar, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->sales->asked);
    }

    public function test_المجهولُ_يُقال_مجهولاً_وما_عُلم_منه_يبقى(): void
    {
        $this->sales->over = ['state' => 'never_synced', 'reason' => 'لم يكتمل أوّلُ استيراد', 'current' => null, 'previous' => null, 'delta' => null, 'pct' => null, 'groups' => []];
        $r = AskTools::run('hub_sales_change', [], $this->asker);
        $this->assertSame([false, 'لم يكتمل أوّلُ استيراد', []], [$r['ok'], $r['error'], $r['measured']]);

        $this->sales->over = ['state' => 'before_coverage', 'reason' => 'الفترةُ تبدأ قبل أوّلِ يومٍ مستورد', 'previous' => null, 'delta' => null, 'pct' => null, 'groups' => []];
        $r = AskTools::run('hub_sales_change', [], $this->asker);
        $this->assertSame(['8000.000'], array_column($r['measured'], 'value'));
        $this->assertStringContainsString('فلا تقل ارتفع ولا انخفض', $r['note']);
    }

    public function test_الوسائطُ_تُفحَص_والفاتورةُ_بلا_قناة(): void
    {
        foreach ([['from' => '2026-12-01'], ['from' => '2026-02-30', 'to' => '2026-03-01'], ['from' => '2026-12-05', 'to' => '2026-12-01'],
            ['from' => '2026-12-01', 'to' => '2999-01-01'], ['period' => 'last_month', 'from' => '2026-12-01', 'to' => '2026-12-02'], ['metric' => 'revenue'], ['by' => 'country']] as $args) {
            $this->assertFalse(AskTools::run('hub_sales_change', $args, $this->asker)['ok'], json_encode($args));
        }
        $this->assertSame([], $this->sales->asked);
        AskTools::run('hub_sales_change', ['metric' => 'sales.invoiced', 'comparison' => 'last_year'], $this->asker);
        $this->assertSame([['product', 'last_year']], array_map(fn ($q) => [$q['by'], $q['comparison']], $this->sales->asked));
    }

    /** فترةٌ ترفضها الشاشةُ تُرفض هنا ومعها اسمُ الشركة؛ و«آخر ٧ أيام» تبقى أيّاماً ولو بدأت أوّلَ الشهر */
    public function test_فترةٌ_لا_تفتحها_الشاشةُ_تُرفَض_وآخرُ_الأيّامِ_أيّامٌ_لا_شهر(): void
    {
        foreach ([[], ['company' => (string) $this->alpha->name_ar]] as $x) $this->assertFalse(AskTools::run('hub_sales_change', $x + ['from' => '2020-01-01', 'to' => '2026-05-31'], $this->asker)['ok']);
        $this->assertSame([], $this->sales->asked);
        $this->travelTo('2026-06-08 10:00:00');
        AskTools::run('hub_sales_change', ['period' => 'last_7_days', 'by' => 'product'], $this->asker);
        AskTools::run('hub_sales_change', ['period' => 'last_month', 'by' => 'product'], $this->asker);
        $this->assertSame([['2026-06-01', '2026-06-07', 'days'], ['2026-05-01', '2026-05-31', null]], array_map(fn ($q) => [$q['from'], $q['to'], $q['span']], $this->sales->asked));
    }

    public function test_الجوابُ_المحفوظُ_يُحجَب_متى_أُغلقت_الشركةُ_أو_سُحبت(): void
    {
        $r = AskPipeline::ask('ليش انخفضت المبيعات؟', $this->asker, $this->script('انخفضت 2,000 د.ك [#1].'));
        $t = AskMemory::record($this->asker, null, 'ليش انخفضت المبيعات؟', $r);
        $turn = AskTurn::query()->where('thread_id', $t->id)->sole();
        $this->assertTrue(AskMemory::answerVisible($this->asker, $turn));

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertFalse(AskMemory::answerVisible($this->asker->fresh(), $turn));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, true, 'تشغيل');
        $this->assertTrue(AskMemory::answerVisible($this->asker->fresh(), $turn));
        $this->asker->forceFill(['companies' => [$this->beta->id]])->save();
        $this->assertFalse(AskMemory::answerVisible($this->asker->fresh(), $turn));
    }

    private function script(string $answer): ScriptedGenerator
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_sales_change', 'args' => []], $said, $said]);
    }
}
