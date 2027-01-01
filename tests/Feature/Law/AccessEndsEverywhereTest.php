<?php

namespace Tests\Feature\Law;

use App\Models\AskTurn;
use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Law\EntityScope;
use App\Support\Law\GrantDesk;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Legal/AccessEndsEverywhereTest.php
 *
 * ما انتهى من وصولٍ ينتهي من كلِّ بابٍ في اللحظة نفسِها: الصفحة، والجوال، والملفّ، والتصدير، والأداة، وجوابٌ حُفظ قبل ذلك (D-025)
 */
class AccessEndsEverywhereTest extends AskReadyCase
{
    use FilingFixture {
        ready as drafted;
    }

    private const NAME = 'شركة الواحة للتجارة ذ.م.م';

    private const LETTER = 'كتابٌ عن الترخيص';

    private LegalLetter $letter;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
        $this->letter = LegalLetter::create(['title' => self::LETTER, 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'وزارة التجارة', 'handed_on' => '2027-03-01', 'ref_no' => '9']);
        $this->file = (string) $this->paper('letters', (string) $this->letter->id)->id;
    }

    protected function ready(): void
    {
        parent::ready();
    }

    protected function seedCore(): void
    {
        if (! isset($this->owner)) parent::seedCore();
    }

    /** @param array<string, int> $companies @param list<string>|null $only */
    private function reader(array $companies = self::READ, ?array $only = null): User
    {
        $all = ['v' => 1, 'e' => 1, 'export' => 1, 'attach' => 1];

        return $this->person($companies, $only, ['matrix' => ['letters' => $all, 'compliance' => ['v' => 1]], 'flags' => ['exp' => 1, AskPolicy::FLAG => 1]]);
    }

    private function turn(User $u, string $tool): AskTurn
    {
        $this->actingAs($u);
        $r = AskPipeline::ask('ماذا ينقص ملفَّ الكيان؟', $u, new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => []], ['kind' => 'answer', 'answer' => 'هذا ما وجدتُه [#1].', 'sources' => [1]]]));
        $this->assertTrue($r['ok'], (string) json_encode($r, JSON_UNESCAPED_UNICODE));

        return AskTurn::query()->where('thread_id', AskMemory::record($u, null, 'سؤال', $r)?->id)->sole();
    }

    private function says(TestResponse $r): string
    {
        return $r->isOk() ? (string) $r->streamedContent() : '';
    }

    /**
     * ما يفتحه هذا الحسابُ الآن من كلِّ باب. يُسأل الجوالُ بالرمز نفسِه الذي معه
     *
     * @param  array<string, string>  $phone
     * @return array<string, bool>
     */
    private function opens(User $u, LegalEntity $e, AskTurn $turn, array $phone): array
    {
        $this->app->forgetScopedInstances();
        $u = User::findOrFail($u->id);
        $this->flushHeaders()->actingAs($u);
        $tool = (string) json_encode([AskTools::run('hub_law_entities', [], $u), AskTools::run('hub_law_verdicts', [], $u)], JSON_UNESCAPED_UNICODE);
        $out = ['page' => $this->get(route('law.entity', $e->id))->isOk(), 'list' => str_contains((string) $this->get(route('law.index'))->getContent(), self::NAME),
            'letter' => $this->get(route('m.show', ['letters', $this->letter->id]))->isOk(), 'file' => $this->get(route('att.dl', $this->file))->isOk(),
            'export' => str_contains($this->says($this->get(route('m.export', 'letters'))), self::LETTER),
            'tool' => str_contains($tool, self::NAME) || str_contains($tool, (string) $e->id), 'saved' => AskMemory::answerVisible($u, $turn)];
        auth()->forgetGuards();

        return $out + ['phone' => $this->withHeaders($phone)->getJson("/api/mobile/v1/ops/law/entities/{$e->id}")->isOk()];
    }

    public function test_a_grant_taken_back_closes_the_file_the_phone_the_tool_and_what_was_answered(): void
    {
        $to = $this->reader(['v' => 1, 'lawView' => 1], [$this->off->id]);
        $this->unasked(fn () => $this->actingAs($this->owner) && GrantDesk::give($this->owner, $this->firm, ['user' => (string) $to->id, 'purpose' => 'مراجعةُ عقد التأسيس']));
        $turn = $this->turn($to, 'hub_law_entities');
        $phone = $this->bearer($this->mobileLogin($to)['access_token']);
        // والمنحةُ تفتح ملفَّ الكيان وحدَه: لا كتبَ شركته ولا ملفّاتِها ولا تصديرَها
        $open = ['page', 'list', 'tool', 'saved', 'phone'];
        $this->assertEqualsCanonicalizing($open, array_keys(array_filter($this->opens($to, $this->firm, $turn, $phone))));

        $this->unasked(function () use ($to) {
            $this->actingAs($this->owner);
            GrantDesk::takeBack($this->owner, $this->firm, (string) LegalEntityGrant::standing()->where('user_id', $to->id)->sole()->id, 'انتهت المراجعة');
        });
        $this->assertSame([], array_keys(array_filter($this->opens($to, $this->firm, $turn, $phone))));
    }

    /** @return array<string, array{string}> */
    public static function ends(): array
    {
        return ['سُحب إذنُ الدور' => ['right'], 'خرج من الشركة' => ['company'], 'أُطفئت القدرة' => ['feature'], 'قُيِّد بمشاريعه' => ['limit']];
    }

    #[DataProvider('ends')]
    public function test_a_right_that_ends_closes_the_export_too(string $how): void
    {
        $u = $this->reader(only: [$this->co->id, $this->off->id]);
        $turn = $this->turn($u, 'hub_law_entities');
        $phone = $this->bearer($this->mobileLogin($u)['access_token']);
        $this->assertNotContains(false, $now = $this->opens($u, $this->firm, $turn, $phone), (string) json_encode($now));

        match ($how) {
            'right' => $u->role->update(['matrix' => ['companies' => ['v' => 1]] + $u->role->matrix]),
            'company' => $u->update(['companies' => [$this->off->id]]),
            'feature' => CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'تجربة'),
            default => $u->role->update(['scope' => 'proj']),
        };
        // «قراءة الملف القانوني» للكيان وحدَه. والكتبُ وملفّاتُها وتصديرُها بإذن وحدتها
        $left = $how === 'right' ? ['letter', 'file', 'export'] : [];
        $this->assertEqualsCanonicalizing($left, array_keys(array_filter($this->opens($u, $this->firm, $turn, $phone))));
    }

    public function test_a_module_right_that_ends_closes_its_page_file_and_export_at_once(): void
    {
        $u = $this->reader();
        $turn = $this->turn($u, 'hub_law_entities');
        $phone = $this->bearer($this->mobileLogin($u)['access_token']);
        $u->role->update(['matrix' => ['letters' => []] + $u->role->matrix]);
        $this->assertEqualsCanonicalizing(['page', 'list', 'tool', 'saved', 'phone'], array_keys(array_filter($this->opens($u, $this->firm, $turn, $phone))));
    }
}
