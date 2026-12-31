<?php

namespace Tests\Feature\Duties;

use App\Models\AuditEntry;
use App\Models\Contract;
use App\Models\Decision;
use App\Models\Document;
use App\Models\EvidenceLink;
use App\Models\FinDocument;
use App\Models\Issue;
use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Duties\DutyBook;
use Illuminate\Database\Eloquent\Model;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/**
 * **تاريخُ الدليل.** سجلٌّ يُعرف تاريخُه يُحكم عليه به، وما يُكتب مخالفاً له يُردّ. وإعادةُ إسناد ما هو مسنَدٌ لا تمحو
 * تاريخاً، ولا تبدّله إلا ممّن له سحبُه وبقيدِ تدقيق. من الويب والجوال معاً. واليومُ 2027-03-10
 */
class DutyProofDatesTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const ALL = ['compliance' => ['v' => 1, 'e' => 1], 'files' => ['v' => 1], 'contracts' => ['v' => 1], 'fin' => ['v' => 1]];

    private const ADDS = ['compliance' => ['v' => 1, 'attach' => 1], 'files' => ['v' => 1], 'contracts' => ['v' => 1], 'fin' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function paid(string $date = '2025-03-01'): FinDocument
    {
        return FinDocument::create(['doc_no' => 'INV-' . uniqid(), 'kind' => 'فاتورة مشتريات', 'company_id' => $this->co->id, 'date' => $date, 'total' => 100, 'state' => 'مدفوعة']);
    }

    /** البابان على السجلّ نفسِه: الردُّ برمزه وجملتِه @param array<string, mixed> $more @return array{0: int, 1: string} */
    private function web(User $u, Model $on, string $module, Model $row, array $more = []): array
    {
        $this->flushHeaders();
        $r = $this->actingAs($u)->from('/x')->post(route('compliance.proof', [$on instanceof Issue ? 'issues' : 'compliance', $on->getKey()]), ['do' => 'link', 'link' => route('m.show', [$module, $row->getKey()])] + $more);
        $bad = (string) session('errors')?->first();
        $this->flushSession();

        return [$bad !== '' ? 422 : $r->getStatusCode(), $bad];
    }

    /** @param array<string, mixed> $more @return array{0: int, 1: string} */
    private function phone(User $u, Model $on, string $module, Model $row, array $more = []): array
    {
        $r = $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->postJson('/api/mobile/v1/ops/compliance/' . ($on instanceof Issue ? 'issues/' : 'compliance/') . $on->getKey() . '/evidence/link', ['link' => "m/{$module}/{$row->getKey()}"] + $more);
        $this->flushHeaders();

        return [$r->getStatusCode(), (string) $r->json('message')];
    }

    private function state(Model $d): string
    {
        return (string) DutyBook::one($this->owner, 'compliance', $d->fresh())['state'];
    }

    private function changes(Model $d): \Illuminate\Support\Collection
    {
        return AuditEntry::query()->where('module', 'compliance')->where('record_id', $d->getKey())->where('name', 'like', 'تبديل تاريخ دليل%')->orderBy('id')->get();
    }

    public function test_تاريخٌ_يخالف_تاريخَ_السجلّ_يُردّ_ويُقال_تاريخُه_لمن_يراه(): void
    {
        $paid = $this->paid();
        $blind = $this->person(self::ADDS, [], ['field_rules' => ['fin' => ['date' => 'hide']]]);
        foreach (['web', 'phone'] as $door) {
            $d = $this->duty(['due' => '2027-03-05']);
            [$at, $says] = $this->$door($this->person(self::ALL), $d, 'fin', $paid, ['seen_on' => '2027-03-01']);
            $this->assertSame(422, $at, $door);
            $this->assertStringContainsString('2025-03-01', $says);
            // ومن حُجب عنه التاريخُ لا يُقال له، ولا يُعرف بالتجربة: الصحيحُ كالخطأ
            $two = array_map(fn (string $on) => $this->$door($blind, $d, 'fin', $paid, ['seen_on' => $on]), ['2027-03-01', '2025-03-01']);
            $this->assertSame([422, $two[0]], [$two[0][0], $two[1]], $door);
            $this->assertStringContainsString('تاريخُه مسجَّلٌ في مستنده', $two[0][1]);
            $this->assertStringNotContainsString('2025', $two[0][1]);
            $this->assertSame(0, EvidenceLink::where('record_id', $d->id)->count());

            // وبلا تاريخٍ مكتوب، أو بتاريخه نفسِه: يُحكم بتاريخه، وهو قبل وقت هذا الموعد
            foreach ([[], ['seen_on' => '2025-03-01']] as $more) $this->assertContains($this->$door($this->person(self::ALL), $d, 'fin', $paid, $more)[0], [201, 302]);
            $this->assertSame([1, 'late'], [EvidenceLink::where('record_id', $d->id)->count(), $this->state($d)]);
            // وتصحيحُ تاريخِ المستند في سجلّه يسري على الدليل
            $paid->update(['date' => '2027-03-02']);
            $this->assertSame('ok', $this->state($d));
            $paid->update(['date' => '2025-03-01']);
        }
    }

    public function test_وما_لا_تاريخَ_له_في_سجلّه_يُقبل_المكتوبُ_له(): void
    {
        foreach (['web', 'phone'] as $door) {
            $d = $this->duty(['due' => '2027-03-05']);
            $f = Document::create(['name' => 'إيصالُ الرسوم', 'company_id' => $this->co->id]);
            $this->assertContains($this->$door($this->person(self::ADDS), $d, 'files', $f, ['seen_on' => '2027-03-01'])[0], [201, 302]);
            $this->assertSame(['ok', '2027-03-01'], [$this->state($d), EvidenceLink::where('record_id', $d->id)->sole()->seen_on?->toDateString()]);
        }
    }

    public function test_وما_حُفظ_قبل_ذلك_يُقرأ_بالأقدم_من_التاريخين(): void
    {
        $old = function (string $typed, ?string $own): Model {
            $d = $this->duty(['due' => '2027-03-05']);
            $f = Document::create(['name' => 'و', 'company_id' => $this->co->id, 'issue_date' => $own]);
            EvidenceLink::create(['module' => 'compliance', 'record_id' => $d->id, 'role' => 'supports', 'kind' => 'record', 'source_module' => 'files', 'source_id' => $f->id, 'digest' => sha1($d->id), 'added_by' => $this->owner->id, 'seen_on' => $typed]);

            return $d;
        };
        $this->assertSame(['late', 'late', 'ok', 'ok'], [$this->state($d = $old('2027-03-01', '2025-03-01')), $this->state($old('2025-03-01', '2027-03-01')), $this->state($old('2027-03-01', '2027-03-02')), $this->state($old('2027-03-01', null))]);
        // والشاشةُ والهاتفُ يعرضان ما حُكم به، لا ما كُتب مخالفاً له
        $this->withHeaders($this->bearer($this->mobileLogin($this->person(self::ALL))['access_token']))->getJson('/api/mobile/v1/ops/compliance/compliance/' . $d->id)->assertOk()->assertJsonPath('data.evidence.0.dated', '2025-03-01');
        $this->flushHeaders();
        $this->actingAs($this->owner)->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('مؤرَّخٌ <span class="mono">2025-03-01</span>', false);
        // ومن حُجب عنه تاريخُ الوثيقة لا يُعرض له تاريخٌ أيّاً كان
        $blind = $this->person(self::ALL, [], ['field_rules' => ['files' => ['issueDate' => 'hide']]]);
        $r = $this->withHeaders($this->bearer($this->mobileLogin($blind)['access_token']))->getJson('/api/mobile/v1/ops/compliance/compliance/' . $d->id)->assertOk()->assertJsonPath('data.evidence.0.dated', null);
        $this->assertStringNotContainsString('2025-03-01', (string) $r->getContent());
    }

    public function test_وثيقةٌ_يبدأ_سريانُها_غداً_لا_يُقال_تاريخُها_لمن_حُجب_عنه(): void
    {
        $d = $this->duty(['due' => '2027-06-30']);
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري', 'date_start' => '2027-09-01']);
        $this->assertSame(201, $this->phone($this->person(self::ALL), $d, 'contracts', $c)[0]);
        $see = fn (array $rules) => $this->withHeaders($this->bearer($this->mobileLogin($this->person(self::ALL, [], ['field_rules' => $rules]))['access_token']))->getJson('/api/mobile/v1/ops/compliance/compliance/' . $d->id)->assertOk();
        $this->assertStringContainsString('2027-09-01', (string) $see([])->getContent());
        $this->flushHeaders();
        $this->assertStringNotContainsString('2027-09-01', (string) $see(['contracts' => ['start' => 'hide']])->getContent());
    }

    public function test_إعادةُ_الإسناد_لا_تمحو_تاريخاً_ولا_انتهاءً(): void
    {
        foreach (['web', 'phone'] as $door) {
            $d = $this->duty(['due' => '2027-03-05']);
            $f = Document::create(['name' => 'إيصالُ الرسوم', 'company_id' => $this->co->id]);
            $first = $this->person(self::ALL);
            $this->$door($first, $d, 'files', $f, ['seen_on' => '2027-03-01', 'valid_until' => '2028-02-28']);
            foreach ([$first, $this->person(self::ADDS)] as $u) $this->assertContains($this->$door($u, $d, 'files', $f)[0], [201, 302]);
            $e = EvidenceLink::where('record_id', $d->id)->sole();
            $this->assertSame(['2027-03-01', '2028-02-28', (string) $first->id, 'ok', 0], [$e->seen_on?->toDateString(), $e->valid_until?->toDateString(), (string) $e->added_by, $this->state($d), $this->changes($d)->count()]);
        }
    }

    public function test_وتبديلُ_تاريخِ_الدليل_لمن_له_سحبُه_وحدَه_وبقيده(): void
    {
        foreach (['web', 'phone'] as $door) {
            $d = $this->duty(['due' => '2027-03-05']);
            $f = Document::create(['name' => 'إيصالُ الرسوم', 'company_id' => $this->co->id]);
            $adds = $this->person(self::ADDS);
            $this->$door($adds, $d, 'files', $f, ['seen_on' => '2027-03-01']);
            $kept = fn () => [($e = EvidenceLink::where('record_id', $d->id)->sole())->seen_on?->toDateString(), $e->valid_until?->toDateString()];

            // له الإرفاقُ ولم يُسنده: لا يبدّل تاريخَه ولا يكتب له انتهاءً
            $other = $this->person(self::ADDS);
            foreach ([['seen_on' => '2024-01-01'], ['valid_until' => '2030-01-01'], ['seen_on' => '2027-03-01', 'valid_until' => '2030-01-01']] as $more) $this->assertSame(403, $this->$door($other, $d, 'files', $f, $more)[0], $door);
            $this->assertSame([['2027-03-01', null], 0], [$kept(), $this->changes($d)->count()]);
            // وما كتبه كما هو ليس تبديلاً
            $this->assertContains($this->$door($other, $d, 'files', $f, ['seen_on' => '2027-03-01'])[0], [201, 302]);

            // ومن أسنده، أو من يعدّل السجلّ: يبدّلان، ولكلٍّ قيدُه بما كان وما صار
            $this->assertContains($this->$door($adds, $d, 'files', $f, ['seen_on' => '2027-03-02'])[0], [201, 302]);
            $this->assertContains($this->$door($this->person(self::ALL), $d, 'files', $f, ['valid_until' => '2028-02-28'])[0], [201, 302]);
            $this->assertSame(['2027-03-02', '2028-02-28'], $kept());
            [$a, $b] = $this->changes($d)->all();
            $this->assertChanged('تاريخ الدليل', '2027-03-01', '2027-03-02', $a);
            $this->assertSame((string) $adds->id, (string) $a->user_id);
            $this->assertChanged('سارٍ حتى', null, '2028-02-28', $b);
            // والتاريخُ في تفصيل القيد لا في سطره: السطرُ يقرؤه من لا يرى الدليل
            foreach ([$a, $b] as $x) $this->assertSame(0, preg_match('/\d{4}-\d{2}/', (string) $x->name));
        }
        // وصاحبُ شركةٍ أخرى لا يبلغه أصلاً
        $far = $this->person(self::ALL, [$this->other->id]);
        $this->assertSame([404, 404], [$this->web($far, $d, 'files', $f, ['seen_on' => '2027-01-01'])[0], $this->phone($far, $d, 'files', $f, ['seen_on' => '2027-01-01'])[0]]);
    }

    public function test_وما_سُحب_ثم_أُعيد_إسنادُه_إسنادٌ_جديدٌ_بتاريخه(): void
    {
        $d = $this->duty(['due' => '2027-03-05']);
        $f = Document::create(['name' => 'إيصالُ الرسوم', 'company_id' => $this->co->id]);
        $this->phone($this->person(self::ALL), $d, 'files', $f, ['seen_on' => '2027-03-01']);
        Evidence::withdraw($this->owner, 'compliance', (string) $d->id, (string) EvidenceLink::sole()->id);
        $adds = $this->person(self::ADDS);
        $this->assertSame(201, $this->phone($adds, $d, 'files', $f)[0]);
        $e = EvidenceLink::sole();
        $this->assertSame([null, null, (string) $adds->id], [$e->withdrawn_at, $e->seen_on, (string) $e->added_by]);
    }

    /** ودليلُ القرار والخطة والفرصة من البابِ نفسِه: الفراغُ لا يمحو انتهاءَه، وتبديلُه بقيده */
    public function test_ودليلُ_القرار_كذلك(): void
    {
        $x = Decision::create(['title' => 'نفتح فرعاً', 'company_id' => $this->co->id]);
        $page = ['role' => 'supports', 'kind' => 'public', 'url' => 'https://example.test/r', 'seen_on' => '2027-02-01'];
        $e = Evidence::attach($this->owner, 'decisions', $x, $page + ['valid_until' => '2028-01-01']);
        $n = AuditEntry::query()->where('module', 'decisions')->where('record_id', $x->id)->count();
        Evidence::attach($this->owner, 'decisions', $x, $page);
        $this->assertSame(['2028-01-01', $n], [$e->fresh()->valid_until?->toDateString(), AuditEntry::query()->where('module', 'decisions')->where('record_id', $x->id)->count()]);
        Evidence::attach($this->owner, 'decisions', $x, ['seen_on' => '2027-03-01'] + $page);
        $last = AuditEntry::query()->where('module', 'decisions')->where('record_id', $x->id)->orderByDesc('id')->firstOrFail();
        $this->assertChanged('تاريخ الدليل', '2027-02-01', '2027-03-01', $last);
        $this->assertSame('2027-03-01', $e->fresh()->seen_on?->toDateString());
    }

    /** القيدُ يقول هذا الحقلَ وحدَه: ما كان وما صار */
    private function assertChanged(string $field, ?string $was, ?string $is, AuditEntry $entry): void
    {
        $this->assertSame([$field], array_keys($entry->before));
        $this->assertSame([$field], array_keys($entry->after));
        $this->assertSame([$was, $is], [$entry->before[$field], $entry->after[$field]]);
    }
}
