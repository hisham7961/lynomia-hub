<?php

namespace Tests\Feature\Law;

use App\Support\Law\EntityDesk;
use App\Support\Law\Hands;
use App\Support\Law\LinkDesk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** هويّةٌ لا يُعرف من كتبها كما هي الآن: يُقال ذلك لمن يتحقّق من الربط، ولا يُسكت عنه */
class UnknownWriterTest extends TestCase
{
    use LawFixture;

    private const SAYS = 'لا يُعرف من كتب';

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->confirmed($this->owner);
    }

    protected function tearDown(): void
    {
        if ($this->file !== '') @unlink($this->file);
        parent::tearDown();
    }

    private function written(): \App\Models\LegalEntity
    {
        return $this->unasked(fn () => EntityDesk::create($this->owner, ['kind' => 'registered', 'name_ar' => 'شركة الواحة للتجارة', 'country' => 'KW', 'form' => 'ذ.م.م', 'registration_no' => '448812', 'another' => 1]));
    }

    private function backup(): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $this->file = storage_path('app/backups/law-' . Str::random(8) . '.json'));
    }

    /** @param list<string> $who */
    private function assertUnknown(array $who, \App\Models\LegalEntity $e, \App\Models\LegalEntityCompany $l): void
    {
        $this->assertSame($who, Hands::unknown($l->fresh()));
        $r = $this->actingAs($this->owner)->get(route('law.entity', $e->id))->assertOk();
        $who === [] ? $r->assertDontSee(self::SAYS) : $r->assertSee(self::SAYS);
        app('auth')->forgetGuards();
        $this->assertSame($who, $this->phone($this->owner)->getJson('/api/mobile/v1/ops/law/entities/' . $e->id)->assertOk()->json('data.waiting.0.unknown'));
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($this->owner);
    }

    public function test_what_people_wrote_here_is_known(): void
    {
        $l = LinkDesk::propose($this->owner, $e = $this->written(), (string) $this->co->id, null, false);
        $this->assertUnknown([], $e, $l);
        $this->co->update(['reg_no' => '448813']);
        $this->unasked(fn () => EntityDesk::update($this->owner, $e, ['registration_no' => '448813', 'another' => 1], null, 'الرقمُ ناقص'));
        $this->assertUnknown([], $e, $l);
    }

    public function test_an_entity_written_before_its_writer_was_kept_stays_unknown_after_a_partial_change(): void
    {
        $l = LinkDesk::propose($this->owner, $e = $this->entity(), (string) $this->co->id, null, false);
        $this->assertUnknown(['entity'], $e, $l);
        $this->unasked(fn () => EntityDesk::update($this->owner, $e, ['form' => 'ش.م.ك', 'another' => 1], null, 'الشكلُ خطأ'));
        $this->assertUnknown(['entity'], $e, $l);
    }

    public function test_an_identity_a_backup_brought_back_over_the_companys_is_said(): void
    {
        $e = $this->written();
        $this->backup();
        $this->co->update(['reg_no' => '777001']);
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id, null, false);
        $this->assertUnknown([], $e, $l);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]), Artisan::output());
        $this->assertSame('448812', (string) $this->co->fresh()->reg_no);
        $this->assertUnknown(['company'], $e, $l);
    }

    public function test_an_identity_a_file_imported_over_the_entity_is_said(): void
    {
        $e = $this->written();
        $l = LinkDesk::propose($this->owner, $e, (string) $this->co->id, null, false);
        $this->backup();
        // الملفُّ نفسُه بلا تغييرٍ يعيد الكاتبَ مع ما كتب
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]), Artisan::output());
        $this->assertUnknown([], $e, $l);
        DB::table('legal_entities')->where('id', $e->id)->update(['registration_no' => '999111']);
        $this->assertUnknown(['entity'], $e, $l);
    }

    public function test_a_row_changed_by_no_one_is_said_and_does_not_shut_the_door(): void
    {
        $l = LinkDesk::propose($this->owner, $e = $this->written(), (string) $this->co->id, null, false);
        DB::table('companies')->where('id', $this->co->id)->update(['name_ar' => 'اسمٌ آخر']);
        $this->assertUnknown(['company'], $e, $l);
        $this->assertNull(LinkDesk::unverifiable($this->person(self::WRITE), $l->fresh()));
    }
}
