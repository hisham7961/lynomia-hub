<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractApprovalStep;
use App\Models\Engagement;
use App\Models\Role;
use App\Models\SignRequest;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** عارضُ العقد يحمل نصَّ الوثيقة وقرارَ مرحلتها، وصفحةُ الارتباط ربحيتَه — فلا يصل أيٌّ منها إلا لمن هو له. */
class PagesPapersTest extends TestCase
{
    private function member(string $email, array $modules, array $rules = []): User
    {
        $role = Role::create(['name' => 'دور ' . $email, 'scope' => 'all', 'flags' => [], 'field_rules' => $rules,
            'matrix' => collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1]])->all()]);

        return User::create(['name' => $email, 'email' => $email, 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    public function test_the_contract_viewer_offers_the_stage_decision_to_its_approver_only(): void
    {
        $this->seedCore();
        $approver = $this->member('approver@t.local', ['contracts']);
        $reader = $this->member('reader@t.local', ['contracts']);
        $c = Contract::create(['title' => 'عقد المراحل', 'type' => 'عقد عميل', 'status' => 'مسودة']);
        $q = SignRequest::create(['title' => 'طلب المراحل', 'contract_id' => $c->id, 'mode' => 'مفرد', 'body' => 'نصُّ الورقة',
            'pass' => Hash::make(Str::random(12)), 'token' => Str::random(48), 'status' => 'بانتظار الموافقة', 'verify_code' => 'LYN-PAPR-0001']);
        ContractApprovalStep::create(['request_id' => $q->id, 'contract_id' => $c->id, 'stage' => 1, 'kind' => 'اعتماد',
            'label' => 'مراجعة قانونية', 'approver_id' => $approver->id, 'status' => 'بانتظار']);

        $this->actingAs($approver)->get('/m/contracts/' . $c->id)->assertOk()
            ->assertSee('مراجعة قانونية')->assertSee(route('esign.approve', $q->id), false)->assertSee(route('esign.reject', $q->id), false);
        $this->actingAs($reader)->get('/m/contracts/' . $c->id)->assertOk()
            ->assertSee('مراجعة قانونية')->assertDontSee(route('esign.approve', $q->id), false)->assertDontSee(route('esign.reject', $q->id), false);
        $this->actingAs($reader)->post(route('esign.approve', $q->id))->assertForbidden();
    }

    public function test_a_hidden_engagement_value_hides_the_whole_profit_block(): void
    {
        $this->seedCore();
        $client = Client::create(['name' => 'عميلُ الربحية']);
        $e = Engagement::create(['name' => 'ارتباطٌ مسعَّر', 'client_id' => $client->id, 'status' => 'نشط', 'revenue' => 918273]);
        $open = $this->member('open@t.local', ['engagements', 'fin', 'projects']);
        $hidden = $this->member('hidden@t.local', ['engagements', 'fin', 'projects'], ['engagements' => ['revenue' => 'hide']]);

        $this->actingAs($open)->get('/m/engagements/' . $e->id)->assertOk()->assertSee('ربحية الارتباط')->assertSee('918,273');
        $this->actingAs($hidden)->get('/m/engagements/' . $e->id)->assertOk()->assertDontSee('ربحية الارتباط')->assertDontSee('918,273');
    }
}
