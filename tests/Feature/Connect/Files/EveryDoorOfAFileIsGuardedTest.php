<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Files\Sentences;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * لمن يُفتح كلُّ بابٍ من أبواب الملفّات، وماذا يرى كلٌّ منهم. ملفُّ شركةٍ أخرى غيرُ موجود، ومن لا يحمل المفتاح `connect` لا يدخل،
 * وشركةٌ أُطفئت قدرتُها لا يُقرأ منها ملفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/FilesComeInFromAPageTest.php
 */
class EveryDoorOfAFileIsGuardedTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const TABLE = "Reference,Booked,Details,Paid out,Paid in\nR-1,13/03/2026,Rent from Noor,,500.250\nR-2,14/03/2026,Fee of the bank,1.500,\n";

    private const BANK = ['fin' => ['v' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]];

    private User $banker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-02 09:00:00');
        $this->banker = $this->who(self::BANK, ['banks' => ['iban' => 'hide']]);
        $this->confirmed();
    }

    /**
     * ما يُدخل حقائقَ إلى دفاتر الشركة أو يُخرجها يسأل من أنت: الحقُّ أوّلاً (٤٠٣ بلا سؤال)، ثم الهويّة، ثم الكتابة. وما كتبه
     * الشخصُ يعود معه. وما لا يغيّر حقيقةً (إحضارُ ملفٍّ والنظرُ فيه وتركُه) لا يسأل.
     */
    #[Test]
    public function taking_in_and_taking_back_ask_who_is_there_after_the_right_and_before_writing(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->sent($this->banker, $source, 'march.sta', self::mt940('2026-03-01', '0.000', '2026-03-31', '9.000', [['2026-03-13', '5.000', 'R-1']]));
        $page = route('sources.files.show', $import->id);
        $take = [route('sources.files.take', $import->id), ['digest' => $import->looked_digest, 'acknowledged' => ['does_not_fit'], 'because' => 'Seen with the bank.']];
        $undo = [route('sources.files.undo', $import->id), ['why' => 'It was the wrong account.']];

        foreach ([[$take, 'because', ConnectImport::LOOKED, ConnectImport::TAKEN], [$undo, 'why', ConnectImport::TAKEN, ConnectImport::UNDONE]] as [[$where, $sent], $typed, $before, $after]) {
            $this->confirmed(false);
            // من لا يقرأ البنكَ لا يُسأل عن هويّته عن شيءٍ ليس له
            $this->actingAs($this->insider)->post($where, $sent)->assertForbidden();
            $asked = $this->actingAs($this->banker)->post($where, $sent)->assertRedirectContains(route('stepup.show'));
            self::assertSame($before, $import->refresh()->state);
            $this->postJson($where, $sent)->assertStatus(428);
            self::assertSame($before, $import->refresh()->state);

            // أكّد فعاد إلى صفحته وفيها ما كتب، ويعيد الفعل
            $this->confirmed();
            $this->get((string) $asked->headers->get('Location'))->assertRedirect($page)->assertSessionHasInput($typed, $sent[$typed]);
            $this->get($page)->assertOk()->assertSee($sent[$typed]);
            $this->post($where, $sent)->assertSessionHasNoErrors();
            self::assertSame($after, $import->refresh()->state);
        }

        $this->confirmed(false);
        $other = $this->sent($this->banker, $source, 'april.csv', self::TABLE);
        $this->delete(route('sources.files.destroy', $other->id))->assertRedirect(route('sources.files.show', $other->id));
        self::assertSame(ConnectImport::LET_GO, $other->refresh()->state);
    }

    /** كلُّ مسارٍ مسمّىً `sources.files.*` هنا: ما أُضيف منها ولم يُذكر يُسقط الاختبار */
    #[Test]
    public function every_door_is_closed_to_another_company_to_whoever_has_no_right_and_where_the_company_is_off(): void
    {
        [$doors, $source, $import] = $this->doors();
        self::assertEqualsCanonicalizing(array_values(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), static fn (string $one): bool => str_starts_with($one, 'sources.files.'))), array_keys($doors));
        $before = $this->everything();

        $reads = $this->personWith(['v' => 1], [$this->ours], self::BANK);
        $elsewhere = $this->personWith(['v' => 1, 'connect' => 1], [$this->theirs], self::BANK);
        // ومن حُدّ بمشاريعَ أو بعملاءَ لا يرى ما هو على مستوى الشركة كلِّها، ولو أُعطي دورُه المفتاح. وحسابُ العميل لا يعرف أنّ هنا صفحات
        [$ofProjects, $ofClients, $client] = array_map(fn (): User => $this->personWith(['v' => 1, 'connect' => 1], [$this->ours], self::BANK), range(1, 3));
        $ofProjects->role->update(['scope' => 'proj']);
        $ofClients->update(['clients' => [(string) Str::uuid()]]);
        $client->update(['account_type' => 'client']);
        [$ofProjects, $ofClients, $client] = [$ofProjects->fresh(), $ofClients->fresh(), $client->fresh()];
        foreach ($doors as $name => $open) {
            foreach ([$reads, $ofProjects, $ofClients] as $person) $open($person)->assertForbidden();
            $open($client)->assertNotFound();
            self::assertContains($open($elsewhere)->getStatusCode(), $name === 'sources.files.template' ? [200] : [404], "{$name}: ملفُّ شركةٍ أخرى");
        }

        $this->turn($this->ours, false);
        $ofOne = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours], self::BANK);
        foreach ($doors as $name => $open) foreach ([$ofOne, $this->owner] as $person) {
            $status = $open($person)->getStatusCode();
            // للمالك شركاتٌ غيرُها مفعَّلة، فالجدولُ الفارغُ له
            self::assertContains($status, $name === 'sources.files.template' && $person->is($this->owner) ? [200] : [404], "{$name}: قدرةٌ مطفأة");
        }
        self::assertSame($before, $this->everything(), 'لم يتغيّر شيء');

        // ومن لا شركةَ مفعَّلةً له يُقال له ذلك، لا صفحةٌ فارغة
        $this->actingAs($ofOne)->get(route('sources.files.index'))->assertOk()->assertSee('غير مفعّلة لأيٍّ من شركاتك')->assertDontSee('إحضار ملف');
        $this->turn($this->ours, true);
        $this->actingAs($ofOne)->get(route('sources.files.show', $import->id))->assertOk();
        self::assertSame((string) $this->ours->id, (string) $source->company_id);
    }

    /** نُشرت الشيفرةُ ولم تُرحَّل القاعدة: يُقال ذلك عند كلِّ باب، ولا يظهر رابطٌ إليه، وتبقى الشاشاتُ التي حوله تعمل */
    #[Test]
    public function before_the_tables_are_there_every_door_says_so_and_nothing_around_it_breaks(): void
    {
        if (DB::getDriverName() !== 'sqlite') self::markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');

        [$doors, $source] = $this->doors();
        $to = e(route('sources.files.index'));
        $this->actingAs($this->owner)->get(route('connect.index', ['company' => $this->ours->id]))->assertOk()->assertSee($to, false);
        (require database_path('migrations/2027_01_05_000301_create_connect_import_tables.php'))->down();
        SchemaCache::flush();

        foreach ($doors as $name => $open) $open($this->owner)->assertForbidden()->assertSee('لم يُستكمل تحديث قاعدة البيانات');
        $this->get(route('connect.index', ['company' => $this->ours->id]))->assertOk()->assertSee('ملفات الشركة')->assertDontSee($to, false);
        self::assertSame(Covered::UNTOLD, app(TellsHowFarASourceGoes::class)->of((string) $this->ours->id, [(string) $source->id], 'movements')[(string) $source->id]->state);
        $this->artisan('hub:connect-files')->assertSuccessful();
    }

    /** ومن لا حقَّ له يُقال له ذلك قبل أن يُنظر في الرقم وفيما أرسله، ولا يعرف منهما شيئاً */
    #[Test]
    public function the_right_is_looked_at_before_the_number_and_before_what_was_sent(): void
    {
        $import = $this->bring($this->fileSource($this->ours), 'march.csv', self::TABLE);
        $reads = $this->personWith(['v' => 1], [$this->ours], self::BANK);
        $elsewhere = $this->personWith(['v' => 1, 'connect' => 1], [$this->theirs], self::BANK);
        $wrong = ['headings_at' => 'x', 'name' => ['x'], 'digest' => ['x'], 'why' => ['x'], 'company' => ['x']];

        foreach (['show' => 'get', 'destroy' => 'delete', 'look' => 'post', 'shape' => 'post', 'take' => 'post', 'undo' => 'post', 'shapes.end' => 'delete'] as $door => $how) {
            foreach (['no-such', '9999', (string) $import->id] as $number) {
                $where = route('sources.files.' . $door, $number);
                $this->actingAs($reads)->{$how}($where, $wrong)->assertForbidden();
                $this->actingAs($elsewhere)->{$how}($where, $wrong)->assertNotFound();
            }
            $this->actingAs($this->owner)->{$how}(route('sources.files.' . $door, 'no-such'), ['company' => $this->ours->id])->assertNotFound();
        }
    }

    /** ومن شاشة «الموصلات» يصل من يحضر الملفّاتِ إلى ملفّات المصدر، ومن يرى الشاشةَ وحدَها لا يُعرض عليه بابٌ مغلق */
    #[Test]
    public function the_screen_of_sources_leads_to_the_files_of_a_source_for_whoever_may_bring_them(): void
    {
        $source = $this->fileSource($this->ours);
        $this->bring($source, 'march.csv', self::TABLE);
        $this->fileSource($this->theirs, name: 'Of another company');
        $to = static fn (array $more): string => e(route('sources.files.index', $more));
        $one = $to(['company' => (string) $this->ours->id, 'source' => (string) $source->id]);

        $page = $this->actingAs($this->insider)->get(route('connect.index', ['company' => $this->ours->id]))->assertOk()->assertSee('ملفات هذا المصدر')->assertSee($one, false);
        self::assertStringNotContainsString((string) $this->theirs->id, (string) $page->getContent());
        $this->get(html_entity_decode($one))->assertOk()->assertSee('march.csv');
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]))->get(route('connect.index', ['company' => $this->ours->id]))->assertOk()->assertSee('ملفات الشركة')->assertDontSee(route('sources.files.index'), false);

        // ولعدّة مصادر رابطٌ واحدٌ إلى ملفّات الشركة، وفيها يُختار أيُّها
        $this->fileSource($this->ours, 'store', 'Invented shop');
        $this->actingAs($this->insider)->get(route('connect.index', ['company' => $this->ours->id]))->assertOk()->assertSee('ملفات هذه المصادر')->assertSee('href="' . $to(['company' => (string) $this->ours->id]) . '"', false)->assertDontSee($one, false);
    }

    #[Test]
    public function a_file_belongs_to_its_company_and_what_it_holds_to_those_who_may_see_it(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->sent($this->banker, $source, 'march.sta', self::mt940('2026-03-01', '100.000', '2026-03-31', '600.250', [['2026-03-13', '500.250', 'R-1']]));
        self::assertNotNull($import->looked_digest);

        // مصدرُ شركةٍ لا يُعرف في غيرها، ولو كان الشخصُ في كلتيهما
        $this->actingAs($this->banker)->get(route('sources.files.index', ['company' => $this->ownBooks->id]))->assertOk()->assertDontSee('march.sta')->assertDontSee('Invented account');
        $this->post(route('sources.files.bring'), ['company' => $this->ownBooks->id, 'source' => $source->id, 'file' => UploadedFile::fake()->createWithContent('a.csv', self::TABLE)])->assertSessionHasErrors(['source' => Sentences::problem('source_unknown')]);
        $this->get(route('sources.files.index', ['company' => $this->ownBooks->id, 'source' => $source->id]))->assertNotFound();
        self::assertSame(1, ConnectImport::query()->count());

        // من يحضر الملفّات ولا يقرأ حساباتِ البنك يعرف أنّ ملفّاً جاء، ولا يعرف ما فيه
        $page = $this->actingAs($this->insider)->get(route('sources.files.show', $import->id))->assertOk()->assertSee('march.sta')->assertSee('لا يمكنك رؤية ما فيه');
        $f = $page->viewData('f');
        self::assertSame([false, null, null, [], [], [], null, null, null, null], [$f['may_read'], $f['digest'], $f['sample'], $f['statements'], $f['findings'], $f['accounts'], $f['table'], $f['from'], $f['account'], $f['because']]);
        foreach (['500.250', '600.250', '0300', '2026-03-13', route('sources.files.take', $import->id)] as $hidden) $page->assertDontSee($hidden, false);
        $this->post(route('sources.files.take', $import->id), ['digest' => $import->looked_digest])->assertForbidden();
        self::assertSame(0, DB::table('fabric_movements')->count());

        $this->takeFile($import);
        $this->post(route('sources.files.undo', $import->id), ['why' => 'Because of the wrong bank.'])->assertForbidden();
        self::assertSame(ConnectImport::TAKEN, $import->refresh()->state);
    }

    #[Test]
    public function the_lines_of_a_table_are_for_whoever_brought_it_and_those_who_may_read_everything_in_it(): void
    {
        $import = $this->sent($this->insider, $this->fileSource($this->ours), 'march.csv', self::TABLE);
        $show = route('sources.files.show', $import->id);
        $this->actingAs($this->insider)->get($show)->assertOk()->assertSee('Rent from Noor');
        $look = route('sources.files.look', $import->id);

        // لا حقُّ الإحضار، ولا حقُّ البيع، ولا حقُّ البنك بلا ما كتبه البنك يفتحها. وطلبُ فحصٍ آخرَ باسمٍ آخرَ لا يفتحها
        foreach ([[[], []], [['fin' => ['v' => 1]], []], [self::BANK, ['banks' => ['iban' => 'hide']]]] as [$more, $rules]) {
            $reader = $this->who($more, $rules);
            foreach ([[$look, ['kind' => 'bank']], [$look, ['kind' => 'orders']], [route('sources.files.shape', $import->id), ['name' => 'Taken for sales', 'whole' => '1', 'means' => [['key']]]]] as [$where, $sent]) {
                $this->actingAs($reader)->post($where, $sent)->assertSessionHasErrors(['columns' => Sentences::problem('not_theirs_to_explain')]);
            }
            $page = $this->get($show . '?columns=1')->assertOk()->assertDontSee('Rent from Noor')->assertDontSee('R-1')->assertDontSee($look, false);
            self::assertSame([null, null, [], false, false], [$page->viewData('f')['table'], $page->viewData('f')['columns'], $page->viewData('f')['asked'], $page->viewData('f')['may']['explain'], $page->viewData('f')['may']['say']]);
        }

        // من يقرأ البنكَ كلَّه يقول ما الجدول، ومن أحضره يبقى يراه بعدها
        $reads = $this->who(self::BANK);
        $this->actingAs($reads)->post($look, ['kind' => 'bank'])->assertSessionHasNoErrors();
        $this->get($show)->assertSee('Rent from Noor');
        self::assertSame((string) $reads->id, (string) $import->refresh()->looked_by);
        $this->actingAs($this->insider)->get($show)->assertSee('Rent from Noor');

        // جدولٌ لم يقل أحدٌ عمّ هو قد يكون فيه أيُّ شيء، فيلزم من يراه كلُّ ما قد يقوله جدول
        $any = $this->sent($this->insider, $this->fileSource($this->ours, 'table', 'Invented list'), 'list.csv', "Alpha,Beta\none,two\n");
        self::assertNull($any->dataset);
        $this->actingAs($reads)->post(route('sources.files.look', $any->id), ['kind' => 'bank'])->assertSessionHasErrors(['columns' => Sentences::problem('not_theirs_to_explain')]);
        self::assertNull($this->get(route('sources.files.show', $any->id))->assertOk()->viewData('f')['table']);
        self::assertSame([['one', 'two']], $this->actingAs($this->owner)->get(route('sources.files.show', $any->id))->assertOk()->viewData('f')['table']['rows']);
    }

    #[Test]
    public function whoever_may_not_see_the_bank_sees_a_statement_without_its_account_and_its_days(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '0.000', '2026-01-31', '0.000', [['2026-01-05', '5.000', 'J1'], ['2026-01-06', '-5.000', 'J2']])));
        $import = $this->takeFile($this->bring($source, 'march.sta', self::mt940('2026-03-01', '0.000', '2026-03-31', '5.000', [['2026-03-05', '5.000', 'A1']])));
        $told = function (User $by) use ($import): array {
            $list = $this->actingAs($by)->get(route('sources.files.index', ['company' => $this->ours->id]))->assertOk()->viewData('f');
            $one = $this->get(route('sources.files.show', $import->id))->assertOk()->viewData('f');

            return [...array_map(static fn (array $its): array => [$its['account'], $its['from'], $its['to']], [$list['files'][0], $one]), $list['sources'][0]['covered_to'], $list['sources'][0]['has_files'], count($list['sources'][0]['missing'])];
        };

        $itsOwn = ['0300', '2026-03-05', '2026-03-31'];
        self::assertSame([$itsOwn, $itsOwn, '2026-03-31', true, 1], $told($this->banker));
        self::assertSame([[null, null, null], [null, null, null], null, true, 0], $told($this->insider));
    }

    /** ومن له الشركتان لا يُنهي معنى أعمدةِ إحداهما باسم الأخرى */
    #[Test]
    public function what_the_columns_of_a_table_mean_is_ended_only_in_its_own_company(): void
    {
        $this->readAsProposed($this->bring($this->fileSource($this->ours), 'march.csv', self::TABLE), ['days' => 'dmy', 'amounts' => 'point']);
        $shape = ConnectMapping::query()->sole();
        $end = fn (string $company): TestResponse => $this->actingAs($this->banker)->delete(route('sources.files.shapes.end', $shape->id), ['company' => $company]);

        $this->get(route('sources.files.index', ['company' => $this->ownBooks->id]))->assertRedirect();
        $this->actingAs($this->banker)->get(route('sources.files.index', ['company' => $this->ownBooks->id]))->assertOk()->assertDontSee($shape->name);
        $end((string) $this->ownBooks->id)->assertNotFound();
        self::assertNull($shape->refresh()->ended_at);

        $end((string) $this->ours->id)->assertRedirect(route('sources.files.index', ['company' => $this->ours->id]))->assertSessionHas('ok');
        self::assertNotNull($shape->refresh()->ended_at);
        $end((string) $this->ours->id)->assertRedirect();
        self::assertSame(1, \App\Models\AuditEntry::query()->where('action', \App\Support\Connect\Files\ShapeDesk::AUDIT_ENDED)->count());
    }

    /** ما أُضيف إلى الصفحة لا يصير استعلاماً لكلِّ ملفّ */
    #[Test]
    public function the_list_asks_as_much_for_one_file_as_for_many(): void
    {
        $source = $this->fileSource($this->ours);
        $ask = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->banker)->get(route('sources.files.index', ['company' => $this->ours->id]))->assertOk();
            $many = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $many;
        };
        $day = static fn (int $at): string => self::mt940("2026-03-0{$at}", '0.000', "2026-03-0{$at}", '5.000', [["2026-03-0{$at}", '5.000', 'A' . $at]], number: (string) $at);
        $this->bring($source, '1.sta', $day(1));
        $ask();
        $one = $ask();
        foreach (range(2, 6) as $at) $this->bring($source, "{$at}.sta", $day($at));
        self::assertSame($one, $ask());
    }

    /** مصدرٌ من حسابٍ يُسحب ليس من مصادر الملفّات، ولا يُحضر إليه ملفّ */
    #[Test]
    public function a_source_that_is_read_by_itself_takes_no_file(): void
    {
        $shop = $this->giveSource($this->accountOf($this->ours), $this->ours);
        self::assertNotSame(ConnectAccount::FILE, $shop->account->origin);
        $this->actingAs($this->owner)->post(route('sources.files.bring'), ['company' => $this->ours->id, 'source' => $shop->id, 'file' => UploadedFile::fake()->createWithContent('a.csv', self::TABLE)])->assertSessionHasErrors(['source' => Sentences::problem('source_unknown')]);
        $this->get(route('sources.files.index', ['company' => $this->ours->id, 'source' => $shop->id]))->assertNotFound();
        self::assertSame(0, ConnectImport::query()->count());
    }

    /** @return array{array<string, \Closure(User): TestResponse>, ConnectSource, ConnectImport} كلُّ بابٍ بما يُنجز عملَه لمن يملكه */
    private function doors(): array
    {
        $source = $this->fileSource($this->ours);
        $import = $this->readAsProposed($this->bring($source, 'march.csv', self::TABLE), ['days' => 'dmy', 'amounts' => 'point']);
        $taken = $this->takeFile($this->bring($source, 'april.sta', self::mt940('2026-03-01', '0.000', '2026-03-31', '5.000', [['2026-03-05', '5.000', 'A1']])));
        $company = (string) $this->ours->id;
        $shape = (int) ConnectMapping::query()->sole()->id;
        $as = fn (User $by): static => $this->actingAs($by);

        return [[
            'sources.files.index' => fn (User $by): TestResponse => $as($by)->get(route('sources.files.index', ['company' => $company])),
            'sources.files.template' => fn (User $by): TestResponse => $as($by)->get(route('sources.files.template', ['kind' => 'bank'])),
            'sources.files.bring' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.bring'), ['company' => $company, 'source' => $source->id, 'file' => UploadedFile::fake()->createWithContent('b.csv', self::TABLE)]),
            'sources.files.sources.open' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.sources.open'), ['company' => $company, 'kind' => 'table', 'name' => 'Another', 'zone' => 'UTC']),
            'sources.files.shapes.end' => fn (User $by): TestResponse => $as($by)->delete(route('sources.files.shapes.end', $shape), ['company' => $company]),
            'sources.files.show' => fn (User $by): TestResponse => $as($by)->get(route('sources.files.show', $import->id)),
            'sources.files.look' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.look', $import->id), ['kind' => 'orders']),
            'sources.files.shape' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.shape', $import->id), ['whole' => '1']),
            'sources.files.take' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.take', $import->id), ['digest' => $import->looked_digest]),
            'sources.files.undo' => fn (User $by): TestResponse => $as($by)->post(route('sources.files.undo', $taken->id), ['why' => 'The wrong file.']),
            'sources.files.destroy' => fn (User $by): TestResponse => $as($by)->delete(route('sources.files.destroy', $import->id)),
        ], $source, $import];
    }

    /** @return array<string, mixed> ما قد يغيّره بابٌ منها */
    private function everything(): array
    {
        return [
            'imports' => ConnectImport::query()->orderBy('id')->get(['id', 'state', 'kind', 'looked_digest', 'turn'])->toArray(), 'shapes' => ConnectMapping::query()->orderBy('id')->pluck('live', 'id')->all(),
            'sources' => ConnectSource::query()->count(), 'movements' => DB::table('fabric_movements')->whereNull('gone_at')->count(),
        ];
    }

    /**
     * @param  array<string, array<string, int>>  $more  ما يحمله فوق `connect`
     * @param  array<string, array<string, string>>  $rules  حقولٌ محجوبة
     */
    private function who(array $more = [], array $rules = []): User
    {
        $person = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours, $this->ownBooks, $this->twoBooks], $more);
        if ($rules !== []) $person->role?->update(['field_rules' => $rules]);

        return $person->refresh();
    }

    private function sent(User $by, ConnectSource $source, string $name, string $contents): ConnectImport
    {
        $last = (int) ConnectImport::query()->max('id');
        $this->actingAs($by)->post(route('sources.files.bring'), ['company' => $source->company_id, 'source' => $source->id, 'file' => UploadedFile::fake()->createWithContent($name, $contents)])->assertSessionHasNoErrors();

        return ConnectImport::query()->where('id', '>', $last)->sole();
    }
}
