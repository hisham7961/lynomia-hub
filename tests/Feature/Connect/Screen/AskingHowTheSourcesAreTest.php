<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\SourcesHealthTool;
use App\Support\Connect\Runs\Due;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** «هل تصل أرقامُ مصادرنا؟» في «اسأل Hub»: حالُ الشاشة نفسُه، لمن يفتحها، وما لا يُقرأ يُقال إنّه ليس في الجواب */
class AskingHowTheSourcesAreTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    private const TOOL = 'hub_sources_health';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function it_answers_what_the_screen_says_and_a_figure_it_measured(): void
    {
        [, $source, $stream] = $this->shopThatIsRead();
        $u = $this->asks(['apis' => ['v' => 1]], [$this->ours]);
        $this->carry(app(RunDesk::class)->ask($stream, Taking::INCREMENTAL));
        $well = $this->told($u);
        self::assertSame([$source->account?->name, 'سليم', null, null], [$well['rows'][0]['source'], $well['rows'][0]['state'], $well['rows'][0]['why'], $well['rows'][0]['next']]);
        // بساعة المنشأة، كما في الشاشة
        self::assertSame('2026-12-23 15:00', $well['rows'][0]['complete_until']);
        self::assertSame(['1', '0'], array_column($well['measured'], 'value'));

        $stream->refresh()->update(['covers' => [[null, '2026-12-22T12:00:00Z']], 'whole_at' => now()->subDay(), 'next_at' => now()->addDay()]);
        app(Due::class)->work([(string) $this->ours->id]);
        $late = $this->told($u);
        self::assertSame(['يعمل مع نقص', 'لم يصل جديد منذ مدة أطول من المعتاد.', 'اقرأ الجديد الآن.', 'متأخرة: 1'], [$late['rows'][0]['state'], $late['rows'][0]['why'], $late['rows'][0]['next'], $late['rows'][0]['missing']]);
        self::assertSame(['0', '1'], array_column($late['measured'], 'value'));
        self::assertStringContainsString('أودو ليس في هذا الجواب', (string) $late['note']);
        $this->actingAs($u)->get($late['measured'][0]['source'])->assertOk()->assertSee('يعمل مع نقص');
        self::assertStringNotContainsString(self::keyOfTheShop(), (string) json_encode([$well, $late], JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function whoever_reads_one_of_the_two_screens_is_told_of_that_one_alone(): void
    {
        $this->shopThatIsRead();
        $conn = OdooConnection::create(['name' => 'حساب أودو', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
        OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'company_id' => $this->ours->id]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, true, 'تجربة');
        [$both, $books, $links] = [$this->asks(['apis' => ['v' => 1], 'fin' => ['v' => 1]], [$this->ours]), $this->asks(['fin' => ['v' => 1]], [$this->ours]), $this->asks(['apis' => ['v' => 1]], [$this->ours])];
        $of = fn (User $u): array => array_column($this->told($u)['rows'], 'state', 'provider');

        self::assertSame([['متجر مُختلق' => 'غير معروف بعد', 'Odoo' => 'أوّلُ استيرادٍ لم يكتمل'], ['Odoo' => 'أوّلُ استيرادٍ لم يكتمل'], ['متجر مُختلق' => 'غير معروف بعد']], [$of($both), $of($books), $of($links)]);
        self::assertStringContainsString('عن أودو وحدَه', (string) $this->told($books)['note']);

        // وجوابٌ جمعهما لا يبقى لمن سُحبت منه إحداهما
        $tool = app(SourcesHealthTool::class);
        $seen = $tool->run($both, [])->seen;
        self::assertSame([true, false, false], [$tool->stillVisible($both, $seen), $tool->stillVisible($books, $seen), $tool->stillVisible($links, $seen)]);
        self::assertTrue($tool->stillVisible($links, $tool->run($links, [])->seen));
        $this->turn($this->ours, false);
        self::assertFalse($tool->stillVisible($both, $seen));
    }

    #[Test]
    public function it_is_not_offered_to_who_opens_neither_and_never_tells_of_another_company(): void
    {
        [$account] = $this->shopThatIsRead();
        $scoped = $this->asks(['apis' => ['v' => 1]], [$this->ours]);
        $scoped->role->update(['scope' => 'proj']);
        $client = $this->asks(['apis' => ['v' => 1]], [$this->ours]);
        $client->update(['account_type' => 'client']);
        foreach ([$this->asks(['tasks' => ['v' => 1]], [$this->ours]), $this->asks(['apis' => ['v' => 1]], [$this->twoBooks]), $scoped, $client] as $who) {
            self::assertNotContains(self::TOOL, array_keys(AskToolRegistry::current()->offered($who->fresh(), AskTools::catalog($who->fresh()))));
            self::assertFalse(AskTools::run(self::TOOL, [], $who->fresh())['ok']);
        }

        // شركةٌ أخرى: قائمةُ شركاته بلا شيءٍ عن تلك
        $other = $this->asks(['apis' => ['v' => 1]], [$this->theirs]);
        foreach (['شركتنا المخترعة', (string) $this->ours->id] as $company) {
            $told = AskTools::run(self::TOOL, ['company' => $company], $other);
            self::assertSame([['شركة غيرنا'], []], [array_column($told['rows'], 'company'), $told['measured']]);
        }
        self::assertStringNotContainsString($account->name, (string) json_encode($this->told($other), JSON_UNESCAPED_UNICODE));

        // وقائمةُ الشركات نفسُها لا تبقى محفوظةً لمن لم يعد يرى واحدةً منها
        $of = $this->asks(['apis' => ['v' => 1]], [$this->ours, $this->theirs]);
        [$tool, $seen] = [app(SourcesHealthTool::class), app(SourcesHealthTool::class)->run($of, [])->seen];
        self::assertTrue($tool->stillVisible($of, $seen));
        $of->update(['companies' => [(string) $this->theirs->id]]);
        self::assertFalse($tool->stillVisible($of->fresh(), $seen));
    }

    /** @param  array<string, array<string, int>>  $matrix  @param  list<\App\Models\Company>  $companies */
    private function asks(array $matrix, array $companies): User
    {
        $who = $this->personWith($matrix['apis'] ?? [], $companies, $matrix);
        $who->role->update(['flags' => [AskPolicy::FLAG => 1], 'matrix' => $matrix]);

        return $who->fresh();
    }

    /** @return array<string, mixed> */
    private function told(User $u): array
    {
        $told = AskTools::run(self::TOOL, [], $u);
        self::assertTrue($told['ok'], (string) $told['error']);

        return $told;
    }

    private static function keyOfTheShop(): string
    {
        return 'shp_invented';
    }
}
