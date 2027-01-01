<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingCampaign;
use App\Models\MarketingExperiment;
use App\Models\MarketingLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** ما وجدته المراجعةُ المستقلّة في الحملات والتجارب، كلٌّ باختباره */
class MarketingFindingsTest extends MarketingCase
{
    /** يملأ النموذجَ كما يرسله المتصفّح */
    private function form(string $html, string $do): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">' . $html);
        $x = new \DOMXPath($dom);
        $f = $x->query("//form[.//button[@name='do' and @value='$do']]")->item(0);
        $this->assertNotNull($f, "لا نموذجَ $do");
        $out = ['do' => $do];
        foreach ($x->query('.//input|.//textarea', $f) as $i) if ($i->getAttribute('name') !== '_token') $out[$i->getAttribute('name')] = $i->tagName === 'textarea' ? $i->textContent : $i->getAttribute('value');
        foreach ($x->query('.//select', $f) as $s) {
            $o = $x->query('.//option[@selected]', $s)->item(0) ?? $x->query('.//option', $s)->item(0);
            $out[$s->getAttribute('name')] = $o->getAttribute('value');
        }

        return $out;
    }

    private function from_(string $url, array $in)
    {
        return $this->actingAs($this->writer)->from($url)->post(route('marketing.act'), $in);
    }

    public function test_R1a_stale_campaign_form_resubmitted_after_the_error_wipes_the_other_edit(): void
    {
        $c = $this->campaign(['goal' => 'أوّل', 'planned' => '50']);
        $url = route('marketing.campaign', $c->id);
        $mine = $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'campaign');
        $this->from_($url, ['planned' => '900', 'goal' => 'كتبه زميل'] + $mine)->assertSessionHasNoErrors();
        $this->from_($url, ['place' => 'سناب'] + $mine)->assertSessionHasErrors('seen');
        $again = $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'campaign');
        $this->from_($url, $again);
        $this->assertSame(['كتبه زميل', '900.000'], [$c->fresh()->goal, (string) $c->fresh()->planned]);
    }

    public function test_R1b_stale_counts_resubmitted_after_the_error_wipe_the_other_counts(): void
    {
        $e = $this->running();
        $url = route('marketing.experiment', $e->id);
        $mine = $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'count');
        $this->count4($e, 2000, 400, 2000, 300)->assertSessionHasNoErrors();
        $this->from_($url, ['shown_people' => '10', 'shown_results' => '1', 'out_people' => '10', 'out_results' => '1'] + $mine)->assertSessionHasErrors('seen');
        $this->from_($url, $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'count'));
        $this->assertSame(2000, $e->fresh()->shown_people);
    }

    public function test_R1c_stale_plan(): void
    {
        $this->send($this->plan())->assertSessionHasNoErrors();
        $e = MarketingExperiment::query()->sole();
        $url = route('marketing.experiment', $e->id);
        $mine = $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'plan');
        $this->from_($url, ['least_people' => '5000'] + $mine)->assertSessionHasNoErrors();
        $this->from_($url, ['changed' => 'شيءٌ آخر'] + $mine)->assertSessionHasErrors('seen');
        $this->from_($url, $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'plan'));
        $this->assertSame(5000, $e->fresh()->least_people);
    }

    public function test_R2_editing_a_plan_of_an_old_campaign_unties_it(): void
    {
        $c = $this->campaign(['starts_on' => '2025-01-01', 'name' => 'قديمة']);
        for ($i = 0; $i < 100; $i++) $this->campaign(['name' => "ح$i"]);
        $this->send($this->plan(['campaign' => $c->id]))->assertSessionHasNoErrors();
        $e = MarketingExperiment::query()->sole();
        $url = route('marketing.experiment', $e->id);
        $this->from_($url, ['changed' => 'تعديلٌ في النصّ'] + $this->form((string) $this->actingAs($this->writer)->get($url)->getContent(), 'plan'))->assertSessionHasNoErrors();
        $this->assertSame((string) $c->id, (string) $e->fresh()->campaign_id);
    }

    #[DataProvider('arrays')]
    public function test_R3_array_input_then_reload_is_not_500(string $do, string $field): void
    {
        $c = $this->campaign();
        $url = $do === 'cost' ? route('marketing.campaign', $c->id) : route('marketing.index', ['company' => $this->co->id]);
        $this->from_($url, ['do' => $do, 'id' => $do === 'cost' ? $c->id : null, 'company' => $this->co->id, $field => ['x']])->assertSessionHasErrors($field);
        $this->actingAs($this->writer)->get($url)->assertOk();
    }

    public static function arrays(): array
    {
        return [['campaign', 'name'], ['plan', 'question'], ['cost', 'note']];
    }

    public function test_R4_more_than_100_invoices_the_rest_can_be_reached_or_is_said(): void
    {
        $c = $this->campaign();
        $old = $this->paper('فاتورة مبيعات', '500', ['date' => '2027-01-01', 'doc_no' => 'OLDEST-1']);
        for ($i = 0; $i < 100; $i++) $this->paper('فاتورة مبيعات', '5', ['date' => '2027-03-05']);
        $html = (string) $this->actingAs($this->writer)->get(route('marketing.campaign', $c->id))->getContent();
        $this->assertTrue(str_contains($html, 'OLDEST-1') || str_contains($html, 'أحدث'), 'سقفٌ صامت');
    }

    public function test_R5_a_void_sale_is_not_told_as_never_linked(): void
    {
        $c = $this->campaign();
        $this->cost($c, '100');
        $this->tie($c, $d = $this->paper('فاتورة مبيعات', '500'), 'sale');
        $d->update(['state' => 'ملغاة']);
        $this->assertStringNotContainsString('لم تُربط بها مبيعات', implode(' ', $this->money($c)['notes']));
    }

    public function test_R5b_cost_invoice_back_to_draft_raises_the_return_silently(): void
    {
        $c = $this->campaign();
        $this->cost($c, '100', '2027-03-19');
        $this->tie($c, $this->paper('فاتورة مبيعات', '500'), 'sale');
        $this->tie($c, $d = $this->paper('فاتورة مشتريات', '900'), 'cost');
        $this->assertSame('0.50', $this->money($c)['return']);
        $d->update(['state' => 'مسودة']);
        $m = $this->money($c);
        $this->assertTrue($m['return'] === null || $m['notes'] !== [], 'عائد ' . $m['return'] . ' بلا كلمة');
    }

    public function test_R6_a_real_return_is_not_told_as_zero(): void
    {
        $c = $this->campaign();
        $this->cost($c, '10000');
        $this->tie($c, $this->paper('فاتورة مبيعات', '40'), 'sale');
        $this->assertNotSame('0.00', $this->money($c)['return']);
    }

    public function test_R7_ending_after_the_planned_day_is_told(): void
    {
        $e = $this->running();
        $this->count4($e, 1000, 200, 1000, 100);
        $this->travelTo('2027-04-20 10:00:00');
        $this->send(['do' => 'end', 'id' => $e->id, 'seen' => (string) $e->fresh()->lock_version, 'ends_on' => '2027-04-19'])->assertSessionHasNoErrors();
        $this->actingAs($this->writer)->get(route('marketing.experiment', $e->id))->assertOk()->assertSee('بعد موعدها')->assertSee('2027-03-30');
    }

    public function test_R8_mobile_seen_as_it_was_read(): void
    {
        $c = $this->campaign();
        $auth = $this->bearer((string) $this->mobileLogin($this->writer)['access_token']);
        $seen = $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing/campaigns/' . $c->id)->json('data.campaign.seen');
        $this->withHeaders($auth)->postJson('/api/mobile/v1/ops/marketing', ['do' => 'campaign', 'id' => $c->id, 'seen' => $seen, 'name' => 'اسمٌ آخر', 'starts_on' => '2027-03-01', 'currency' => 'KWD'])->assertOk();
    }

    public function test_R9_a_link_taken_over_leaves_a_trace(): void
    {
        $c = $this->campaign();
        $this->tie($c, $d = $this->paper('فاتورة مبيعات', '500'), 'sale');
        $this->actingAs($this->owner);   // نقلُ فاتورةٍ إلى شركةٍ أخرى لمن يصل الشركتين
        $d->update(['company_id' => $this->other->id]);
        $far = $this->person([], $this->other);
        $x = $this->campaign(['company_id' => $this->other->id]);
        $this->send(['do' => 'link', 'id' => $x->id, 'side' => 'sale', 'document' => $d->id], $far)->assertSessionHasNoErrors();
        $this->assertSame(1, MarketingLink::query()->whereNotNull('removed_at')->count());
        $this->assertSame(1, DB::table('audits')->where('action', 'تسويق')->where('record_id', $c->id)->where('name', 'like', '%فُكّ%')->count());
    }

    public function test_S1_index_says_why_unknown(): void
    {
        $c = $this->campaign();
        $this->tie($c, $this->paper('فاتورة مبيعات', '500'), 'sale');
        $this->actingAs($this->writer)->get(route('marketing.index', ['company' => $this->co->id]))->assertSee('لا كلفةَ مسجّلة');
    }

    public function test_S2_mobile_refusals_hidden_equals_missing(): void
    {
        $c = $this->campaign();
        $far = $this->person([], $this->other);
        $auth = $this->bearer((string) $this->mobileLogin($far)['access_token']);
        $got = [];
        foreach ([$c->id, (string) Str::uuid()] as $id) foreach (['campaign', 'cost', 'uncost', 'link', 'unlink'] as $do) {
            $r = $this->withHeaders($auth)->postJson('/api/mobile/v1/ops/marketing', ['do' => $do, 'id' => $id, 'seen' => '0'])->assertNotFound();
            $got[$id][] = preg_replace('/"request_id":"[^"]*"/', '', $r->getContent());
        }
        $this->assertSame(array_values($got)[0], array_values($got)[1]);
        $e = $this->running();
        foreach (['begin', 'count', 'end', 'read', 'plan'] as $do) $this->withHeaders($auth)->postJson('/api/mobile/v1/ops/marketing', ['do' => $do, 'id' => $e->id, 'seen' => '1'])->assertNotFound();
        $this->withHeaders($auth)->getJson('/api/mobile/v1/ops/marketing/experiments/' . $e->id)->assertNotFound();
    }

    public function test_S4_client_masked_and_off_refused_everywhere(): void
    {
        $c = $this->campaign();
        $e = $this->running();
        $client = $this->person();
        $client->forceFill(['account_type' => 'client'])->save();
        $this->assertTrue($client->fresh()->isClientAccount());
        $gets = [route('marketing.index'), route('marketing.campaign', $c->id), route('marketing.experiment', $e->id)];
        foreach ($gets as $g) $this->assertContains($this->actingAs($client->fresh())->get($g)->status(), [302, 403, 404]);
        $this->assertContains($this->send(['do' => 'begin', 'id' => $e->id, 'seen' => '1'], $client->fresh())->status(), [302, 403, 404]);
        $this->assertSame(1, $e->fresh()->lock_version);
        $ro = $this->person([], null, ['field_rules' => ['posts' => ['spend' => 'ro']]]);
        $this->actingAs($ro)->get($gets[1])->assertOk()->assertDontSee('value="cost"', false);
        foreach (\App\Support\Marketing\MarketDesk::DOES as $do) $this->send(['do' => $do, 'id' => $c->id], $ro)->assertForbidden();
        $this->tie($c, $this->paper('فاتورة مبيعات', '654321'), 'sale');
        foreach (['amount', 'total', 'currency', 'state', 'no'] as $f) {
            $m = $this->person([], null, ['field_rules' => ['fin' => [$f => 'hide']]]);
            $this->assertMaskedValueAbsent((string) $this->actingAs($m)->get($gets[1])->assertOk()->assertDontSee('654,321')->getContent(), '654321');
            $this->send(['do' => 'link', 'id' => $c->id, 'side' => 'sale', 'document' => $this->paper('فاتورة مبيعات', '9')->id], $m)->assertForbidden();
        }
        \App\Support\Platform\CompanyFeatures::set($this->owner, \App\Support\Marketing\MarketScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        foreach (\App\Support\Marketing\MarketDesk::DOES as $do) $this->send(['do' => $do, 'id' => in_array($do, ['begin', 'count', 'end', 'read', 'plan'], true) ? $e->id : $c->id, 'seen' => '1'], $this->owner)->assertNotFound();
    }

    public function test_an_older_invoice_is_found_by_its_number(): void
    {
        $c = $this->campaign();
        $this->paper('فاتورة مبيعات', '500', ['doc_no' => 'OLD-77']);
        $this->paper('فاتورة مبيعات', '5', ['doc_no' => 'NEW-1']);
        $this->actingAs($this->writer)->get(route('marketing.campaign', [$c->id, 'no' => 'OLD-77']))->assertOk()->assertSee('OLD-77')->assertDontSee('NEW-1');
        $this->actingAs($this->writer)->get(route('marketing.campaign', [$c->id, 'no' => 'OLD']))->assertOk()->assertSee('لا فاتورةَ بهذا الرقم');
    }
}
