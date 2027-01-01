<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\FileSources;
use App\Support\Connect\Files\Format;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\Kinds\Template;
use App\Support\Connect\Files\Screens\Columns;
use App\Support\Connect\Files\Screens\ListOfFiles;
use App\Support\Connect\Files\Screens\OneFile;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\ShapeDesk;
use App\Support\Connect\Files\WhoSees;
use App\Support\Connect\Life\Keepers;
use App\Support\Security\UploadPolicy;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;

/**
 * كشوفُ شركةٍ وجداولُها: تُحضر، ويُنظر فيها، ويقول شخصٌ ما تعنيه أعمدتُها، وتُدخل، وتُسترجع. لمن يحمل المفتاحَ `connect` على وحدة
 * `apis` في شركة الملفّ ({@see Keepers})، وما يراه كلٌّ منه في {@see WhoSees}. والعملُ كلُّه في {@see Imports}.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Files/FileController.php وbackend/app/Http/Requests/Enterprise/Files
 */
class ConnectFilesController extends Controller
{
    use AsksTheEngine;

    /** أيُّ حقلٍ على الصفحة يخصّه كلُّ منع. وما عداها يقف عند الحقل الذي أُرسل منه */
    private const FIELDS = [
        'source_unknown' => 'source', 'letters_unknown' => 'letters', 'letters_cannot_be_read' => 'letters', 'source_without_a_name' => 'name', 'source_named_twice' => 'name', 'source_kind_unknown' => 'kind', 'currency_unknown' => 'currency',
        'zone_unknown' => 'zone', 'not_acknowledged' => 'acknowledged', 'shape_without_a_name' => 'name',
    ];

    public function __construct(private readonly Imports $imports, private readonly FileSources $sources, private readonly ShapeDesk $shapes) {}

    public function index(Request $r, ListOfFiles $list)
    {
        $all = self::keeps($this->bringer($r));
        $company = self::word($r, 'company');
        abort_if($company !== '' && ! isset($all[$company]), 404);
        if ($company === '') $company = is_string($now = session('hub.company')) && isset($all[$now]) ? $now : (string) array_key_first($all);
        if ($company === '') return view('sources.files.index', ['companies' => [], 'f' => null]);

        $source = self::word($r, 'source');
        $only = $source === '' ? null : ($list::source($company, $source) ?? abort(404));

        return view('sources.files.index', [
            'companies' => $all, 'company' => $company, 'only' => $only, 'f' => $list->of($company, $r->user(), $only === null ? null : (string) $only->id, max(0, $r->integer('before'))), 'isOlder' => $r->integer('before') > 0,
            'kinds' => $list::kinds(), 'sourceKinds' => $list::sourceKinds(), 'accepts' => implode(',', array_map(static fn (string $one): string => '.' . $one, Format::extensions())),
            'most' => ['bytes' => intdiv(Ceiling::LARGEST_BYTES, 1024 * 1024), 'rows' => Ceiling::MOST_ROWS],
        ]);
    }

    public function openSource(Request $r): RedirectResponse
    {
        $company = $this->company($r);
        $said = $r->validate(['kind' => ['nullable', 'string', 'max:16'], 'name' => ['nullable', 'string', 'max:160'], 'currency' => ['nullable', 'string', 'max:3'], 'zone' => ['nullable', 'string', 'max:64']], [], ['kind' => 'النوع', 'name' => 'الاسم', 'currency' => 'العملة', 'zone' => 'المنطقة الزمنية']);

        return $this->doing('name', route('sources.files.index', ['company' => $company]), function () use ($r, $company, $said): RedirectResponse {
            $source = $this->sources->open($company, $r->user(), (string) ($said['kind'] ?? ''), (string) ($said['name'] ?? ''), isset($said['currency']) ? mb_strtoupper($said['currency']) : null, (string) ($said['zone'] ?? ''));

            return redirect()->route('sources.files.index', ['company' => $company, 'source' => $source->id])->with('ok', "أُضيف المصدر «{$source->name}». أحضر أول ملف له.");
        });
    }

    public function bring(Request $r): RedirectResponse
    {
        $company = $this->company($r);
        $said = $r->validate([
            'source' => ['nullable', 'string', 'max:36'], 'holds' => ['nullable', 'string', 'max:40'], 'letters' => ['nullable', 'string', 'max:16'],
            'file' => ['required', 'file', 'max:' . intdiv(Ceiling::LARGEST_BYTES, 1024), UploadPolicy::rule()],
        ], ['file.required' => 'اختر الملف أولاً.', 'file.max' => Sentences::why(FileRefused::TOO_LARGE)], ['file' => 'الملف', 'source' => 'المصدر']);

        return $this->doing('file', route('sources.files.index', array_filter(['company' => $company, 'source' => $this->sources->find($company, (string) ($said['source'] ?? ''))?->id])), function () use ($r, $company, $said): RedirectResponse {
            $source = $this->sources->find($company, (string) ($said['source'] ?? '')) ?? throw new ImportRefused('source_unknown');
            $import = $this->imports->now($this->imports->bring($source, $r->user(), self::checked($r->file('file')), ['kind' => $said['holds'] ?? null, 'letters' => $said['letters'] ?? null]));

            return redirect()->route('sources.files.show', $import->id);
        });
    }

    public function show(Request $r, OneFile $one, string $file)
    {
        $import = $this->find($r, $file);
        $old = (array) $r->old();

        return view('sources.files.show', ['f' => $one->of($import, $r->user(), $r->boolean('columns'), $old, $r->integer('ways', 1)), 'company' => (string) $import->company_id, 'source' => $import->source, 'old' => $old, 'kinds' => ListOfFiles::kinds()]);
    }

    /** نوعٌ آخر، أو سطرٌ آخرُ للعناوين، أو الحسابُ المقصود، أو ما لا يذكره الجدول */
    public function look(Request $r, string $file): RedirectResponse
    {
        $import = $this->find($r, $file);
        $said = $r->validate([
            'kind' => ['nullable', 'string', 'max:40'], 'headings_at' => ['nullable', 'integer', 'between:1,1000'], 'sheet' => ['nullable', 'integer', 'between:1,200'], 'account' => ['nullable', 'string', 'max:64'],
            'given' => ['nullable', 'array', 'max:40'], 'given.*' => ['nullable', 'string', 'max:200'],
        ], [], ['headings_at' => 'سطر أسماء الأعمدة', 'sheet' => 'رقم الورقة', 'given.*' => 'ما كُتب']);

        return $this->with($import, $r->has('given') ? 'given' : ($r->has('account') ? 'account' : 'columns'), function (ConnectImport $import) use ($r, $said): ConnectImport {
            WhoSees::maySayWhatItIs($r->user(), $import) || throw new ImportRefused('not_theirs_to_explain');

            return $this->imports->now($this->imports->lookAgain($import, $r->user(), self::told($import, $said)));
        });
    }

    public function shape(Request $r, string $file): RedirectResponse
    {
        $import = $this->find($r, $file);
        $also = $r->validate([
            'name' => ['nullable', 'string', 'max:160'], 'given' => ['nullable', 'array', 'max:40'], 'given.*' => ['nullable', 'string', 'max:200'], 'also.at' => ['nullable', 'required_with:also.means', 'string', 'max:4'], 'also.means' => ['nullable', 'required_with:also.at', 'string', 'max:120'],
        ], ['also.at.required_with' => 'اختر العمود الذي له هذا المعنى الآخر.', 'also.means.required_with' => 'اختر المعنى الآخر لهذا العمود.'], ['name' => 'اسم الجدول', 'given.*' => 'ما كُتب', 'also.at' => 'العمود', 'also.means' => 'معناه الآخر']);

        return $this->with($import, 'columns', function (ConnectImport $import) use ($r, $also): ConnectImport|RedirectResponse {
            WhoSees::maySayWhatItIs($r->user(), $import) || throw new ImportRefused('not_theirs_to_explain');
            // آخرُ حقلٍ في الاستمارة. يقطع الخادمُ ما زاد على حدّه بلا أن يقول
            if ($r->input('whole') !== '1') throw new ImportRefused('form_cut_short');
            $form = Columns::form($import) ?? throw new ImportRefused('not_now');
            if ($r->input('mark') !== $form->mark($import->connect_mapping_id)) throw new ImportRefused('looked_at_meanwhile');

            $said = $form->heard($r->all());
            // عمودٌ اختير الآن فيه كلماتٌ لم يرها الشخص: يراها ثم يؤكّد
            if ($form->unseen($said) !== []) return redirect()->to(self::page($import, true))->withInput()->with('warn', 'فيما اخترته أعمدة كلماتها تحتاج إلى معنى. راجعه أدناه ثم أكّد.');

            $import = $this->imports->now($this->imports->readBy($import, $r->user(), (string) ($also['name'] ?? ''), $form->kind->key, $form->shape($said), self::told($import, Arr::only($also, ['given'])), $import->mapping));

            return $import->state === ConnectImport::LOOKED ? redirect()->to(self::page($import))->with('ok', 'حُفظ معنى الأعمدة وفُحص الملف به.') : $import;
        });
    }

    public function take(Request $r, string $file)
    {
        $import = $this->find($r, $file);
        if ($stop = self::whoIsThere($r, $import)) return $stop;
        $said = $r->validate(['digest' => ['nullable', 'string', 'max:64'], 'acknowledged' => ['nullable', 'array', 'max:40'], 'acknowledged.*' => ['string', 'max:64'], 'because' => ['nullable', 'string', 'max:500']], [], ['because' => 'السبب']);

        return $this->with($import, 'because', function (ConnectImport $import) use ($r, $said): ConnectImport|RedirectResponse {
            $import = $this->imports->now($this->imports->take($import, $r->user(), (string) ($said['digest'] ?? ''), array_values($said['acknowledged'] ?? []), $said['because'] ?? null));

            return $import->state === ConnectImport::TAKEN ? redirect()->to(self::page($import))->with('ok', 'أُدخل الملف.') : $import;
        });
    }

    public function undo(Request $r, string $file)
    {
        $import = $this->find($r, $file);
        if ($stop = self::whoIsThere($r, $import)) return $stop;
        $said = $r->validate(['why' => ['nullable', 'string', 'max:500'], 'with' => ['nullable', 'array', 'max:200'], 'with.*' => ['regex:/^\d{1,18}(,\d{1,18}){0,1999}$/']], [], ['why' => 'السبب']);

        return $this->with($import, 'why', function (ConnectImport $import) use ($r, $said): ConnectImport|RedirectResponse {
            $import = $this->imports->now($this->imports->undo($import, $r->user(), $said['why'] ?? null, $with = array_map(intval(...), array_filter(explode(',', implode(',', $said['with'] ?? []))))));

            return $import->state === ConnectImport::UNDONE ? redirect()->to(self::page($import))->with('ok', $with === [] ? 'استُرجع الملف.' : 'استُرجعت الملفات معاً.') : $import;
        });
    }

    public function destroy(Request $r, string $file): RedirectResponse
    {
        return $this->with($this->find($r, $file), 'file', fn (ConnectImport $import): RedirectResponse => redirect()->to(self::page($this->imports->letGo($import, $r->user())))->with('ok', 'لم يُدخل الملف، ولن يُحتفظ به.'));
    }

    public function endShape(Request $r, string $shape): RedirectResponse
    {
        $company = $this->company($r);
        $its = $this->shapes->find($company, self::number($shape)) ?? abort(404);
        $this->shapes->end($company, (int) $its->id, $r->user());

        return redirect()->route('sources.files.index', ['company' => $company])->with('ok', "سيُسأل عن «{$its->name}» في المرة القادمة. وما أُدخل به يبقى.");
    }

    /** جدولٌ فارغٌ يُملأ: أسماءُ أعمدته بلغةٍ يختارها، وسطرٌ مخترع */
    public function template(Request $r)
    {
        abort_if(self::keeps($this->bringer($r)) === [], 404);
        $kind = Kinds::find(self::word($r, 'kind')) ?? abort(404);

        $out = fopen('php://temp', 'w+b') ?: abort(500);
        // بلا هذه العلامة تقرأ برامجُ الجداول العربيّةَ بحروف بلدها
        fwrite($out, "\u{FEFF}");
        foreach (Template::of($kind, self::word($r, 'language') === Labels::ENGLISH ? Labels::ENGLISH : Labels::ARABIC) as $row) fputcsv($out, $row, escape: '');
        rewind($out);

        return response((string) stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $kind->key . '.csv"', 'Cache-Control' => 'no-store']);
    }

    /**
     * فعلٌ على ملفٍّ يراه هذا الشخص، ثم صفحتُه كما صار.
     *
     * @param  string  $at  الحقلُ الذي يقف عنده ما مُنع
     * @param  Closure(ConnectImport): (ConnectImport|RedirectResponse)  $do
     */
    private function with(ConnectImport $import, string $at, Closure $do): RedirectResponse
    {
        return $this->doing($at, self::page($import, $at === 'columns'), static function () use ($do, $import): RedirectResponse {
            $done = $do($import);

            return $done instanceof RedirectResponse ? $done : redirect()->to(self::page($done));
        });
    }

    /**
     * ما مُنع يعود إلى الصفحة بسببه وبما كتبه الشخص.
     *
     * @param  Closure(): RedirectResponse  $do
     */
    private function doing(string $at, string $page, Closure $do): RedirectResponse
    {
        try {
            return $do();
        } catch (ImportRefused|FileRefused $refused) {
            $said = [];
            foreach ($refused instanceof ImportRefused ? $refused->problems : [$refused->why] as $one) $said[self::FIELDS[$one] ?? $at][] = Sentences::problem($one);

            return redirect()->to($page)->withInput()->withErrors($said);
        }
    }

    /** من يحضر الملفّات. ونُشرت الشيفرةُ ولم تُرحَّل القاعدة: يُقال ذلك ولا يُسأل جدولٌ لم يُنشأ */
    private function bringer(Request $r): User
    {
        $user = $this->keeper($r);
        abort_unless(FileSources::areReady(), 403, 'ملفات المصادر غير جاهزة بعد: لم يُستكمل تحديث قاعدة البيانات');

        return $user;
    }

    /** ملفٌّ لمن يحضر الملفّات إلى شركته، أو ٤٠٤: من لا يراه لا يعرف أهو موجود */
    private function find(Request $r, string $file): ConnectImport
    {
        $by = $this->bringer($r);
        $import = ConnectImport::query()->with(['source', 'mapping', 'broughtBy', 'lookedBy', 'takenBy', 'undoneBy'])->find(self::number($file));

        return $import !== null && Keepers::holds($by, (string) $import->company_id) ? $import : abort(404);
    }

    /** الشركةُ التي أُرسلت مع الاستمارة، وهي ممّا يحضر إليه */
    private function company(Request $r): string
    {
        $company = is_string($c = $r->input('company')) ? $c : '';
        abort_unless(isset(self::keeps($this->bringer($r))[$company]), 404);

        return $company;
    }

    /** ما يُدخل حقائقَ أو يُخرجها: لمن يقرأ ما هو عنه، ثم يؤكّد هويّتَه، ويعود إلى صفحة الملفّ وفيها ما كتب */
    private static function whoIsThere(Request $r, ConnectImport $import): JsonResponse|RedirectResponse|null
    {
        abort_unless(WhoSees::whatItIsAbout($r->user(), $import), 403, Sentences::problem('no_permission_for_it'));

        return hub_require_stepup(parse_url(self::page($import), PHP_URL_PATH) ?: null, keepForm: true);
    }

    private static function page(ConnectImport $import, bool $showsColumns = false): string
    {
        return route('sources.files.show', ['file' => $import->id] + ($showsColumns ? ['columns' => 1] : []));
    }

    /**
     * ما قاله الشخصُ غيرَ ما هو قائم. وما فرّغه يُنسى، فيُعرف من الجدول. وورقةٌ أخرى أسماءُ أعمدتها في سطرٍ يخصّها.
     *
     * @param  array<string, mixed>  $said  ما أُرسل وحدَه
     * @return array<string, mixed>
     */
    private static function told(ConnectImport $import, array $said): array
    {
        $told = Arr::only($said, ['account', 'given']);
        foreach (['kind' => $import->kind, 'headings_at' => $import->found['headings_at'] ?? null, 'sheet' => $import->found['sheet'] ?? null] as $what => $now) {
            if (! array_key_exists($what, $said)) continue;
            $one = $what === 'kind' || $said[$what] === null ? $said[$what] : (int) $said[$what];
            if ($one !== $now) $told[$what] = $one;
        }

        return array_key_exists('sheet', $told) ? $told + ['headings_at' => null] : $told;
    }

    /**
     * ما يعرفه بابُ الرفع عن الملفّ قبل أن يُقرأ. وفُحص في طريقه إلى هنا حيث وُصل فاحص (`ScanUploads`).
     *
     * @return array{name: string, extension: string, bytes: int, sha256: string, path: string}
     *
     * @throws FileRefused
     */
    private static function checked(UploadedFile $file): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, Format::extensions(), true)) throw new FileRefused(FileRefused::NOT_KNOWN);
        $path = (string) $file->getRealPath();

        return ['name' => $file->getClientOriginalName(), 'extension' => $extension, 'bytes' => (int) $file->getSize(), 'sha256' => (string) hash_file('sha256', $path), 'path' => $path];
    }

    private static function word(Request $r, string $key): string
    {
        return is_string($v = $r->query($key)) ? trim($v) : '';
    }
}
