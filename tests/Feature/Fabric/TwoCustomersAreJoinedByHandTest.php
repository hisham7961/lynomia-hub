<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricEntityChange;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** عميلُ متجرٍ وعميلُ أودو لا يجمعهما إلا شخصٌ رآهما معاً: لا اسمَ ولا رقمَ ولا بريدَ يقول إنهما واحد */
class TwoCustomersAreJoinedByHandTest extends TestCase
{
    use FabricWorld, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private OdooCompany $books;

    private int $noor;

    private string $order;

    private string $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->books = $this->booksOf($this->ours);
        $this->noor = $this->partner($this->books, 'نور المخترعة');
        $this->sells($this->shop, '2411', ['customer' => $this->customer('noor@customer.example'), 'total' => '31.250']);
        $this->booked($this->books, null, '88.125', ['partner_odoo_id' => $this->noor]);
        [$this->order, $this->partner] = ["{$this->shop->id}|2411", "{$this->books->connection_id}|{$this->noor}"];
        $this->actingAs($this->owner);
    }

    /** @param array<string, mixed> $x */
    private function page(array $x = []): string
    {
        return route('sourcereview.join', $x + ['company' => (string) $this->ours->id]);
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return self::forms($this->get($this->page(['order' => $this->order, 'partner' => $this->partner]))->assertOk()->getContent(), route('sourcereview.join.save'))[0];
    }

    public function test_a_person_finds_both_sees_them_side_by_side_and_says_why(): void
    {
        $this->get(route('sourcereview.index', ['company' => $this->ours->id, 'tab' => 'linked', 'kind' => 'customer']))->assertOk()->assertSee('اربط عميلين');
        $html = $this->get($this->page(['n' => '2411', 'q' => 'نور']))->assertOk()->getContent();
        foreach ([$this->order, $this->partner] as $pick) $this->assertStringContainsString('value="' . $pick . '"', $html);
        $html = $this->get($this->page(['order' => $this->order, 'partner' => $this->partner]))->assertOk()->getContent();
        $words = self::words($html);
        foreach (['نور المخترعة', 'طلب 2411', '31.250', '88.125', 'معروف ببريد إلكتروني'] as $said) $this->assertStringContainsString($said, $words, $said);
        $this->assertStringNotContainsString($this->customer('noor@customer.example'), $html, 'ولا بصمةَ تُعرض');
        $this->assertSame([], $this->hanging($this->ours, 'customer'), 'العرضُ لا يربط');

        $form = $this->form();
        $this->post(route('sourcereview.join.save'), $form)->assertSessionHasErrors('why');
        $this->assertSame([], $this->hanging($this->ours, 'customer'));
        $this->post(route('sourcereview.join.save'), ['why' => 'اتصلنا به فأكّد رقم طلبه'] + $form)->assertSessionHas('ok');
        $this->assertCount(1, array_unique($its = $this->hanging($this->ours, 'customer')));
        $this->assertCount(2, $its);
        $change = FabricEntityChange::query()->sole();
        $this->assertSame([FabricEntityChange::JOIN, (string) $this->owner->id, 'اتصلنا به فأكّد رقم طلبه'], [$change->act, (string) $change->made_by, $change->why]);
        $this->assertSame(1, DB::table('audits')->where('action', 'ربط يدوي بين المصادر')->where('user_id', $this->owner->id)->count());

        // لا تفكّه قاعدة، ويُرجع عنه بسبب، ولا تعيده قاعدة
        $this->look($this->ours, 'customer');
        $this->assertSame($its, $this->hanging($this->ours, 'customer'));
        $this->get($this->page(['order' => $this->order, 'partner' => $this->partner]))->assertOk()->assertSee('هما مربوطان أصلاً');
        $lock = (int) $this->thing((int) $change->fabric_entity_id)->lock_version;
        $this->post(route('sourcereview.undo'), ['company' => (string) $this->ours->id, 'change' => $change->id, 'lock' => $lock, 'why' => 'كان شخصاً آخر'])->assertSessionHas('ok');
        $this->assertCount(2, array_unique($this->hanging($this->ours, 'customer')));
        $this->look($this->ours, 'customer');
        $this->assertCount(2, array_unique($this->hanging($this->ours, 'customer')));
    }

    public function test_the_same_name_or_number_or_email_joins_nobody_and_asks_about_nobody(): void
    {
        $this->sells($this->other, '77', ['customer' => $this->customer('noor@customer.example')]);
        $this->partner($this->books, 'نور المخترعة');
        foreach (['order', 'customer'] as $kind) $this->look($this->ours, $kind);
        $this->assertSame([], $this->hanging($this->ours, 'customer'));
        $this->assertSame(0, $this->questions($this->ours)->where('kind', 'customer')->count());
        // ومرآةُ أودو لا تحمل بريداً ولا هاتفاً
        $this->assertSame([], array_values(array_filter(\Illuminate\Support\Facades\Schema::getColumnListing('odoo_partners'), static fn (string $c): bool => preg_match('/mail|phone|mobile|vat/', $c) === 1)));
    }

    public function test_what_changed_since_it_was_shown_is_not_decided_on(): void
    {
        $form = ['why' => 'قارنتهما'] + $this->form();
        $this->sells($this->shop, '2412', ['customer' => $this->customer('noor@customer.example'), 'total' => '5']);
        $this->post(route('sourcereview.join.save'), $form)->assertSessionHas('err');
        $this->assertSame([], $this->hanging($this->ours, 'customer'));
    }

    /** الاتصالُ الواحدُ يجمع شركات: عميلٌ لا مستندَ له في هذه الشركة لا يُذكر، ولا طلبُ شركةٍ أخرى */
    public function test_another_companys_customer_is_not_here(): void
    {
        $their = $this->booksOf($this->theirs, (string) $this->books->connection_id, 2);
        $far = $this->partner($their, 'سامي البعيد');
        $this->booked($their, null, '9', ['partner_odoo_id' => $far]);
        $this->sells($this->strange, '9001', ['customer' => $this->customer('sami@customer.example', $this->theirs)]);
        $this->assertStringNotContainsString('سامي البعيد', self::words($this->get($this->page(['n' => '9001', 'q' => 'سامي']))->assertOk()->assertSee('لا طلب بهذا الرقم')->getContent()));
        foreach ([['order' => "{$this->strange->id}|9001"], ['partner' => "{$this->books->connection_id}|{$far}"], ['partner' => 'x|1'], ['order' => 'x']] as $bad) {
            $its = $bad + ['order' => $this->order, 'partner' => $this->partner];
            $this->assertStringNotContainsString('اربطهما', $this->get($this->page($its))->assertOk()->getContent());
            $this->post(route('sourcereview.join.save'), $its + ['company' => (string) $this->ours->id, 'why' => 'سبب', 'seen' => str_repeat('0', 32)])->assertNotFound();
        }
        $this->assertSame(0, FabricEntityChange::query()->count());
    }

    public function test_only_who_decides_and_sees_customers_joins_them(): void
    {
        $edit = ['fin' => ['v' => 1, 'e' => 1]];
        $people = [
            'لا يرى العملاء' => $this->person($edit),
            'لا يعدّل الماليّة' => $this->person(['fin' => ['v' => 1], 'clients' => ['v' => 1]]),
            'اسمُ الطرف محجوب' => $this->person($edit + ['clients' => ['v' => 1]], ['field_rules' => ['fin' => ['partner' => 'hide']]]),
        ];
        $form = ['why' => 'سبب'] + $this->form();
        foreach ($people as $who => $u) {
            $this->assertSame(404, $this->actingAs($u)->get($this->page(['n' => '2411', 'q' => 'نور']))->getStatusCode(), $who . ': ' . \App\Support\Fabric\Identity\Desk::denied($u));
            $this->assertContains($this->actingAs($u)->post(route('sourcereview.join.save'), $form)->getStatusCode(), [403, 404], $who);
        }
        $this->actingAs($this->person($edit + ['clients' => ['v' => 1]], [], $this->theirs))->get($this->page())->assertNotFound();
        $this->assertSame([], $this->hanging($this->ours, 'customer'));
        $this->actingAs($this->person($edit + ['clients' => ['v' => 1]]))->post(route('sourcereview.join.save'), $form)->assertSessionHas('ok');
        $this->assertCount(2, $this->hanging($this->ours, 'customer'));
    }

    public function test_when_the_sources_are_off_there_is_nothing_to_join(): void
    {
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'تجربة');
        $this->get($this->page())->assertNotFound();
    }

    /** @param array<string, array<string, int>> $perms @param array<string, mixed> $role */
    private function person(array $perms, array $role = [], ?\App\Models\Company $company = null): User
    {
        return $this->reader([], [$company ?? $this->ours], $role + ['matrix' => $perms]);
    }
}
