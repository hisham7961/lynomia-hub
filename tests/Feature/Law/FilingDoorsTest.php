<?php

namespace Tests\Feature\Law;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/** أبوابُ التقديمات حين تُوقف ميزة، ولمن فعلُه أو رؤيتُه في شركةٍ دون أخرى */
class FilingDoorsTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    private function turn(string $feature, bool $on, ?Company $c = null): void
    {
        CompanyFeatures::set($this->owner, $feature, (string) ($c ?? $this->co)->id, $on, 'تجربة');
    }

    private function code(User $u, string $att): int
    {
        return $this->actingAs($u)->get(route('att.dl', $att))->getStatusCode();
    }

    /** @param array<string, mixed> $in */
    private function ask(User $u, string $do, array $in = []): \Illuminate\Testing\TestResponse
    {
        return $this->confirmed($u)->post(route('compliance.filing', $this->item->id), ['do' => $do] + $in);
    }

    private function sister(): void
    {
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) $this->turn($k, true, $this->sister);
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
    }

    /** @param list<string> $ops */
    private function give(User $u, Company $c, array $ops): void
    {
        UserCompanyPermission::create(['user_id' => $u->id, 'company_id' => $c->id, 'module' => ComplianceItem::MODULE, 'ops' => $ops, 'starts_at' => now(), 'reason' => 'محاسبُ الشركة', 'granted_by' => $this->owner->id]);
    }

    public function test_the_legal_file_switched_off_shuts_a_private_receipt_on_no_one_who_opened_it(): void
    {
        $plain = $this->filer(['v' => 1]);
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $this->boss = $this->filer(['v' => 1, 'approve' => 1], self::READ + ['lawPrivate' => 1]);
        $elsewhere = $this->filer(law: self::READ + ['lawPrivate' => 1], only: [(string) $this->sister->id]);
        $f = $this->filed();
        $all = [$f->paper_id, (string) EvidenceLink::findOrFail($f->receipt_id)->source_id];
        $see = function () use ($all, $plain, $elsewhere): array {
            $out = [];
            foreach ([$this->owner, $this->clerk, $this->boss, $plain, $elsewhere] as $u) {
                foreach ($all as $id) $out[] = $this->code($u, $id) === 200;
                $out[] = DocumentPolicy::known(Attachment::query()->whereIn('id', $all), $u, 'attachments')->count();
            }

            return $out;
        };
        $was = $see();
        $this->assertSame([true, true, 2, true, true, 2, true, true, 2, false, false, 0, false, false, 0], $was);
        $this->turn(EntityScope::FEATURE, false);
        $this->assertSame($was, $see());
        // والملفُّ نفسُه موقوف
        $this->actingAs($this->owner)->get(route('law.entity', $this->firm->id))->assertStatus(404);
        $this->turn(EntityScope::FEATURE, true);
        $this->assertSame($was, $see());
    }

    public function test_a_right_to_the_private_taken_while_the_file_is_off_shuts_it(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $this->boss = $this->filer(['v' => 1, 'approve' => 1], self::READ + ['lawPrivate' => 1]);
        $f = $this->filed();
        $this->turn(EntityScope::FEATURE, false);
        $role = $this->clerk->role;
        $m = $role->matrix;
        unset($m['companies']['lawPrivate']);
        $role->update(['matrix' => $m]);
        $this->assertNotSame(200, $this->code($this->clerk->fresh(), $f->paper_id));
    }

    public function test_filings_switched_off_leave_one_way_out_from_the_page(): void
    {
        $f = $this->decidedOn();
        $reader = $this->filer(['v' => 1]);
        $elsewhere = $this->filer(only: [(string) $this->sister->id]);
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $off) {
            $this->turn(FilingBook::FEATURE, $off !== FilingBook::FEATURE);
            $this->turn(DutyBook::FEATURE, $off !== DutyBook::FEATURE);
            $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertSee('التقديماتُ موقوفةٌ لهذه الشركة')->assertSee('value="drop"', false)->assertDontSee('value="record"', false);
        }
        $this->turn(DutyBook::FEATURE, true);
        $this->turn(FilingBook::FEATURE, false);
        $this->actingAs($reader)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('التقديماتُ موقوفةٌ لهذه الشركة');
        foreach ([$reader, $elsewhere] as $u) $this->ask($u, 'drop', ['filing' => $f->id, 'why' => 'محاولة'])->assertNotFound();
        foreach (['write', 'return', 'send', 'answer', 'approve'] as $do) $this->ask($this->clerk, $do, ['filing' => $f->id, 'why' => 'محاولة'])->assertNotFound();
        $this->ask($this->clerk, 'record', ['filing' => $f->id, 'file' => $this->pdf('إيصال.pdf', 'إيصال'), 'filed_on' => '2027-03-10'])->assertNotFound();
        $this->actingAs($this->owner)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $this->assertNotNull(ComplianceItem::find($this->item->id));
        $this->ask($this->clerk, 'drop', ['filing' => $f->id])->assertSessionHasErrors('why');
        $this->ask($this->clerk, 'drop', ['filing' => $f->id, 'why' => 'أُلغي الالتزام'])->assertRedirect(route('m.show', ['compliance', $this->item->id]) . '#filings');
        $this->assertSame(['dropped', 'أُلغي الالتزام', (string) $this->clerk->id], [$f->fresh()->state, $f->fresh()->end_reason, (string) $f->fresh()->ended_by]);
        $this->actingAs($this->owner)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $this->assertNull(ComplianceItem::find($this->item->id));
    }

    public function test_switching_filings_off_does_not_delete_what_was_filed(): void
    {
        $f = $this->filed();
        $this->turn(FilingBook::FEATURE, false);
        $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('التقديماتُ موقوفةٌ لهذه الشركة');
        $this->ask($this->owner, 'drop', ['filing' => $f->id, 'why' => 'محاولة'])->assertNotFound();
        $this->actingAs($this->owner)->delete(route('m.destroy', ['compliance', $this->item->id]))->assertSessionHasErrors('title');
        $this->actingAs($this->owner)->post(route('m.bulk', 'compliance'), ['action' => 'delete', 'ids' => [$this->item->id]]);
        $this->assertSame(['filed', true], [$f->fresh()->state, ComplianceItem::whereKey($this->item->id)->exists()]);
    }

    public function test_a_right_in_one_company_prepares_and_files_there_alone(): void
    {
        $this->sister();
        $u = $this->filer(['v' => 1]);
        $head = $this->filer(['v' => 1]);
        $page = fn (User $p) => $this->actingAs($p)->get(route('m.show', ['compliance', $this->item->id]))->assertOk();
        $page($u)->assertDontSee('value="open"', false);
        $this->ask($u, 'open', $this->said() + ['file' => $this->pdf()])->assertForbidden();
        $this->give($u, $this->sister, ['e']);
        $this->give($head, $this->sister, ['approve']);
        $this->ask($u, 'open', $this->said() + ['file' => $this->pdf()])->assertForbidden();
        $this->give($u, $this->co, ['e']);
        $this->give($head, $this->co, ['approve']);
        $page($u)->assertSee('value="open"', false);
        $this->ask($u, 'open', $this->said() + ['file' => $this->pdf()])->assertSessionHasNoErrors()->assertRedirect();
        $f = ComplianceFiling::where('item_id', $this->item->id)->sole();
        $this->ask($u, 'send', ['filing' => $f->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->ask($u, 'approve', ['filing' => $f->id, 'seen' => FilingBook::seen($f->fresh(), $this->item->fresh())])->assertForbidden();
        $this->ask($head, 'approve', ['filing' => $f->id, 'seen' => FilingBook::seen($f->fresh(), $this->item->fresh())])->assertSessionHasNoErrors()->assertRedirect();
        $this->ask($u, 'record', ['filing' => $f->id, 'file' => $this->pdf('إيصال.pdf', 'إيصال'), 'filed_on' => today()->toDateString()])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('filed', $f->fresh()->state);
    }

    /** سجلٌّ نُقل: من يعدّل في شركته الجديدة وحدَها لا يترك تقديمَ الأولى */
    public function test_a_right_in_the_new_company_does_not_drop_what_the_former_prepared(): void
    {
        $this->sister();
        $f = $this->opened();
        $u = $this->filer(['v' => 1]);
        $this->give($u, $this->sister, ['e']);
        $this->moveTo($this->sister);
        $this->ask($u, 'drop', ['filing' => $f->id, 'why' => 'محاولة'])->assertNotFound();
        $this->assertSame('draft', $f->fresh()->state);
        $this->give($u, $this->co, ['e']);
        $this->actingAs($u);
        $this->assertSame('dropped', FilingDesk::drop($u, $f->fresh(), 'نُقل السجلّ')->state);
    }

    public function test_staff_limited_to_companies_or_clients_write_nothing_elsewhere(): void
    {
        $this->sister();
        $f = $this->opened();
        $client = Client::create(['name' => 'عميلٌ تجريبيّ', 'company_id' => $this->co->id]);
        $far = $this->filer(only: [(string) $this->sister->id]);
        $narrow = $this->filer();
        $narrow->update(['clients' => [(string) $client->id]]);
        $narrow = $narrow->fresh();
        $no = function (User ...$of) use ($f): void {
            foreach ($of as $u) {
                foreach (['open' => $this->said() + ['file' => $this->pdf()], 'write' => $this->said() + ['filing' => $f->id], 'send' => ['filing' => $f->id], 'drop' => ['filing' => $f->id, 'why' => 'محاولة']] as $do => $in) $this->ask($u, $do, $in)->assertNotFound();
                $this->assertNotSame(200, $this->code($u, $f->paper_id));
            }
            $this->assertSame(['draft', 1], [$f->fresh()->state, ComplianceFiling::count()]);
        };
        $no($far);
        // التزامُ الشركة لا عميلَ له، فيعدّله. أمّا الفتحُ والإرسالُ فعن كيانٍ لا يظهر له
        $this->actingAs($narrow)->get(route('m.edit', ['compliance', $this->item->id]))->assertOk();
        foreach (['open' => $this->said() + ['file' => $this->pdf()], 'send' => ['filing' => $f->id]] as $do => $in) $this->ask($narrow, $do, $in)->assertSessionHasErrors();
        $this->assertSame('draft', $f->fresh()->state);
        $this->turn(FilingBook::FEATURE, false);
        $no($far);
        $this->turn(FilingBook::FEATURE, true);
        // وما نُقل سجلُّه أو حُذف لا يُعرف أهو له
        $this->moveTo($this->sister);
        $no($narrow);
        $this->moveTo($this->co);
        $this->actingAs($this->owner);
        $this->item->fresh()->delete();
        $no($far, $narrow);
    }
}
