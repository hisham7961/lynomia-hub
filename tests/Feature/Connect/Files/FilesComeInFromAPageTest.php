<?php

namespace Tests\Feature\Connect\Files;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Files\FileSources;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\Kinds\Template;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\ShapeDesk;
use App\Support\Connect\Files\Takes;
use App\Support\Security\Scanning\FileScanner;
use App\Support\Security\Scanning\ScanVerdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\Concerns\FillsAForm;
use Tests\TestCase;

/**
 * ما يفعله شخصٌ على صفحة الملفّات: يحضر ملفّاً، ويرى ما فيه، ويقول ما تعنيه أعمدتُه، ويُدخله، ويسترجعه. وكلُّ استمارةٍ تُرسَل كما
 * تعرضها صفحتُها.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/FilesComeInFromAPageTest.php
 */
class FilesComeInFromAPageTest extends TestCase
{
    use FilesWorld;
    use FillsAForm;
    use RefreshDatabase;

    private const TABLE = "Reference,Booked,Details,Paid out,Paid in\nR-1,13/03/2026,Rent from Noor,,500.250\nR-2,14/03/2026,Fee of the bank,1.500,\n";

    /** يقرأ حساباتِ البنك في شركاتنا ويحضر الملفّات، ولا يرى ما كتبه البنك */
    private User $banker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-02 09:00:00');
        $this->banker = $this->who(['fin' => ['v' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]], ['banks' => ['iban' => 'hide']]);
        $this->confirmed();
    }

    #[Test]
    public function a_table_is_brought_explained_taken_in_and_taken_back(): void
    {
        $open = route('sources.files.sources.open');
        $first = $this->actingAs($this->banker)->get($this->all())->assertOk()->assertSee('لا يوجد مصدر للملفات بعد');
        $this->post($open, self::filled($first, $open, ['name' => 'Invented account', 'kind' => 'bank_account', 'currency' => 'kwd']))->assertSessionHasNoErrors()->assertRedirect();
        $source = ConnectSource::query()->sole();
        self::assertSame(['KWD', 'Asia/Kuwait', (string) $this->ours->id], [$source->currency, $source->zone, (string) $source->company_id]);

        [$import, $page] = $this->bringBy($this->banker, $source, 'march.csv', self::TABLE);
        self::assertSame([ConnectImport::LOOKED, 'bank', ['shape_needed']], [$import->state, $import->kind, self::codes($import)]);
        foreach (['Reference', 'Booked', 'Details', 'Paid out', 'Paid in', 'Rent from Noor', Sentences::of('findings', 'shape_needed'), 'معنى الأعمدة'] as $said) $page->assertSee($said);
        self::assertStringNotContainsString($this->to($import, 'take'), (string) $page->getContent(), 'لا يُدخل ما لم يُعرف معناه');

        // ما بقي مفتوحاً يُقال، ولا يُخمَّن: 1.500 قد تكون ألفاً وخمسمئة
        $sent = self::filled($page, $this->to($import, 'shape'), ['name' => 'Invented bank']);
        self::assertSame(['reference', 'booked_on', 'about', 'amount:out', 'amount:in'], array_map(static fn (array $one): string => $one[0], $sent['means']));
        $this->post($this->to($import, 'shape'), $sent)->assertSessionHasErrors(['columns' => Sentences::problem('shape.amounts_not_settled')]);

        $page = $this->act($import, 'shape', self::filled($this->get($this->at($import, columns: true)), $this->to($import, 'shape'), ['name' => 'Invented bank', 'amounts' => 'point', 'days' => 'dmy']));
        $page->assertSee('حُفظ معنى الأعمدة')->assertSee('2026-03-13')->assertSee('500.250')->assertDontSee('Rent from Noor')->assertSee('محجوب');
        self::assertSame(2, $import->refresh()->found['seen']['read']);

        $this->post($this->to($import, 'take'), ['digest' => str_repeat('0', 64)])->assertSessionHasErrors(['because' => Sentences::problem('looked_at_meanwhile')]);
        $page = $this->act($import, 'take', self::filled($page, $this->to($import, 'take'), ['acknowledged[]' => self::ticks($page), 'because' => 'Seen with the bank.']));
        $page->assertSee('أُدخل الملف.')->assertDontSee($this->to($import, 'take'), false)->assertSee($this->to($import, 'undo'), false)->assertDontSee('معنى الأعمدة');
        self::assertSame([ConnectImport::TAKEN, 2], [$import->refresh()->state, $import->rows_fresh]);

        $this->get($this->all())->assertOk()->assertSee('march.csv')->assertSee('2026-03-14')->assertSee('Invented bank')->assertSee('جداول معروفة');

        // والتالي من البنك نفسِه لا يحتاج إلى من يشرحه
        [$next, $page] = $this->bringBy($this->banker, $source, 'january.csv', str_replace(['R-1', 'R-2', '/03/'], ['R-3', 'R-4', '/01/'], self::TABLE));
        self::assertNotNull($next->looked_digest);
        $page->assertSee($this->to($next, 'take'), false);
        $this->delete($this->to($next, 'destroy'))->assertSessionHasNoErrors()->assertRedirect($this->at($next));
        self::assertSame([ConnectImport::LET_GO, null], [$next->refresh()->state, $next->file_path]);

        $this->post($this->to($import, 'undo'), [])->assertSessionHasErrors(['why' => Sentences::problem('without_a_reason')]);
        self::assertSame(ConnectImport::TAKEN, $import->refresh()->state);
        $this->act($import, 'undo', self::filled($this->get($this->at($import)), $this->to($import, 'undo'), ['why' => 'It was the wrong account.']))->assertSee('استُرجع الملف.')->assertSee('It was the wrong account.');
        self::assertSame(0, DB::table('fabric_movements')->where('company_id', $this->ours->id)->whereNull('gone_at')->count());

        $shape = ConnectMapping::query()->sole();
        $end = route('sources.files.shapes.end', $shape->id);
        $this->post($end, self::filled($this->get($this->all()), $end))->assertSessionHasNoErrors()->assertRedirect();
        $this->get($this->all())->assertDontSee('جداول معروفة');

        $said = AuditEntry::query()->whereIn('action', [Imports::AUDIT_BROUGHT, Imports::AUDIT_LET_GO, ShapeDesk::AUDIT_CONFIRMED, ShapeDesk::AUDIT_ENDED, FileSources::AUDIT, Takes::AUDIT_TAKEN, Takes::AUDIT_UNDONE])->get();
        self::assertCount(7, $said->pluck('action')->unique(), 'لكلِّ فعلٍ سطرُه في السجلّ');
        self::assertSame([(string) $this->ours->id], $said->pluck('company_id')->map('strval')->unique()->values()->all());
        self::assertStringNotContainsString('Rent from Noor', (string) AuditEntry::query()->get()->toJson());
    }

    /** ملفّاتٌ يمنع بعضُها استرجاعَ بعض: تسمّيها الصفحة، وتُسترجع معاً بسببٍ وهويّةٍ مؤكَّدة */
    #[Test]
    public function files_that_go_only_together_are_named_and_taken_back_together(): void
    {
        $source = $this->fileSource($this->ours);
        $plain = "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n";
        $taken = [];
        foreach (['whole.csv' => "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n", 'first.csv' => $plain, 'second.csv' => "{$plain}2026-03-05,Rent,-1.000\n"] as $name => $said) {
            $import = $this->bring($source, $name, $said);
            $taken[$name] = $this->takeFile(array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) === [] ? $import : $this->readAsProposed($import, ['amounts' => 'point']));
        }
        [$whole, $first, $second] = array_values($taken);
        $undo = $this->to($whole, 'undo');

        $this->confirmed();
        $page = $this->actingAs($this->banker)->get($this->at($whole))->assertOk()->assertDontSee('name="with[]"', false);
        $this->post($undo, self::filled($page, $undo, ['why' => 'The wrong files.']))->assertSessionHasErrors(['why' => Sentences::problem('others_say_one_like_it')]);
        $page = $this->get($this->at($whole))->assertSee('فلا يُسترجع وحده')->assertSee('first.csv')->assertSee('second.csv')->assertSee('استرجع الملفات معاً');
        // يختار أحدَهما: لا يُختار عنه، ويُقال ما يذهب مع كلٍّ منهما ولا خلافَ فيه
        self::assertSame(2, substr_count((string) $page->getContent(), 'type="radio" name="with[]"'));
        self::assertStringNotContainsString(' checked', self::section((string) $page->getContent()));
        $page->assertSeeInOrder(['first.csv', 'وليس فيه غير ما يشبه ما في هذا الملف', 'second.csv', 'ويُزال معه مما لا خلاف فيه: حركة واحدة', 'يجب إحضاره مرة أخرى']);
        $this->post($undo, ['_token' => 'x', 'why' => 'The wrong files.'])->assertSessionHasErrors('why');
        $this->post($undo, ['_token' => 'x', 'why' => 'The wrong files.', 'with' => ['1 or 1']])->assertSessionHasErrors('with.0');

        $sent = ['_token' => 'x', 'why' => 'The wrong files.', 'with' => [(string) $first->id, (string) $second->id]];
        $this->post($undo, ['why' => ''] + $sent)->assertSessionHasErrors(['why' => Sentences::problem('without_a_reason')]);
        $this->confirmed(false);
        $this->post($undo, $sent)->assertRedirect();
        self::assertSame(ConnectImport::TAKEN, $whole->refresh()->state);
        $this->confirmed();
        $this->act($whole, 'undo', $sent)->assertSee('استُرجعت الملفات معاً.');
        self::assertSame([ConnectImport::UNDONE], ConnectImport::query()->distinct()->pluck('state')->all());
        self::assertSame([], $this->standing($source, 'movements'));
        $this->get($this->at($first))->assertOk()->assertSee('The wrong files.');
    }

    private static function section(string $page): string
    {
        return substr($page, (int) strpos($page, 'aria-labelledby="sf-u"'));
    }

    /** لا تُرسَل الاستمارةُ إلا كاملة، وعن الجدول الذي عُرض، وبعد أن تُرى كلماتُ كلِّ عمودٍ اختير */
    #[Test]
    public function what_the_columns_mean_is_taken_only_as_it_was_shown(): void
    {
        $source = $this->fileSource($this->ours, 'table', 'Invented shop');
        [$import, $page] = $this->bringBy($this->owner, $source, 'orders.csv', "Number of the whole,Ordered at,How,Total,Currency\nA-1,2026-03-13,Posted,5.250,KWD\nA-2,2026-03-14,By hand,6.250,KWD\n", ['holds' => 'orders']);
        $to = $this->to($import, 'shape');
        $sent = self::filled($page, $to, ['name' => 'Invented orders']);

        $this->post($to, array_diff_key($sent, ['whole' => true]))->assertSessionHasErrors(['columns' => Sentences::problem('form_cut_short')]);
        $this->post($to, ['mark' => str_repeat('0', 64)] + $sent)->assertSessionHasErrors(['columns' => Sentences::problem('looked_at_meanwhile')]);
        // عمودٌ له معنيان: يُقال العمودُ ومعناه الآخر معاً
        $page->assertSee('عمود له معنيان');
        foreach ([[['at' => '0', 'means' => ''], 'also.means', 'اختر المعنى الآخر لهذا العمود.'], [['at' => '', 'means' => 'number'], 'also.at', 'اختر العمود الذي له هذا المعنى الآخر.']] as [$also, $field, $why]) {
            $this->from($this->at($import, columns: true))->post($to, ['also' => $also] + $sent)->assertRedirect($this->at($import, columns: true))->assertSessionHasErrors([$field => $why]);
            $this->get($this->at($import, columns: true))->assertSee($why)->assertSee('Invented orders');
        }
        self::assertSame(0, ConnectMapping::query()->count());

        // عمودٌ اختير الآن فيه كلماتٌ لم يرها: تُعرض ولا يُحفظ شيءٌ قبلها، وما كتبه يبقى
        $sent['means'][2] = ['state'];
        $this->post($to, $sent)->assertRedirect($this->at($import, columns: true))->assertSessionHas('warn');
        self::assertSame(0, ConnectMapping::query()->count());
        $page = $this->get($this->at($import, columns: true))->assertSee('معنى الكلمات في «How»')->assertSee('By hand')->assertSee('Invented orders');
        $again = self::filled($page, $to);
        self::assertSame(['state'], array_values(array_filter($again['means'][2], static fn (string $one): bool => ! in_array($one, ['', 'none'], true))));
        self::assertSame(['Posted', 'By hand'], array_column($again['words']['state'], 'said'));
        foreach (array_keys($again['words']['state']) as $at) $again['words']['state'][$at]['is'] = 'placed';

        $this->act($import, 'shape', ['days' => 'ymd', 'amounts' => 'point', 'also' => ['at' => '0', 'means' => 'number']] + $again);
        $body = ConnectMapping::query()->sole()->body;
        self::assertSame([['Number of the whole'], ['Number of the whole']], [$body['key']['from'], $body['columns']['number']['from']]);
        self::assertSame(['Posted' => 'placed', 'By hand' => 'placed'], [...$body['columns']['state']['words']]);
        self::assertSame('How', $body['columns']['state']['from'][0] ?? $body['columns']['state']['from']);
    }

    /** ما لا يذكره الجدولُ يكتبه شخص: يومٌ من حقل التاريخ، ومبلغٌ بنقطة، أيّاً كانت كتابةُ الجدول نفسِه */
    #[Test]
    public function what_the_table_does_not_say_is_typed_once(): void
    {
        $asking = array_values(array_filter(Kinds::all(), static fn (Kind $kind): bool => $kind->asks !== []));
        self::assertNotSame([], $asking);
        $source = $this->fileSource($this->ours, 'table', 'Invented supplier');
        foreach ($asking as $kind) {
            $this->travel(1)->minutes();
            // جدولٌ ليس فيه عمودٌ لما يُسأل عنه
            [$names, $row] = Template::of($kind, Labels::ENGLISH);
            $asked = array_map(static fn (string $field): string => $field === 'key' ? Labels::number(false, Labels::ENGLISH) : Labels::field($field, Labels::ENGLISH), $kind->asks);
            $left = array_filter($names, static fn (string $one): bool => ! in_array($one, $asked, true));
            self::assertCount(count($names) - count($asked), $left, $kind->key);
            $table = implode("\n", array_map(static fn (array $one): string => '"' . implode('","', $one) . '"', [$left, array_intersect_key($row, $left)])) . "\n";
            [$import, $page] = $this->bringBy($this->owner, $source, $kind->key . '.csv', $table, ['holds' => $kind->key]);
            $given = [];
            foreach ($page->viewData('f')['asked'] as $field => $one) $given["given[{$field}]"] = match (true) {
                $one['words'] !== [] => (string) array_key_first($one['words']), $one['type'] === 'day' => '2026-03-31', $one['type'] === 'currency' => 'KWD', in_array($one['type'], ['money', 'rate', 'quantity', 'decimal', 'integer'], true) => '12', default => 'P-1',
            };
            self::assertNotSame([], $given, $kind->key);

            $this->act($import, 'shape', self::filled($page, $this->to($import, 'shape'), ['days' => 'ymd', 'amounts' => 'point'] + $given));
            self::assertNotContains('told_missing', self::codes($import->refresh()), $kind->key);
            self::assertSame(0, $import->found['seen']['refused'], $kind->key . ' ' . json_encode($import->found['seen']['lines'], JSON_UNESCAPED_UNICODE));
            $this->delete($this->to($import, 'destroy'));

            // وفي المرّة القادمة يُسأل عن ذلك وحدَه
            [$next, $page] = $this->bringBy($this->owner, $source, 'next.csv', $table, ['holds' => $kind->key]);
            self::assertSame(['told_missing'], self::codes($next), $kind->key);
            $page->assertSee('ما لا يذكره الجدول')->assertDontSee($this->to($next, 'shape'), false);
            $this->act($next, 'look', self::filled($page, $this->to($next, 'look'), $given));
            self::assertSame(0, $next->refresh()->found['seen']['refused'], $kind->key);
            $this->delete($this->to($next, 'destroy'));
        }
    }

    #[Test]
    public function a_file_of_several_accounts_asks_which_and_a_table_is_looked_at_where_somebody_says(): void
    {
        $source = $this->fileSource($this->ours);
        $two = self::mt940('2026-03-01', '0.000', '2026-03-31', '5.000', [['2026-03-05', '5.000', 'A1']]) . self::mt940('2026-03-01', '0.000', '2026-03-31', '7.000', [['2026-03-06', '7.000', 'B1']], '0100200999');
        [$import, $page] = $this->bringBy($this->owner, $source, 'both.sta', $two);
        self::assertSame(['several_accounts'], self::codes($import));
        $page->assertSee('0999')->assertSee('0300')->assertDontSee($this->to($import, 'take'), false);
        $wanted = array_column($import->found['accounts'], 'account', 'hint')['0999'];
        $this->act($import, 'look', ['account' => $wanted])->assertSee('المختار')->assertSee($this->to($import, 'take'), false);
        // حركةٌ ورصيدٌ أخير، من ذلك الحساب وحدَه
        self::assertSame([2, ['0999']], [$import->refresh()->found['seen']['read'], array_column($import->found['sections'], 'hint')]);

        // سطرُ العناوين والنوعُ يُقالان، وما لم يتغيّر لا يُرسَل على أنّه قيل
        [$import, $page] = $this->bringBy($this->owner, $source, 'march.csv', "Invented bank,Statement of,Current account\nDate,Description,Amount\n2026-03-05,One,5.250\n");
        self::assertSame(1, $import->found['headings_at']);
        $this->act($import, 'look', self::filled($page, $this->to($import, 'look'), ['headings_at' => '2', 'kind' => 'bank']))->assertSee('Description');
        self::assertSame(['headings_at' => 2], array_intersect_key($import->refresh()->told, ['headings_at' => 1, 'sheet' => 1]));
        self::assertSame(['Date', 'Description', 'Amount'], $import->found['headings']);
        // ومن فرّغه عاد يُعرف من الملفّ
        $this->act($import, 'look', self::filled($this->get($this->at($import)), $this->to($import, 'look'), ['headings_at' => '']));
        self::assertSame([[], 1], [array_intersect_key($import->refresh()->told, ['headings_at' => 1]), $import->found['headings_at']]);
        $this->post($this->to($import, 'look'), ['headings_at' => '0'])->assertSessionHasErrors('headings_at');
    }

    /** ما أكّده الشخصُ يعود مؤكَّداً حين ينقص غيرُه، ولا يعود بعد أن يتغيّر ما يُعرض */
    #[Test]
    public function what_was_ticked_stays_ticked_only_while_the_same_is_shown(): void
    {
        $source = $this->fileSource($this->ours);
        $broken = self::mt940('2026-03-01', '0.000', '2026-03-31', '9.000', [['2026-03-05', '5.000', 'A1']]);
        [$import, $page] = $this->bringBy($this->owner, $source, 'march.sta', $broken);
        self::assertSame(['does_not_fit'], self::ticks($page));
        $this->post($this->to($import, 'take'), self::filled($page, $this->to($import, 'take'), ['because' => 'Seen.']))->assertSessionHasErrors(['acknowledged' => Sentences::problem('not_acknowledged')]);

        $sent = self::filled($page, $this->to($import, 'take'), ['acknowledged[]' => ['does_not_fit'], 'because' => '']);
        $this->post($this->to($import, 'take'), $sent)->assertSessionHasErrors(['because' => Sentences::problem('without_a_reason')]);
        self::assertSame(['does_not_fit'], self::filled($this->get($this->at($import)), $this->to($import, 'take'))['acknowledged'] ?? []);

        $this->post($this->to($import, 'take'), $sent);
        ConnectImport::query()->whereKey($import->id)->update(['looked_digest' => str_repeat('a', 64)]);
        self::assertArrayNotHasKey('acknowledged', self::filled($this->get($this->at($import)), $this->to($import, 'take')));
    }

    /** الصفحةُ تسأل عن نفسها ما دام العملُ جارياً، وحدَه */
    #[Test]
    public function the_page_asks_again_only_while_there_is_work(): void
    {
        $source = $this->fileSource($this->ours);
        [$import, $page] = $this->bringBy($this->banker, $source, 'march.sta', self::mt940('2026-03-01', '0.000', '2026-03-31', '5.000', [['2026-03-05', '5.000', 'A1']]));
        $page->assertDontSee('hx-trigger="every', false);
        foreach ([[ConnectImport::LOOKING, 'يجري فحص الملف'], [ConnectImport::TAKING, 'يجري إدخال الملف. وصل إلى السطر 1 من 2.'], [ConnectImport::UNDOING, 'يجري استرجاع']] as [$state, $said]) {
            ConnectImport::query()->whereKey($import->id)->update(['state' => $state, 'rows_read' => 1]);
            $this->get($this->at($import))->assertOk()->assertSee('hx-trigger="every 4s"', false)->assertSee($said)->assertDontSee($this->to($import, 'take'), false)->assertDontSee($this->to($import, 'undo'), false);
        }

        // كبيرٌ يحمله الأمرُ المجدول: يُقال أين وصل، ولا يُقال إنه تمّ
        [$big] = $this->bringBy($this->banker, $source, 'big.csv', "Date,Description,Amount\n" . str_repeat("2026-03-05,Invented entry of a long day in March,5.250\n", 11_000));
        self::assertSame(ConnectImport::LOOKING, $big->state);
        $this->artisan('hub:connect-files')->assertSuccessful();
        self::assertSame(ConnectImport::LOOKED, $big->refresh()->state);
        $this->get($this->at($big))->assertDontSee('hx-trigger="every', false)->assertSee('معنى الأعمدة');
    }

    #[Test]
    public function what_is_no_table_and_no_statement_is_refused_with_its_reason(): void
    {
        $source = $this->fileSource($this->ours);
        foreach (['program.csv' => "MZ\x90\x00\x03\x00\x00\x00", 'empty.csv' => '', 'letter.pdf' => '%PDF-1.7 invented'] as $name => $contents) {
            $this->actingAs($this->banker)->post(route('sources.files.bring'), ['company' => $this->ours->id, 'source' => $source->id, 'file' => UploadedFile::fake()->createWithContent($name, $contents)])->assertRedirect()->assertSessionHasErrors('file');
            self::assertNotSame('', (string) session('errors')->first('file'), $name);
        }
        $this->post(route('sources.files.bring'), ['company' => $this->ours->id, 'source' => $source->id])->assertSessionHasErrors(['file' => 'اختر الملف أولاً.']);
        self::assertSame(0, ConnectImport::query()->count());
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    /** الفاحصُ يقول كلمتَه قبل أن يُقرأ الملفّ، وصمتُه ليس «نظيفاً» */
    #[Test]
    public function what_a_scan_objects_to_or_nobody_could_scan_is_neither_read_nor_kept(): void
    {
        $source = $this->fileSource($this->ours);
        $says = null;
        $this->app->bind(FileScanner::class, static function () use (&$says): FileScanner {
            return new class($says) implements FileScanner
            {
                public function __construct(private readonly ScanVerdict $says) {}

                public function scan(string $path): ScanVerdict
                {
                    return $this->says;
                }

                public function about(): ?array
                {
                    return ['engine' => 'test-scanner', 'version' => '9.9'];
                }

                public function tellsWhatItLeft(): bool
                {
                    return true;
                }
            };
        });
        $send = fn (): TestResponse => $this->actingAs($this->banker)->post(route('sources.files.bring'), ['company' => $this->ours->id, 'source' => $source->id, 'file' => UploadedFile::fake()->createWithContent('march.csv', self::TABLE)]);

        foreach ([ScanVerdict::infected('test-scanner', 'Invented.Mark', '9.9'), ScanVerdict::silent()] as $says) $send()->assertSessionHasErrors('file');
        self::assertSame(0, ConnectImport::query()->count());
        self::assertSame([], Storage::disk('local')->allFiles());

        $says = ScanVerdict::clean('test-scanner', '9.9');
        $send()->assertSessionHasNoErrors();
        self::assertSame(1, ConnectImport::query()->count());
    }

    /** كلُّ جدولٍ فارغٍ يُملأ كما هو يُفهم بلا سؤالٍ عن أعمدته، وتُحفظ استمارتُه كما عُرضت */
    #[Test]
    public function every_template_is_understood_in_both_languages(): void
    {
        $source = $this->fileSource($this->ours, 'table');
        foreach (Kinds::all() as $kind) {
            // يُسأل في الدقيقة قدرٌ مسموح، والأنواعُ أكثرُ منه
            $this->travel(1)->minutes();
            foreach (['en', 'ar'] as $language) {
                $contents = (string) $this->actingAs($this->owner)->get(route('sources.files.template', ['kind' => $kind->key, 'language' => $language]))->assertOk()->assertDownload($kind->key . '.csv')->getContent();
                $this->post(route('sources.files.bring'), ['company' => $this->ours->id, 'source' => $source->id, 'holds' => $kind->key, 'file' => UploadedFile::fake()->createWithContent("{$kind->key}.csv", $contents)])->assertSessionHasNoErrors();
                $import = ConnectImport::query()->where('state', ConnectImport::LOOKED)->sole();
                $page = $this->get($this->at($import))->assertOk();
                self::assertSame([], $page->viewData('f')['columns']['open'], "{$kind->key} {$language}");
                if ($language === 'ar') {
                    $this->post($this->to($import, 'shape'), self::filled($page, $this->to($import, 'shape')))->assertSessionHasNoErrors()->assertSessionMissing('warn');
                    self::assertSame([], array_intersect(['shape_needed', 'headings_changed'], self::codes($import->refresh())), $kind->key);
                }
                $this->delete($this->to($import, 'destroy'))->assertSessionHasNoErrors();
                ConnectMapping::query()->delete();
            }
        }
        $this->get(route('sources.files.template', ['kind' => 'of_nothing']))->assertNotFound();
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

    /** @param  array<string, string>  $told @return array{ConnectImport, TestResponse} الملفُّ كما أُحضر، وصفحتُه */
    private function bringBy(User $by, ConnectSource $source, string $name, string $contents, array $told = []): array
    {
        $last = (int) ConnectImport::query()->max('id');
        $list = $this->actingAs($by)->get($this->all())->assertOk();
        $this->post(route('sources.files.bring'), ['file' => UploadedFile::fake()->createWithContent($name, $contents)] + self::filled($list, route('sources.files.bring'), ['source' => (string) $source->id] + $told))->assertSessionHasNoErrors();
        $import = ConnectImport::query()->where('id', '>', $last)->sole();

        return [$import, $this->get($this->at($import))->assertOk()];
    }

    /** @param  array<string, mixed>  $sent  يفعلها، ويعود بالصفحة كما صارت */
    private function act(ConnectImport $import, string $act, array $sent): TestResponse
    {
        $answer = $this->post($this->to($import, $act), $sent)->assertSessionHasNoErrors()->assertRedirect();

        return $this->get((string) $answer->headers->get('Location'))->assertOk();
    }

    private function all(): string
    {
        return route('sources.files.index', ['company' => $this->ours->id]);
    }

    private function at(ConnectImport $import, bool $columns = false): string
    {
        return route('sources.files.show', ['file' => $import->id] + ($columns ? ['columns' => 1] : []));
    }

    private function to(ConnectImport $import, string $act): string
    {
        return route("sources.files.{$act}", $import->id);
    }
}
