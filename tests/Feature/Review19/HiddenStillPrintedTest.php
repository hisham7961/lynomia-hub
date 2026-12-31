<?php

namespace Tests\Feature\Review19;

use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Engagement;
use App\Models\FinDocument;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Project;
use App\Models\ReportDigest;
use App\Models\Role;
use App\Models\User;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** شاشاتٌ تطبع الحقلَ المحجوب، وقد استثناها الحارسُ الدائم بحجّة أنّ العنوان لا يُحجب أو أنّ البوّابة أعمدةٌ ثابتة */
class HiddenStillPrintedTest extends TestCase
{
    use MasksReader;
    use \Tests\Feature\Mobile\InteractsWithMobileAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function digest(): Project
    {
        $p = Project::create(['name' => 'مشروع الصقر']);
        ReportDigest::create(['project_id' => $p->id, 'sections' => ['overview' => 'نظرة'], 'members' => [], 'reports_count' => 1, 'status' => 'ok', 'generated_at' => now()]);

        return $p;
    }

    public function test_قائمة_تقارير_المشاريع_تطبع_اسم_المشروع_المحجوب(): void
    {
        $p = $this->digest();
        $u = $this->reader(['projects' => ['name']]);
        $this->assertShows($this->seenBy($u, "/m/projects/{$p->id}"), ['مشروع الصقر'], [], 'صفحةُ المشروع');
        $this->assertShows($this->seenBy($u, '/reports/projects'), ['مشروع الصقر'], [], '/reports/projects');
    }

    public function test_صفحة_ملخص_المشروع_تطبع_اسمه_المحجوب(): void
    {
        $p = $this->digest();
        $this->assertShows($this->seenBy($this->reader(['projects' => ['name']]), "/reports/projects/{$p->id}"), ['مشروع الصقر'], [], '/reports/projects/{id}');
    }

    public function test_بوابة_العميل_تطبع_إجمالي_الفاتورة_المحجوب_عن_دوره(): void
    {
        $c = Client::create(['name' => 'شركة ألف', 'stage' => 'عميل حالي']);
        $f = FinDocument::create(['doc_no' => 'INV-1', 'kind' => 'فاتورة مبيعات', 'state' => 'مرسلة', 'client_id' => $c->id, 'partner' => 'شركة ألف', 'date' => now()->toDateString(), 'total' => 987654.321, 'currency' => 'د.ك']);
        $role = Role::create(['name' => 'عميل', 'scope' => 'all', 'flags' => [], 'matrix' => [], 'field_rules' => ['fin' => ['total' => 'hide']]]);
        $u = User::create(['name' => 'حساب عميل', 'email' => 'c@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
        ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        $this->assertSame('hide', hub_field_mode($u->fresh(), 'fin', 'total'));
        $this->assertShows($this->seenBy($u->fresh(), '/portal/invoices/' . $f->id), ['987,654.321', '987,654.32'], [], 'فاتورةُ البوّابة');
    }

    /** كلُّ عمودٍ تعرضه البوّابة: يُحجب فلا يظهر، ولا يُحجب فيظهر — ويباً وجوّالاً */
    public function test_بوابة_العميل_لا_تطبع_حقلاً_محجوباً_في_أي_باب(): void
    {
        $c = Client::create(['name' => 'منشأةُ ياقوت', 'stage' => 'عميل حالي']);
        $e = \App\Models\Engagement::create(['name' => 'ارتباطُ زبرجد', 'type' => 'نوعُ عقيق', 'status' => 'حالُ مرجان', 'renewal' => '2031-01-11', 'client_note' => 'كلمةُ لازورد', 'client_id' => $c->id]);
        $p = Project::create(['name' => 'مشروعُ فيروز', 'status' => 'حالُ كهرمان', 'priority' => 'أولويةُ جزع', 'progress' => 37, 'start_date' => '2031-02-12', 'launch_exp' => '2031-03-13',
            'launch_act' => '2031-04-14', 'description' => 'وصفُ زمرّد', 'client_id' => $c->id, 'engagement_id' => $e->id]);
        $d = \App\Models\Document::create(['name' => 'وثيقةُ ماس', 'cat' => 'صنفُ لؤلؤ', 'doc_no' => 'DOC-7741', 'issue_date' => '2031-05-15', 'expiry' => '2031-06-16', 'description' => 'شرحُ توباز', 'audience' => 'client', 'client_id' => $c->id]);
        $f = FinDocument::create(['doc_no' => 'INV-5519', 'kind' => 'فاتورة مبيعات', 'state' => 'حالُ عنبر', 'client_id' => $c->id, 'date' => '2031-07-17', 'due' => '2031-08-18', 'total' => 987654.321, 'paid' => 123456.789, 'currency' => 'د.ك']);
        $t = \App\Models\Ticket::create(['subject' => 'عطلُ أوبال', 'body' => 'نصُّ جمشت', 'status' => 'حالُ سبج', 'priority' => 'أولويةُ يشم', 'client_id' => $c->id, 'project_id' => $p->id]);
        $says = [
            'clients' => ['name' => ['منشأةُ ياقوت']],
            'engagements' => ['name' => ['ارتباطُ زبرجد'], 'type' => ['نوعُ عقيق'], 'status' => ['حالُ مرجان'], 'renewal' => ['2031-01-11'], 'client_note' => ['كلمةُ لازورد']],
            'projects' => ['name' => ['مشروعُ فيروز'], 'status' => ['حالُ كهرمان'], 'priority' => ['أولويةُ جزع'], 'progress' => ['37٪', '--w:37', '"progress":37'], 'start_date' => ['2031-02-12'],
                'launch_exp' => ['2031-03-13'], 'launch_act' => ['2031-04-14'], 'description' => ['وصفُ زمرّد']],
            'files' => ['name' => ['وثيقةُ ماس'], 'cat' => ['صنفُ لؤلؤ'], 'doc_no' => ['DOC-7741'], 'issue_date' => ['2031-05-15'], 'expiry' => ['2031-06-16'], 'description' => ['شرحُ توباز']],
            'fin' => ['doc_no' => ['INV-5519'], 'state' => ['حالُ عنبر'], 'date' => ['2031-07-17'], 'due' => ['2031-08-18'], 'total' => ['987,654.321', '987654.321'], 'paid' => ['123,456.789', '123456.789']],
            'tickets' => ['subject' => ['عطلُ أوبال'], 'body' => ['نصُّ جمشت'], 'status' => ['حالُ سبج'], 'priority' => ['أولويةُ يشم']],
        ];
        $doors = ['/portal', '/portal/engagements', '/portal/projects', "/portal/projects/{$p->id}", '/portal/documents', "/portal/documents/{$d->id}", '/portal/invoices', "/portal/invoices/{$f->id}",
            '/portal/tickets', "/portal/tickets/{$t->id}", '/portal/tickets/new'];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $r) {
            if (preg_match('~^mobile\\.portal\\.(?!conversations|documents\\.(?!index|show))~', (string) $r->getName()) && in_array('GET', $r->methods(), true)) {
                $m = explode('.', (string) $r->getName())[2];
                $doors[] = '/' . str_replace('{id}', (string) (['projects' => $p, 'documents' => $d, 'invoices' => $f, 'tickets' => $t][$m] ?? $c)->id, $r->uri());
            }
        }
        $read = function (array $rules) use ($c, $doors): string {
            $role = Role::create(['name' => 'عميل', 'scope' => 'all', 'flags' => [], 'matrix' => [], 'field_rules' => $rules]);
            $u = User::create(['name' => 'حساب عميل', 'email' => uniqid('c') . '@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'account_type' => 'client', 'password_changed_at' => now()]);
            ClientMembership::create(['client_id' => $c->id, 'user_id' => $u->id, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
            $u = $u->fresh();
            \Illuminate\Support\Facades\Cache::flush();
            $head = $this->bearer($this->mobileLogin($u)['access_token']);
            $out = '';
            foreach ($doors as $door) {
                $api = str_starts_with($door, '/api/');
                $r = $api ? $this->getJson($door, $head) : $this->actingAs($u)->get($door);
                $this->assertSame(200, $r->getStatusCode(), $door);
                $out .= "\n[$door] " . ($api ? json_encode($r->json(), JSON_UNESCAPED_UNICODE) : $r->getContent());
            }

            return $out;
        };
        $open = $read([]);
        foreach ($says as $m => $cols) {
            foreach ($cols as $col => $values) {
                $key = (string) (collect(hub_mod($m)['fields'])->first(fn ($x) => ($x['col'] ?? $x['key']) === $col)['key'] ?? '');
                $this->assertNotSame('', $key, "$m.$col");
                $this->assertTrue(collect($values)->contains(fn ($v) => str_contains($open, $v)), "$m.$col لا يظهر أصلاً، فلا يقول الاختبارُ شيئاً");
                $this->assertShows($read([$m => [$key => 'hide']]), $values, [], "$m.$key");
            }
        }
    }

    public function test_صفحة_القيد_تطبع_كود_الحساب_المحجوب(): void
    {
        $a = LedgerAccount::create(['name' => 'الصندوق', 'code' => 'ACC-77123', 'type' => 'أصول']);
        $e = JournalEntry::create(['doc_no' => 'JE-1', 'date' => now()->toDateString(), 'state' => 'مسودة']);
        JournalLine::create(['entry_id' => $e->id, 'acc_id' => $a->id, 'debit' => 5, 'credit' => 0]);
        $u = $this->reader(['accounts2' => ['code']]);
        $this->assertShows($this->seenBy($u, "/m/accounts2/{$a->id}"), ['ACC-77123'], [], 'صفحةُ الحساب');
        $this->assertShows($this->seenBy($this->owner, "/m/entries/{$e->id}"), [], ['ACC-77123'], 'القيدُ للمالك');
        $this->assertShows($this->seenBy($u, "/m/entries/{$e->id}"), ['ACC-77123'], [], '/m/entries/{id}');
    }

    /** «من —» يقول: بلا بداية. والبدايةُ مسجَّلةٌ ومحجوبة، والنهايةُ بجوارها تقول ذلك */
    public function test_وجه_الارتباط_يقول_بلا_بداية_وهي_محجوبة(): void
    {
        $g = Engagement::create(['name' => 'ارتباط', 'status' => 'نشط', 'date_start' => '2026-03-04', 'date_end' => '2027-03-04']);
        $keys = collect(hub_mod('engagements')['fields'])->whereIn('col', ['date_start', 'date_end'])->pluck('key')->all();
        $this->assertCount(2, $keys);
        $html = preg_replace('/(<[^>]+>|\s)+/', ' ', $this->seenBy($this->reader(['engagements' => $keys]), "/m/engagements/{$g->id}"));
        $this->assertStringContainsString('إلى محجوب عن دورك', $html);
        $this->assertFalse(mb_strpos($html, 'من — إلى'), 'بدايةٌ محجوبةٌ كُتبت «—» كأنّها غيرُ مسجَّلة');
    }
}
