<?php

namespace Tests\Feature\Duties;

use App\Models\Attachment;
use App\Models\ComplianceItem;
use App\Models\Document;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Duties\Proof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** صفحةُ السجلّ تُفتح بعددِ استعلاماتٍ لا يتبع عددَ أدلّته، ولكلِّ ملفٍّ حكمُه كما لو سُئل عنه وحدَه */
class ProofQueriesTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth;

    private const ALL = ['compliance' => ['v' => 1, 'e' => 1, 'attach' => 1], 'files' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    /** ملفّاتٌ على السجلّ ووثائقُ في الأرشيف، كلٌّ منها دليلٌ عليه */
    private function proofs(ComplianceItem $d, User $by, int $files, int $records): void
    {
        foreach (range(1, $files) as $i) {
            Storage::disk('local')->put($path = 'hub/' . Str::random(8) . '.pdf', '%PDF');
            $a = Attachment::create(['module' => 'compliance', 'record_id' => $d->id, 'path' => $path, 'original_name' => "ملف {$i}.pdf", 'mime' => 'application/pdf', 'size' => 4, 'disk' => 'local', 'checksum' => hash('sha256', '%PDF'), 'uploaded_by' => $by->id, 'issued_at' => '2027-01-01']);
            $this->link($d, $by, Evidence::FILE, 'attachments', (string) $a->id, $a->checksum);
        }
        foreach (range(1, $records) as $i) $this->link($d, $by, 'record', 'files', (string) Document::create(['name' => "وثيقة {$i}", 'company_id' => $this->co->id, 'issue_date' => '2027-01-01', 'expiry' => '2028-01-01', 'doc_status' => 'ساري'])->id);
    }

    private function link(ComplianceItem $d, User $by, string $kind, string $module, string $id, ?string $value = null): void
    {
        EvidenceLink::create(['module' => 'compliance', 'record_id' => $d->id, 'role' => 'supports', 'kind' => $kind, 'source_module' => $module, 'source_id' => $id, 'source_value' => $value, 'added_by' => $by->id, 'digest' => Str::random(40)]);
    }

    public function test_the_record_page_opens_with_the_same_queries_however_many_proofs(): void
    {
        $u = $this->person(self::ALL);
        [$few, $many] = [$this->duty(), $this->duty()];
        $this->proofs($few, $u, 2, 2);
        $this->proofs($many, $u, 20, 20);
        $token = $this->mobileLogin($u)['access_token'];
        $count = function (string $url, int $rows, bool $mobile) use ($u, $token): int {
            $this->app['auth']->forgetGuards();
            DocumentPolicy::forget();
            if ($mobile) $this->withHeaders($this->bearer($token));
            else $this->flushHeaders()->actingAs($u);
            $n = 0;
            $on = true;
            DB::listen(function () use (&$n, &$on) {
                if ($on) $n++;
            });
            $r = $this->get($url)->assertOk();
            $on = false;
            $mobile ? $r->assertJsonCount($rows, 'data.evidence') : $this->assertSame($rows, substr_count((string) $r->getContent(), 'name="evidence"'));

            return $n;
        };
        foreach ([true, false] as $mobile) {
            $at = fn (ComplianceItem $d) => $mobile ? '/api/mobile/v1/ops/compliance/compliance/' . $d->id : route('m.show', ['compliance', $d->id]);
            $count($at($few), 4, $mobile);
            $four = $count($at($few), 4, $mobile);
            $this->assertLessThanOrEqual($four + 2, $forty = $count($at($many), 40, $mobile), ($mobile ? 'الجوال' : 'الويب') . ": {$four} ثم {$forty}");
        }
    }

    public function test_each_file_is_judged_as_if_asked_alone(): void
    {
        [$u, $by] = [$this->person(self::ALL), $this->person(self::ALL)];
        $d = $this->duty();
        $this->proofs($d, $by, 5, 1);
        $far = ComplianceItem::create(['title' => 'لشركةٍ أخرى', 'kind' => 'ضريبة', 'company_id' => $this->other->id, 'status' => 'مطلوب إجراء', 'due' => '2027-06-30']);
        $files = Attachment::query()->orderBy('original_name')->get()->values();
        // مباح، وممنوعٌ عليه بقاعدة، ومحذوف، ومنقولٌ إلى سجلٍّ لا يراه، وعلى حقلٍ محجوب
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $files[1]->id, 'principal_type' => 'user', 'principal_id' => $u->id, 'effect' => 'deny', 'action' => '*', 'created_at' => now(), 'updated_at' => now()]);
        $files[2]->delete();
        $files[3]->forceFill(['record_id' => $far->id])->save();
        $files[4]->forceFill(['field' => 'notes'])->save();
        $u->role->forceFill(['field_rules' => ['compliance' => ['notes' => 'hide']]])->save();
        DocumentPolicy::forget();
        $u = $u->fresh();
        $all = Proof::read($u, 'compliance', $d);
        // والمحذوفُ يُسمّى ولا يُفتح
        $this->assertTrue($all['withheld']);
        $this->assertSame([hub_mod('files')['label'] . ': وثيقة 1' => true, 'ملف 1.pdf' => true, 'ملف 3.pdf' => false], $all['rows']->mapWithKeys(fn ($e) => [$e['label'] => $e['link'] !== null])->sortKeys()->all());
        $this->assertFalse(Evidence::read($this->owner, 'compliance', (string) $d->id)['withheld']);
        // وما حُجب لا يُنظر إليه، ومن أسنده يسحبه ولو لم يملك التعديل
        $adds = $this->person(['compliance' => ['v' => 1, 'attach' => 1], 'files' => ['v' => 1]]);
        $this->assertSame([false], Proof::read($adds, 'compliance', $d)['rows']->pluck('can_withdraw')->unique()->values()->all());
        EvidenceLink::query()->update(['added_by' => $adds->id]);
        $this->assertSame([true], Proof::read($adds, 'compliance', $d)['rows']->pluck('can_withdraw')->unique()->values()->all());
        $this->assertSame([false], Proof::read($this->person(['compliance' => ['v' => 1], 'files' => ['v' => 1]]), 'compliance', $d)['rows']->pluck('can_withdraw')->unique()->values()->all());
    }
}
