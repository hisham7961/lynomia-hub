<?php

namespace Tests\Feature\Advisers;

use App\Models\AdviserEngagement;
use App\Models\AdviserShare;
use App\Models\Attachment;
use App\Models\LegalCase;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\Advisers\AdviserScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Law\LawFixture;
use Tests\TestCase;

/** قضيةٌ في شركةٍ مفعَّلة، ولها أوراق، ومن يسلّم ومن يعتمد */
abstract class AdviserCase extends TestCase
{
    use LawFixture;

    protected const SECRET = 'ورقةٌ لم تُسلَّم.pdf';

    protected LegalCase $case;

    protected Attachment $paper;

    protected Attachment $other;

    protected User $asker;

    protected User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, AdviserScope::FEATURE, (string) $c->id, true, 'تجربة');
        $this->case = $this->lawsuit();
        $this->paper = $this->paper('cases', $this->case->id, 'عقد التوريد.pdf', $this->pdf('عقد'));
        $this->other = $this->paper('cases', $this->case->id, self::SECRET, $this->pdf('أخرى'));
        [$this->asker, $this->second] = [$this->manager(), $this->manager()];
    }

    /** @param list<string>|null $only @param array<string, int> $more @param array<string, mixed> $role */
    protected function manager(?array $only = null, array $more = [], array $role = []): User
    {
        $all = ['v' => 1, 'e' => 1, 'attach' => 1, 'export' => 1];

        return $this->person(self::READ + [AdviserScope::MANAGE => 1] + $more, $only, $role + ['matrix' => ['cases' => $all, 'contracts' => $all, 'files' => ['v' => 1]]]);
    }

    protected function pdf(string $say): string
    {
        static $made = [];
        if (isset($made[$say])) return $made[$say];
        @mkdir($tmp = storage_path('app/mpdf-tmp'), 0775, true);
        $m = new \Mpdf\Mpdf(['tempDir' => $tmp]);
        $m->WriteHTML('<p>' . $say . '</p>');

        return $made[$say] = $m->Output('', 'S');
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    protected function form(array $in = []): array
    {
        return $in + ['of' => 'cases', 'id' => $this->case->id, 'name' => 'نورة المحامية', 'email' => 'noura@firm.test', 'discipline' => 'lawyer', 'title' => 'مراجعة عقد', 'purpose' => 'رأيٌ في مسؤولية المورّد', 'until' => '2027-04-10',
            'papers' => [$this->paper->id => ['give' => '1', 'label' => 'العقد الأصلي']]];
    }

    /** @param array<string, mixed> $in */
    protected function invited(array $in = [], ?User $by = null): AdviserEngagement
    {
        $was = AdviserEngagement::query()->pluck('id')->all();
        $this->confirmed($by ?? $this->asker)->post(route('law.advisers.store'), $this->form($in))->assertSessionHasNoErrors()->assertRedirect();

        return AdviserEngagement::query()->whereNotIn('id', $was)->sole();
    }

    /** @param array<string, mixed> $in */
    protected function act(AdviserEngagement $e, string $do, array $in = [], ?User $by = null): TestResponse
    {
        DocumentPolicy::forget();

        return $this->confirmed(($by ?? $this->asker)->fresh())->post(route('law.advisers.act', $e->id), $in + ['do' => $do]);
    }

    protected function approve(AdviserEngagement $e, ?User $by = null): TestResponse
    {
        return $this->act($e, 'approve', ['seal' => \App\Support\Law\Advisers\AdviserDesk::seal($e->fresh(), \App\Support\Law\Advisers\AdviserDesk::waiting($e->fresh(), $by ?? $this->second))], $by ?? $this->second);
    }

    /** دُعي واعتُمد ودخل بخطوتيه @param array<string, mixed> $in @return array{0: AdviserEngagement, 1: User} */
    protected function standing(array $in = []): array
    {
        $e = $this->invited($in);
        $this->approve($e)->assertSessionHasNoErrors()->assertRedirect();
        $u = User::findOrFail($e->fresh()->user_id);
        $u->forceFill(['password' => 'Secret!2026x', 'password_changed_at' => now(), 'totp_enabled' => true, 'totp_secret_cipher' => encrypt('JBSWY3DPEHPK3PXP')])->save();

        return [$e->fresh(), $u->fresh()];
    }

    protected function share(AdviserEngagement $e, ?Attachment $a = null): AdviserShare
    {
        return AdviserShare::query()->where('engagement_id', $e->id)->where('attachment_id', ($a ?? $this->paper)->id)->sole();
    }

    protected function read(User $u, AdviserEngagement $e, ?AdviserShare $s = null, string $how = 'paper'): TestResponse
    {
        DocumentPolicy::forget();

        return $this->actingAs($u->fresh())->get(route('adviser.' . $how, [$e->id, ($s ?? $this->share($e))->id]));
    }

    /** وُسمت سريةً مهنياً، بيد من يعدّل القضية ويحمل الإذن */
    protected function marked(Attachment $a): void
    {
        $was = auth()->user();
        $this->actingAs($by = $this->manager(more: [DocumentPolicy::PRIVILEGED => 1]));
        \App\Support\Documents\Privilege::mark($by, $a, 'مشورةُ المكتب');
        $was === null ? auth()->logout() : $this->actingAs($was);
        DocumentPolicy::forget();
        $a->refresh();
    }

    /** صفُّ مستشارٍ كُتب عليه من تحت النظام دورُ المالك وشركاتُه كلُّها: لا يفتح له شيئاً */
    protected function swollen(User $u): User
    {
        DB::table('users')->where('id', $u->id)->update(['role_id' => $this->owner->role_id, 'companies' => json_encode([$this->co->id]), 'company_reach' => 'all']);

        return User::findOrFail($u->id);
    }
}
