<?php

namespace Tests\Feature\Law;

use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\Strategy\AsksOfSections;

/** E-031: حقيقةٌ في يومٍ مضى تُقرأ كما كانت، بمصدرها، والخاصُّ لا يخرج إلى المساعد لأحد */
class FactsAskTest extends AskReadyCase
{
    use AsksOfSections, LawFixture {
        AsksOfSections::seedCore insteadof LawFixture;
    }

    private const MODULES = ['files' => ['v' => 1], 'compliance' => ['v' => 1]];

    private LegalEntity $e;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->e = $this->entity();
        $this->linked($this->e, $this->co);
        $w = $this->person(self::WRITE, null, ['matrix' => self::MODULES]);
        $paper = $this->signed(['name' => 'عقدُ إيجار المرقاب']);
        FactBook::record($w, $this->e, 'registered_address', ['address' => 'المرقاب'], ['from' => '2020-01-01', 'source' => 'files:' . $paper->id]);
        FactBook::record($w, $this->e, 'registered_address', ['address' => 'الشرق'], ['from' => '2024-06-01', 'note' => 'رسالةُ البلدية']);
        FactBook::record($w, $this->e, 'director', ['name' => 'هند الخاصّة'], ['from' => '2020-01-01']);
        FactBook::record($w, $this->co, 'exclusion', ['kind' => 'activity', 'label' => 'لا نبيع بالأجل'], ['from' => '2021-01-01']);
        // المالكُ وصاحبُ الخاصّ كغيرهما هنا
        $this->u = $this->person(self::WRITE, null, ['matrix' => self::MODULES, 'flags' => [AskPolicy::FLAG => 1]]);
    }

    /** @param array<string, mixed> $r @return array<string, string> */
    private static function by(array $r): array
    {
        return array_column($r['rows'], 'said', 'about');
    }

    public function test_حقيقةٌ_بيومٍ_ماضٍ_تُقرأ_كما_كانت_وبمصدرها(): void
    {
        $then = $this->reads('hub_company_facts', $this->u, ['day' => '2024-05-31']);
        $now = $this->reads('hub_company_facts', $this->u);
        $this->assertSame(['المرقاب', 'الشرق'], [self::by($then)['العنوان المسجَّل'], self::by($now)['العنوان المسجَّل']]);
        $row = array_column($then['rows'], null, 'about')['العنوان المسجَّل'];
        $this->assertSame(['2020-01-01', '2024-05-31', 'عقدُ إيجار المرقاب'], [$row['from'], $row['to'], $row['source']]);
        $this->assertSame('رسالةُ البلدية', array_column($now['rows'], null, 'about')['العنوان المسجَّل']['source']);
        $this->assertSame('نشاط: لا نبيع بالأجل', self::by($now)['ما لا نعمله']);
        $this->assertArrayNotHasKey('ما لا نعمله', self::by($this->reads('hub_company_facts', $this->u, ['day' => '2020-06-01'])));
        $this->assertStringContainsString('2024-05-31', $then['note']);
        foreach (['2024-02-30', '2099-01-01', 'أمس'] as $bad) $this->assertFalse(AskTools::run('hub_company_facts', ['day' => $bad], $this->u)['ok'], $bad);
    }

    public function test_الخاصُّ_لا_يُقال_ولو_لمن_يقرؤه(): void
    {
        foreach ([$this->u, $this->owner] as $who) $this->assertStringNotContainsString('هند', self::raw($this->reads('hub_company_facts', $who, ['company' => 'متجرُ الواحة'])));
    }

    public function test_شركةُ_غيره_والمطفأةُ_والحقلُ_المحجوبُ_والجوابُ_المحفوظ(): void
    {
        $far = $this->person(self::READ, [$this->off->id], ['flags' => [AskPolicy::FLAG => 1]]);
        $this->assertFalse($this->offers('hub_company_facts', $far));
        $sister = $this->person(self::READ, [$this->sister->id], ['flags' => [AskPolicy::FLAG => 1]]);
        $this->assertStringNotContainsString('الشرق', self::raw($this->reads('hub_company_facts', $sister)));
        $this->assertFalse($this->offers('hub_company_facts', $this->person(['v' => 1], null, ['flags' => [AskPolicy::FLAG => 1]])), 'بلا قراءة الملفّ القانونيّ');

        $none = $this->person(self::READ, null, ['flags' => [AskPolicy::FLAG => 1], 'field_rules' => ['companies' => ['regNo' => 'hide']]]);
        $r = $this->reads('hub_company_facts', $none, ['day' => '2024-05-31']);
        $this->assertStringNotContainsString('448812', self::raw($r));
        $this->assertStringNotContainsString('عقدُ إيجار', self::raw($r));
        $this->assertStringContainsString('مصدرٌ لا يظهر لحسابه', self::raw($r));

        $old = $this->saved($this->u, $this->says('hub_company_facts', $this->u, 'العنوانُ المسجَّل الشرق.'));
        $this->assertTrue($this->kept($this->u, $old));
        $this->hides($this->u, 'companies', 'regNo');
        $this->assertFalse($this->kept($this->u, $old));
        $this->u->role->update(['field_rules' => []]);
        $this->assertTrue($this->kept($this->u, $old));
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertFalse($this->kept($this->u, $old));
    }
}
