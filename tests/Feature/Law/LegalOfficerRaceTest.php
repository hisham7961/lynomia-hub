<?php

namespace Tests\Feature\Law;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\ComplianceFiling;
use App\Models\LawRuleVersion;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Workforce\Acting;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** دورتان للمسؤول القانوني في عمليتين حقيقيّتين معاً على MariaDB: كلُّ جولةٍ مرّة، ولا جولتان لموظفٍ واحدٍ في وقت، ولا شيءَ يُقدَّم */
class LegalOfficerRaceTest extends AskReadyCase
{
    use FilingFixture {
        ready as drafted;
    }

    private const RIGHTS = ['compliance' => ['v' => 1], 'obligations' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $replies = [];

    private User $lead;

    private User $head;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->co->id, true, 'تجربة');
        // له فوق القراءة كلُّ ما في الملفّ: ولا يعيره
        $this->lead = $this->person(self::WRITE + ['lawPrivate' => 1, 'lawRules' => 1], null, ['matrix' => self::RIGHTS, 'flags' => [AskPolicy::FLAG => 1]]);
        $this->head = $this->person(self::READ, null, ['matrix' => self::RIGHTS, 'flags' => [AskPolicy::FLAG => 1, 'aiAdmin' => 1]]);
        Http::fake(function ($req) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);
            $r = $this->replies[count($this->sent) - 1] ?? ['act' => 'draft', 'text' => 'ينقص الملفَّ بنودٌ تُستكمل [#3].', 'followup' => null];

            return Http::response(LiteLlmFixtures::answer((string) json_encode($r, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()), 200);
        });
    }

    protected function ready(): void
    {
        parent::ready();
    }

    protected function seedCore(): void
    {
        if (! isset($this->owner)) parent::seedCore();
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    private function terms(array $x = []): array
    {
        return $x + ['company' => (string) $this->co->id, 'name' => 'متابع', 'role' => 'legal_officer', 'responsible' => (string) $this->lead->id, 'skills' => Roles::all()['legal_officer']['skills'], 'level' => 1, 'run_cap' => '1', 'month_cap' => '5'];
    }

    /** @param array<string, mixed> $x */
    private function hired(array $x = []): AiDeployment
    {
        $r = Staff::create($this->head, $this->terms($x));
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        $d = $r['deployment']->fresh();
        $ok = Staff::approve($this->lead, $d, $d->versions()->firstOrFail());
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));

        return $d->fresh(['version']);
    }

    public function test_two_processes_run_the_officer_at_once(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');
        $this->coverage();
        $v = $this->passed($this->drafted());
        $f = $this->waiting();
        [$one, $two] = [$this->hired(['name' => 'متابعٌ أول']), $this->hired(['name' => 'متابعٌ ثانٍ'])];
        foreach ([[$one, 'ما الذي ينتظرنا نظاماً؟'], [$one, 'وما الذي تغيّر؟'], [$two, 'ما الذي ينقص الملفّ؟']] as [$d, $ask]) $this->assertTrue(($r = Orders::give($this->lead->fresh(), $d, $ask))['ok'], (string) ($r['why'] ?? ''));
        $was = [LawRuleVersion::count(), $v->fresh()->state, $f->fresh()->getAttributes(), ComplianceFiling::count()];
        // ما كُتب تراه العمليتان. والقاعدةُ تُبنى من جديدٍ لما بعد هذا الاختبار
        RefreshDatabaseState::$migrated = false;
        DB::commit();
        $at = microtime(true) + 6;
        $ps = [];
        foreach ([1, 2] as $_) {
            $p = proc_open([PHP_BINARY, base_path('tests/Support/officer_worker.php'), (string) $at, now()->toIso8601String()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io, base_path(), array_filter(getenv(), 'is_string'));
            $ps[] = [$p, $io];
        }
        $got = [];
        foreach ($ps as [$p, $io]) {
            [$said, $err] = [(string) stream_get_contents($io[1]), (string) stream_get_contents($io[2])];
            $this->assertSame(0, proc_close($p), mb_substr($said . $err, 0, 1500));
            $got[] = (array) json_decode($said, true);
        }
        DB::beginTransaction();

        $this->assertSame(3, $got[0]['worked'] + $got[1]['worked'], 'جولةٌ أُخذت مرّتين أو لم تُؤخذ');
        $this->assertGreaterThan(0, min($got[0]['worked'], $got[1]['worked']), 'عملت واحدةٌ وحدَها');
        // سُئل النموذجُ من العمليتين في وقتٍ واحد
        $over = false;
        foreach ($got[0]['asked'] as $a) foreach ($got[1]['asked'] as $b) $over = $over || ($a[0] < $b[1] && $b[0] < $a[1]);
        $this->assertTrue($over, 'لم تتوازيا');
        $this->assertCount(3, [...$got[0]['asked'], ...$got[1]['asked']], 'نداءٌ مدفوعٌ زاد');
        $runs = AiRun::query()->orderBy('id')->get();
        $this->assertSame(['review', 'review', 'review'], $runs->pluck('state')->all(), (string) json_encode($runs->pluck('why')));
        foreach ($runs as $r) {
            $this->assertSame([1, 2, 3, 4, 5, 6], $r->steps()->orderBy('position')->pluck('position')->all());
            $this->assertStringContainsString(RuleWords::DISCLAIMER, (string) $r->result);
        }
        $this->assertEquals($was, [LawRuleVersion::count(), $v->fresh()->state, $f->fresh()->getAttributes(), ComplianceFiling::count()]);
    }

    public function test_one_officer_never_has_two_rounds_at_once(): void
    {
        $d = $this->hired();
        foreach (['أوّل', 'ثانٍ'] as $ask) $this->assertTrue(Orders::give($this->lead->fresh(), $d, 'سؤالٌ ' . $ask)['ok']);
        $this->assertNotNull(Runner::claim());
        $this->assertNull(Runner::claim());
        $this->assertSame(1, AiRun::query()->where('state', 'running')->count());
    }
}
