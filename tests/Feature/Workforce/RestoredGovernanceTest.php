<?php

namespace Tests\Feature\Workforce;

use App\Console\Commands\HubBackup;
use App\Models\Approval;
use App\Models\ApprovalEvent;
use App\Models\Client;
use App\Models\User;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Platform\Approvals\ApprovalEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesApprovals;

/** D-069: استعادةُ نسخةٍ تعيد المنحَ والموافقاتِ وتاريخَها، وتعود تعمل لا أسطراً تُقرأ */
class RestoredGovernanceTest extends DigitalCase
{
    use MakesApprovals;

    private const TABLES = [
        'approvals', 'approval_events', 'user_company_grants', 'company_features',
        'ai_offices', 'ai_deployments', 'ai_deployment_versions', 'ai_runs', 'ai_run_steps', 'ai_holds', 'ai_plans', 'ai_plan_steps', 'ai_skill_stops', 'ai_knowledge', 'ai_reviews', 'ai_trials', 'ai_voices', 'ai_mandates',
        'adviser_engagements', 'adviser_shares', 'adviser_questions', 'adviser_openings',
        'contract_terms', 'contract_invoices', 'cash_holds', 'marketing_campaigns', 'marketing_costs', 'marketing_links', 'marketing_experiments',
    ];

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file) @unlink($this->file);
        parent::tearDown();
    }

    /** كارثةٌ ثم استعادة: تُنسخ القاعدة، وتُمحى جداولُ المنح والموافقات والموظفين الرقميين، ثم تعود من الملفّ */
    private function disaster(): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $this->file = $files[0];
        foreach (self::TABLES as $t) DB::table($t)->delete();
        CompanyGrants::forget();
        $this->artisan('hub:import', ['file' => $this->file])->assertExitCode(0);
        Cache::flush();
        CompanyGrants::forget();
    }

    public function test_المنحُ_والموافقاتُ_وتاريخُها_تعود_وتعمل(): void
    {
        $asker = $this->approver('asker@example.test', ['flags' => []]);
        $t = $this->aTask(['title' => 'قبل']);
        $waiting = $this->protectedEdit($asker, $t, ['title' => 'بعد']);
        $done = $this->workRequest($asker);
        $this->actingAs($this->owner)->post(route('approvals.approve', $done->id))->assertSessionHasNoErrors();
        $story = ApprovalEvent::orderBy('id')->get(['approval_id', 'action', 'actor_id', 'to_status', 'digest'])->toArray();
        $this->assertGreaterThanOrEqual(3, count($story));

        // منحةٌ بموعد: يرى شركةً ثانية ثلاثةَ أيام
        $limited = $this->person('محدودٌ بشركة', [$this->alpha->id], ['clients' => ['v' => 1]]);
        $there = Client::create(['name' => 'عميلُ الشركة الثانية', 'company_id' => $this->beta->id]);
        $this->assertNull(CompanyGrantDesk::give($this->owner, $limited, [(string) $this->beta->id], null, now()->addDays(3), 'يغطّي زميلاً في إجازته'));

        $this->disaster();

        $this->assertSame($story, ApprovalEvent::orderBy('id')->get(['approval_id', 'action', 'actor_id', 'to_status', 'digest'])->toArray(), 'سيرةُ الطلبات لم تعُد كما كانت');
        $back = $done->fresh();
        $this->assertSame([false, (string) $this->owner->id], [$back->isPending(), (string) $back->decided_by]);
        $this->assertNotNull($back->decided_at);

        // المعلَّقُ يُحسم من صفحته بمحتواه نفسِه، ولا يُحسب متغيّراً
        $this->actingAs($this->owner)->post(route('approvals.approve', $waiting->id))->assertSessionHasNoErrors();
        $this->assertSame('بعد', $t->fresh()->title);
        $this->assertSame(ApprovalEvents::APPROVED, ApprovalEvent::where('approval_id', $waiting->id)->orderByDesc('id')->value('action'));

        // والمنحةُ تفتح شركتَها حتى موعدها، ثم تُغلق
        $this->actingAs(User::findOrFail($limited->id))->get(route('m.show', ['clients', $there->id]))->assertOk();
        $this->travel(4)->days();
        CompanyGrants::forget();
        $this->actingAs(User::findOrFail($limited->id))->get(route('m.show', ['clients', $there->id]))->assertNotFound();
    }

    public function test_الموظفُ_الرقميُّ_يعود_بشروطه_المعتمدة_وعمله(): void
    {
        $d = $this->hired();
        $r = $this->reviewed($d);
        $was = [$d->state, $d->version->only(['number', 'state', 'decided_by', 'level', 'digest'])];

        $this->disaster();

        $now = $d->fresh(['version']);
        $this->assertSame($was, [$now->state, $now->version->only(['number', 'state', 'decided_by', 'level', 'digest'])]);
        $this->assertSame('', Judge::of((string) $d->id, Acts::READ, 'hub_stock_cover')->why, 'عاد بلا إذنٍ يعمل به');
        // والمسودّةُ التي كانت تنتظر إنساناً تُقبل كما كانت
        $ok = Orders::accept($this->lead->fresh(), $r->fresh());
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));
    }

    /** كلُّ جدولٍ أضافته دفعاتُ الدمج منسوخٌ أو مستثنى باسمه، والحوكمةُ منها منسوخة */
    public function test_جداولُ_الحوكمة_في_النسخة(): void
    {
        $this->assertSame([], array_values(array_diff(self::TABLES, HubBackup::coveredTables())));
    }
}
