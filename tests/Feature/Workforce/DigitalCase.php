<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\Feature\Metrics\MirrorFixture;

/** شركةٌ لها مخزونٌ وعملاء مستوردون، ومسؤولٌ ومديرٌ، ونموذجٌ مزيَّفٌ يردّ بالترتيب. لا نداءَ حقيقيّ */
abstract class DigitalCase extends AskReadyCase
{
    use MirrorFixture;

    /** ما أُرسل إلى البوابة @var list<array<string, mixed>> */
    protected array $sent = [];

    /** ردودٌ بالترتيب: مصفوفةٌ ⇒ JSON، نصٌّ ⇒ كما هو، رقمٌ ⇒ خطأ HTTP، دالّةٌ ⇒ تُنادى @var list<mixed> */
    protected array $replies = [];

    protected User $lead;

    protected User $boss;

    /** كلُّ ما يلزم مسؤولاً: يقرأ الوحداتِ ويعمل على المهام */
    protected const RIGHTS = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1], 'entries' => ['v' => 1], 'accounts2' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected const DRAFT = ['act' => 'draft', 'text' => 'كريم الشمس يكفي 3 أيام، والمقترح طلب 88 وحدة [#1].', 'followup' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        // المالكُ كُتب بساعة الجهاز قبل السطر السابق: بعد هذا اليوم تصير كلمتُه «غُيّرت» في المستقبل فتُبطل جلسةُ جواله
        $this->owner->forceFill(['password_changed_at' => now()])->save();
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']]]);
        $this->stock(11, '6');

        $this->lead = $this->person('مسؤول المخزون', [$this->alpha->id]);
        $this->boss = $this->person('مدير الذكاء', [$this->alpha->id], self::RIGHTS, ['aiAdmin' => 1]);
        Http::preventStrayRequests();
        Http::fake(function ($req) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);
            $r = $this->replies[count($this->sent) - 1] ?? self::DRAFT;
            if ($r instanceof \Closure) $r = $r();
            if (is_int($r)) return Http::response(LiteLlmFixtures::providerDown(), $r);

            return Http::response(LiteLlmFixtures::answer(is_string($r) ? $r : (string) json_encode($r, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()), 200);
        });
    }

    protected function person(string $name, array $companies, array $matrix = self::RIGHTS, array $flags = []): User
    {
        $role = Role::create(['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => $flags + [AskPolicy::FLAG => 1], 'matrix' => $matrix]);

        return User::create(['name' => $name, 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    /** @return array<string, mixed> */
    protected function terms(array $x = []): array
    {
        return $x + ['company' => (string) $this->alpha->id, 'name' => 'سعد', 'role' => 'stock_watcher', 'responsible' => (string) $this->lead->id, 'skills' => ['hub_stock_cover'], 'level' => 1, 'run_cap' => '1', 'month_cap' => '5'];
    }

    /** موظفٌ رقميٌّ يعمل: كتب شروطَه المديرُ واعتمدها المسؤول */
    protected function hired(array $x = []): AiDeployment
    {
        $r = Staff::create($this->boss, $this->terms($x));
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        $d = $r['deployment']->fresh();
        $who = User::findOrFail($x['responsible'] ?? $this->lead->id);
        $ok = Staff::approve($who, $d, $d->versions()->firstOrFail());
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));

        return $d->fresh(['version']);
    }

    protected function given(AiDeployment $d, string $title = 'ماذا سينفد قريباً؟', ?User $by = null): Task
    {
        $r = Orders::give($by ?? $this->lead->fresh(), $d, $title);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return $r['task'];
    }

    protected function run1(Task $t): AiRun
    {
        return AiRun::query()->where('task_id', $t->id)->orderByDesc('number')->firstOrFail();
    }

    /** مسودةٌ جاهزةٌ تنتظر إنساناً */
    protected function reviewed(AiDeployment $d): AiRun
    {
        $t = $this->given($d);
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame('review', $r->state, (string) $r->why);

        return $r;
    }

    protected function setRole(User $u, array $x): void
    {
        $u->role->forceFill($x)->save();
        $u->unsetRelation('role');
    }
}
