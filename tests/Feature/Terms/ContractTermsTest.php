<?php

namespace Tests\Feature\Terms;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractInvoice;
use App\Models\ContractObligation;
use App\Models\ContractTerm;
use App\Models\FinDocument;
use App\Models\Role;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Law\Terms\Passage;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermScope;
use App\Support\Law\Terms\TermScreen;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** E-042: بندٌ بلا مقطعٍ لا يُحفظ، ولا يتحقّق منه كاتبُه، ويُقابَل بما فُوتر ودُفع بلا أن يُكتب في فاتورةٍ شيء */
class ContractTermsTest extends TestCase
{
    use InteractsWithMobileAuth;

    private const TEXT = "عقد توريد\nقيمة العقد 9,000 دينار كويتي غير شاملة الضريبة.\nتسدد الدفعة الأولى وقدرها ٣٬٠٠٠ دينار في 1 مارس 2027.\nتسدد الدفعة الثانية وقدرها 6000 دينار في 1 يونيو 2027.\nمهلة السداد 30 يوماً من تاريخ الفاتورة.\nيسلم الطرف الثاني التقرير الختامي في 5 مارس 2027.";

    private const PRICE = 'قيمة العقد 9,000 دينار كويتي غير شاملة الضريبة.';

    private const FIRST = 'تسدد الدفعة الأولى وقدرها ٣٬٠٠٠ دينار في 1 مارس 2027.';

    private const SECOND = 'تسدد الدفعة الثانية وقدرها 6000 دينار في 1 يونيو 2027.';

    private const ALL = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];

    private Company $co;

    private Client $client;

    private Contract $deal;

    private Attachment $file;

    private User $writer;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-20 10:00:00');
        $this->seedCore();
        Storage::fake('local');
        $this->co = Company::create(['name_ar' => 'ألِف']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->client = Client::create(['name' => 'متجرُ الواحة', 'company_id' => $this->co->id]);
        $this->deal = $this->contract();
        $this->file = $this->paper($this->deal, self::TEXT);
        $this->writer = $this->person();
        $this->second = $this->person();
    }

    /** @param array<string, mixed> $x */
    private function contract(array $x = []): Contract
    {
        return Contract::create($x + ['title' => 'توريدُ الواحة', 'type' => 'عقد عميل', 'status' => 'ساري', 'company_id' => $this->co->id, 'client_id' => $this->client->id, 'value' => 9000, 'currency' => 'د.ك']);
    }

    private function paper(Contract $c, string $body, string $name = 'العقد.txt'): Attachment
    {
        $path = 'hub/' . Str::random(12) . '.' . pathinfo($name, PATHINFO_EXTENSION);
        Storage::disk('local')->put($path, $body);

        return Attachment::create(['module' => 'contracts', 'record_id' => $c->id, 'disk' => 'local', 'path' => $path, 'original_name' => $name, 'size' => strlen($body), 'checksum' => hash('sha256', $body), 'av_status' => 'clean']);
    }

    /** @param array<string, array<string, int>> $m @param array<string, mixed> $role */
    private function person(array $m = [], ?Company $of = null, array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $m + ['contracts' => self::ALL, 'fin' => ['v' => 1], 'obligations' => self::ALL]]);

        return User::create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'password_set_by' => null, 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [($of ?? $this->co)->id]]);
    }

    /** @param array<string, mixed> $x */
    private function first(array $x = []): array
    {
        return $x + ['do' => 'write', 'kind' => 'instalment', 'label' => 'الدفعة الأولى', 'amount' => '3000', 'currency' => 'KWD', 'tax' => 'out', 'due_on' => '2027-03-01', 'quote' => self::FIRST, 'file' => $this->file->id];
    }

    /** @param array<string, mixed> $in */
    private function send(array $in, ?User $by = null, ?Contract $c = null)
    {
        return $this->actingAs($by ?? $this->writer)->from('/')->post(route('terms.act', ($c ?? $this->deal)->id), $in);
    }

    /** يُكتب ويتحقّق منه الثاني @param array<string, mixed> $in */
    private function sure(array $in): ContractTerm
    {
        $this->send($in)->assertSessionHasNoErrors();
        $t = ContractTerm::query()->where('state', 'waiting')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        $this->send(['do' => 'verify', 'term' => $t->id], $this->second)->assertSessionHasNoErrors();

        return $t->fresh();
    }

    /** @param array<string, mixed> $x */
    private function invoice(string $no, string $amount, string $tax = '0', array $x = []): FinDocument
    {
        return FinDocument::create($x + ['doc_no' => $no, 'kind' => 'فاتورة مبيعات', 'date' => '2027-03-02', 'due' => '2027-04-01', 'amount' => $amount, 'tax' => $tax, 'total' => (string) ((float) $amount + (float) $tax), 'paid' => '0', 'currency' => 'KWD', 'state' => 'مرسلة', 'company_id' => $this->co->id, 'client_id' => $this->client->id]);
    }

    private function tie(FinDocument $d, ?ContractTerm $t = null): void
    {
        $this->send(['do' => 'link', 'document' => $d->id, 'term' => $t?->id])->assertSessionHasNoErrors();
    }

    /** @return array<string, array<string, mixed>> */
    private function found(?User $u = null): array
    {
        return array_column(TermScreen::contract($u ?? $this->writer->fresh(), $this->deal->fresh())['findings'], null, 'key');
    }

    // ── الكتابة ──

    public function test_بندٌ_بلا_مقطعٍ_مستشهدٍ_به_لا_يحفظ(): void
    {
        $this->send($this->first(['quote' => '']))->assertSessionHasErrors('quote');
        $this->send($this->first(['quote' => 'تسدد الدفعة الأولى وقدرها 5000 دينار']))->assertSessionHasErrors('page');
        $this->send($this->first(['quote' => 'تسدد الدفعة الأولى وقدرها 5000 دينار', 'page' => '1']))->assertSessionHasErrors('by_hand');
        $this->send($this->first(['file' => '']))->assertSessionHasErrors('file');
        $other = $this->contract(['title' => 'عقدٌ آخر']);
        $this->send($this->first(['file' => $this->paper($other, self::TEXT)->id]))->assertSessionHasErrors('file');
        $this->assertSame(0, ContractTerm::count());

        $this->send($this->first())->assertSessionHasNoErrors()->assertRedirect(route('terms.show', $this->deal->id));
        $t = ContractTerm::query()->firstOrFail();
        $this->assertSame(['3000.000', 'KWD', 'out', true, 'waiting', hash('sha256', self::FIRST)], [$t->amount, $t->currency, $t->tax, $t->is_matched, $t->state, $t->quote_sum]);
    }

    public function test_ملفٌّ_لا_يقرأ_نصّه_يكتب_مقطعه_بيدٍ_ويقال(): void
    {
        $scan = $this->paper($this->deal, 'JPEGDATA', 'العقد.jpg');
        $in = $this->first(['file' => $scan->id, 'quote' => 'الدفعة الأولى ثلث القيمة عند التوقيع']);
        $this->send($in)->assertSessionHasErrors('page');
        $this->send($in + ['page' => '٣', 'by_hand' => '1'])->assertSessionHasNoErrors();
        $t = ContractTerm::query()->firstOrFail();
        $this->assertSame([3, false], [$t->page, $t->is_matched]);
        $this->actingAs($this->second)->get(route('terms.show', $this->deal->id))->assertOk()->assertSee('نُقل المقطعُ بيدٍ')->assertSee('ليس في المقطع كما كُتب: المبلغ، التاريخ');
    }

    public function test_أرقامُ_المقطع_تقرأ_بفواصلها_وبالعربية(): void
    {
        $this->assertSame([], Passage::lacks(self::FIRST, '3000.000', null, '2027-03-01'));
        $this->assertSame([], Passage::lacks('يدفع ١٢٬٥٠٠٫٥٠٠ د.ك خلال 45 يوماً', '12500.500', 45, null));
        $this->assertSame(['amount'], Passage::lacks('يدفع 13000 دينار', '3000', null, null));
        $this->assertSame(['due_on'], Passage::lacks(self::FIRST, null, null, '2027-03-02'));
    }

    public function test_لا_يتحقّق_منه_كاتبه_ثم_لا_يعاد_كتابته(): void
    {
        $this->send($this->first())->assertSessionHasNoErrors();
        $t = ContractTerm::query()->firstOrFail();
        $this->send(['do' => 'verify', 'term' => $t->id])->assertSessionHasErrors('term');
        $this->assertSame('waiting', $t->fresh()->state);
        $this->send(['do' => 'verify', 'term' => $t->id], $this->second)->assertSessionHasNoErrors();
        $this->assertSame(['verified', (string) $this->second->id], [$t->fresh()->state, (string) $t->fresh()->decided_by]);
        $this->send(['do' => 'verify', 'term' => $t->id], $this->second)->assertSessionHasErrors('term');

        // البديلُ يأخذ مكانَه وفواتيرَه حين يُتحقَّق منه لا قبل
        $this->tie($this->invoice('F-1', '3000'), $t);
        $this->send($this->first(['replaces' => $t->id, 'due_on' => '2027-04-01']))->assertSessionHasNoErrors();
        $this->assertSame('verified', $t->fresh()->state);
        $new = ContractTerm::query()->where('replaces_id', $t->id)->firstOrFail();
        $this->send(['do' => 'verify', 'term' => $new->id], $this->second)->assertSessionHasNoErrors();
        $this->assertSame(['replaced', 'verified', (string) $new->id], [$t->fresh()->state, $new->fresh()->state, (string) ContractInvoice::query()->value('term_id')]);
        $this->send(['do' => 'end', 'term' => $new->id])->assertSessionHasErrors('reason');
        $this->send(['do' => 'end', 'term' => $new->id, 'reason' => 'أُلغيت بملحق'])->assertSessionHasNoErrors();
        $this->assertSame(['ended', null], [$new->fresh()->state, ContractInvoice::query()->value('term_id')]);
    }

    public function test_ملفٌّ_تبدّل_أو_حذف_لا_يتحقّق_به_ولا_يقابل(): void
    {
        $t = $this->sure($this->first());
        $this->assertArrayHasKey('not_invoiced', $this->found());
        $this->file->delete();
        $s = TermScreen::contract($this->writer->fresh(), $this->deal);
        $this->assertSame([], $s['findings']);
        $this->assertStringContainsString('حُذف أو تبدّل', $s['gaps'][0]['say']);
        $this->file->restore();
        $this->send($this->first(['label' => 'أخرى']))->assertSessionHasNoErrors();
        DB::table('attachments')->where('id', $this->file->id)->update(['checksum' => str_repeat('0', 64)]);
        $this->send(['do' => 'verify', 'term' => ContractTerm::query()->where('state', 'waiting')->value('id')], $this->second)->assertSessionHasErrors('term');
        $this->assertSame('verified', $t->fresh()->state);
    }

    // ── المقابلة ──

    public function test_حلّ_ولم_يفوتر_وفوتر_أكثر_وأقل_ومرّتين(): void
    {
        $t = $this->sure($this->first());
        $second = $this->sure($this->first(['label' => 'الدفعة الثانية', 'amount' => '6000', 'due_on' => '2027-06-01', 'quote' => self::SECOND]));
        $f = $this->found();
        $this->assertSame(['not_invoiced'], array_keys($f), 'والثانيةُ لم تحلّ');
        $this->assertSame(['3000.000', '0.000', '3000.000', 19], [$f['not_invoiced']['expected'], $f['not_invoiced']['actual'], $f['not_invoiced']['difference'], $f['not_invoiced']['days']]);

        $a = $this->invoice('F-1', '2500', '125');
        $this->tie($a, $t);
        $f = $this->found();
        $this->assertSame(['below', '500.000'], [array_key_first($f), $f['below']['difference']], 'قبل الضريبة، كما يقول البند');
        $a->update(['amount' => '3200', 'total' => '3360']);
        $this->assertSame('200.000', $this->found()['above']['difference']);

        // رقمٌ واحدٌ على فاتورتين لا يخفي إحداهما
        $a->update(['amount' => '3000', 'total' => '3150']);
        $this->assertSame([], $this->found());
        $this->tie($this->invoice('F-1', '3000', '150'), $t);
        $f = $this->found();
        $this->assertSame(['twice', '3000.000'], [array_key_first($f), $f['twice']['difference']]);
        $this->assertStringContainsString('مرتين', $f['twice']['say']);

        // وما أُلغي لا يُحسب
        FinDocument::query()->where('id', '!=', $a->id)->update(['state' => 'ملغاة']);
        $this->assertSame([], $this->found());
        $this->assertSame('verified', $second->state);
        $this->assertSame(2, FinDocument::count());
    }

    public function test_السعر_ومجموع_الدفعات_وقيمة_السجل(): void
    {
        $price = ['do' => 'write', 'kind' => 'price', 'label' => 'سعرُ العقد', 'amount' => '9000', 'currency' => 'KWD', 'tax' => 'out', 'quote' => self::PRICE, 'file' => $this->file->id];
        $p = $this->sure($price);
        $this->assertSame([], $this->found());
        $this->sure($this->first());
        $this->assertSame('6000.000', $this->found()['parts']['difference']);
        $this->deal->update(['value' => 9500]);
        $this->assertSame('500.000', $this->found()['record']['difference']);
        $this->deal->update(['currency' => 'ريال']);
        $this->assertArrayNotHasKey('record', $this->found(), 'ريالٌ لا يُعرف أيُّ ريال');
        $this->tie($this->invoice('F-1', '9100'));
        $this->assertSame('100.000', $this->found()['price']['difference']);

        $this->send($price + ['label' => 'سعرٌ ثانٍ'])->assertSessionHasNoErrors();
        $this->send(['do' => 'verify', 'term' => ContractTerm::query()->where('state', 'waiting')->value('id')], $this->second)->assertSessionHasErrors('term');
        $this->assertSame('verified', $p->state);
    }

    public function test_ما_لا_يعرف_يقال_سببه_ولا_يحسب_صفراً(): void
    {
        $t = $this->sure($this->first(['tax' => '']));
        $a = $this->invoice('F-1', '3000', '150');
        $this->tie($a, $t);
        $say = fn () => implode(' | ', array_column(TermScreen::contract($this->writer->fresh(), $this->deal)['gaps'], 'say'));
        $this->assertSame([], $this->found());
        $this->assertStringContainsString('لا يقول البندُ أتدخل في مبلغه', $say());
        $a->update(['currency' => 'USD', 'tax' => '0', 'total' => '3000']);
        $this->assertSame([], $this->found());
        $this->assertStringContainsString('لا تُجمع عملتان', $say());
        $a->update(['currency' => 'KWD', 'paid' => null, 'due' => '2027-03-05']);
        $this->assertSame([], $this->found());
        $this->assertStringContainsString('«المدفوع» غيرُ مكتوب', $say());
        // بندٌ بلا موعدٍ لا يُقال إنّه تأخّر
        $this->sure($this->first(['label' => 'عند التسليم', 'due_on' => '', 'quote' => self::SECOND, 'amount' => '6000']));
        $this->assertSame([], $this->found());
        $this->assertStringContainsString('بلا موعدٍ مكتوب', $say());
    }

    public function test_المهلة_والسداد_والموعد(): void
    {
        $this->sure(['do' => 'write', 'kind' => 'credit', 'label' => 'مهلةُ السداد', 'days' => '30', 'quote' => 'مهلة السداد 30 يوماً من تاريخ الفاتورة.', 'file' => $this->file->id]);
        $a = $this->invoice('F-1', '3000', '0', ['date' => '2027-02-01', 'due' => '2027-02-15', 'paid' => '1000']);
        $this->tie($a);
        $f = $this->found();
        $this->assertSame(['unpaid', 'credit'], array_keys($f));
        $this->assertSame(['2000.000', 17, 16], [$f['unpaid']['difference'], $f['unpaid']['days'], $f['credit']['days']]);
        $a->update(['due' => '2027-03-03', 'paid' => '3000', 'state' => 'مدفوعة']);
        $this->assertSame([], $this->found());

        $quote = 'يسلم الطرف الثاني التقرير الختامي في 5 مارس 2027.';
        $this->sure(['do' => 'write', 'kind' => 'deadline', 'label' => 'التقريرُ الختاميّ', 'due_on' => '2027-03-05', 'quote' => $quote, 'file' => $this->file->id]);
        $this->assertSame([], $this->found());
        $this->assertStringContainsString('لا يُعرف أوُفي به', TermScreen::contract($this->writer->fresh(), $this->deal)['gaps'][0]['say']);
        $o = ContractObligation::create(['title' => 'التقرير', 'contract_id' => $this->deal->id, 'company_id' => $this->co->id, 'due' => '2027-03-05', 'source' => $quote, 'status' => 'قائم']);
        $this->assertSame(15, $this->found()['late']['days']);
        $o->update(['status' => 'مكتمل']);
        $this->assertSame([[], []], [$this->found(), TermScreen::contract($this->writer->fresh(), $this->deal)['gaps']]);
    }

    public function test_الربط_بقرار_إنسان_ولفاتورة_تصلح_ومرةً_واحدة(): void
    {
        $t = $this->sure($this->first());
        $was = $this->invoice('F-1', '3000');
        $this->assertSame(['F-1'], array_column(TermScreen::contract($this->writer->fresh(), $this->deal)['offered'], 'no'));
        $this->assertSame([], TermScreen::contract($this->writer->fresh(), $this->deal)['links'], 'لا يُنسب شيءٌ بالتخمين');
        $sum = DB::table('fin_documents')->where('id', $was->id)->get()->toJson();
        $this->tie($was, $t);
        $this->assertSame($sum, DB::table('fin_documents')->where('id', $was->id)->get()->toJson());
        $sister = $this->contract(['title' => 'آخر']);
        $this->send(['do' => 'link', 'document' => $was->id], null, $sister)->assertSessionHasErrors('document');

        $far = Company::create(['name_ar' => 'باء']);
        $client = Client::create(['name' => 'غيرُه', 'company_id' => $this->co->id]);
        $bad = [$this->invoice('B-1', '1', '0', ['state' => 'مسودة']), $this->invoice('B-2', '1', '0', ['kind' => 'مصروف']), $this->invoice('B-3', '1', '0', ['company_id' => $far->id]), $this->invoice('B-4', '1', '0', ['client_id' => $client->id])];
        foreach ($bad as $d) $this->send(['do' => 'link', 'document' => $d->id], $this->owner)->assertSessionHasErrors('document');
        $this->assertSame(1, ContractInvoice::count());

        $this->send(['do' => 'unlink', 'link' => ContractInvoice::query()->value('id')])->assertSessionHasNoErrors();
        $this->send(['do' => 'link', 'document' => $was->id], null, $sister)->assertSessionHasNoErrors();
    }

    // ── الأبواب ──

    public function test_من_لا_يصله_العقد_لا_يصله_بنده(): void
    {
        $this->sure($this->first());
        $url = route('terms.show', $this->deal->id);
        $far = Company::create(['name_ar' => 'باء']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $far->id, true, 'تجربة');
        $stranger = $this->person([], $far);
        $this->actingAs($stranger)->get($url)->assertNotFound();
        $this->send($this->first(), $stranger)->assertNotFound();
        $this->actingAs($stranger)->get(route('terms.index'))->assertOk()->assertDontSee('توريدُ الواحة');
        $this->actingAs($stranger)->get(route('terms.index', ['company' => $this->co->id]))->assertNotFound();
        $this->actingAs($this->person(['contracts' => []]))->get($url)->assertForbidden();
        // المبلغُ محجوبٌ فالمقطعُ محجوب
        $this->actingAs($this->person([], null, ['field_rules' => ['contracts' => ['value' => 'hide']]]))->get($url)->assertForbidden();
        $reader = $this->person(['contracts' => ['v' => 1]]);
        $this->actingAs($reader)->get($url)->assertOk()->assertSee('الدفعة الأولى')->assertDontSee('اكتب بنداً');
        $this->send($this->first(), $reader)->assertForbidden();

        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->actingAs($this->owner)->get($url)->assertNotFound();
        $this->actingAs($this->writer)->get(route('m.show', ['contracts', $this->deal->id]))->assertOk()->assertDontSee($url);
    }

    public function test_فاتورةٌ_لا_يراها_لا_تكشف_مبلغها_ولا_يقال_المجموع(): void
    {
        $t = $this->sure($this->first());
        $this->tie($this->invoice('F-777', '7777'), $t);
        $blind = $this->person(['fin' => []]);
        $s = TermScreen::contract($blind, $this->deal);
        $this->assertSame([[], [], false], [$s['findings'], $s['links'], $s['reads_invoices']]);
        $this->assertStringContainsString('لا تقرأ الفواتير', $s['gaps'][0]['say']);
        $html = (string) $this->actingAs($blind)->get(route('terms.show', $this->deal->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('F-777', $html);
        $this->assertStringNotContainsString('4,777', $html);
    }

    public function test_بند_الورقة_السرية_لا_يعرف_به_إلا_أهلها(): void
    {
        $this->sure($this->first());
        $count = (int) DB::table('audits')->where('record_id', $this->deal->id)->count();
        DB::table('attachments')->where('id', $this->file->id)->update(['privileged_at' => now()]);
        \App\Support\Documents\DocumentPolicy::forget();
        $url = route('terms.show', $this->deal->id);
        $this->actingAs($this->writer->fresh())->get($url)->assertOk()->assertDontSee('الدفعة الأولى')->assertDontSee('3,000')->assertDontSee('العقد.txt')->assertSee('لا بنودَ مكتوبةً');
        $this->actingAs($this->writer)->get(route('terms.index'))->assertOk()->assertDontSee('توريدُ الواحة');
        $id = (string) ContractTerm::query()->value('id');
        $gone = $this->send(['do' => 'end', 'term' => $id, 'reason' => 'سببٌ كافٍ'])->assertSessionHasErrors('term');
        $said = session('errors')->first('term');
        $this->send(['do' => 'end', 'term' => (string) Str::uuid(), 'reason' => 'سببٌ كافٍ'])->assertSessionHasErrors(['term' => $said]);
        $this->assertSame('verified', ContractTerm::query()->value('state'));
        $gone->assertRedirect();

        $counsel = $this->person(['companies' => ['v' => 1, 'lawView' => 1, 'lawPrivileged' => 1]]);
        $this->actingAs($counsel)->get($url)->assertOk()->assertSee('الدفعة الأولى');
        // ونصُّها لا يُستخرج، فيُنقل بيدٍ. وأثرُه لا يظهر في سجلّ العقد
        $this->send($this->first(['label' => 'من السرية']), $counsel)->assertSessionHasErrors('page');
        $this->send($this->first(['label' => 'من السرية', 'page' => '1', 'by_hand' => '1']), $counsel)->assertSessionHasNoErrors();
        $this->assertSame($count, (int) DB::table('audits')->where('record_id', $this->deal->id)->count());
        $this->assertSame(Privilege::NAMELESS, DB::table('audits')->where('action', TermDesk::AUDIT)->orderByDesc('id')->value('name'));
    }

    public function test_الجوال_بالباب_نفسه(): void
    {
        $this->sure($this->first());
        $m = '/api/mobile/v1/ops/contract-terms';
        $h = $this->bearer($this->mobileLogin($this->writer)['access_token']);
        $this->getJson($m, $h)->assertOk()->assertJsonPath('data.items.0.findings.0.key', 'not_invoiced')->assertJsonPath('data.items.0.findings.0.difference', '3000.000');
        $this->getJson("$m/{$this->deal->id}", $h)->assertOk()->assertJsonPath('data.terms.0.label', 'الدفعة الأولى')->assertJsonMissingPath('data.offered.0.url');
        $this->postJson("$m/{$this->deal->id}", $this->first(['quote' => '']), $h + ['Idempotency-Key' => 'a1'])->assertStatus(422);
        $this->postJson("$m/{$this->deal->id}", $this->first(['label' => 'من الجوال']), $h + ['Idempotency-Key' => 'a2'])->assertOk();
        $this->assertSame(1, ContractTerm::query()->where('label', 'من الجوال')->count());
        $far = Company::create(['name_ar' => 'باء']);
        CompanyFeatures::set($this->owner, TermScope::FEATURE, (string) $far->id, true, 'تجربة');
        $this->getJson("$m/{$this->deal->id}", $this->bearer($this->mobileLogin($this->person([], $far))['access_token']))->assertNotFound();
    }
}
