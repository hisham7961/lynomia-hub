<?php

namespace App\Support\Documents;

use App\Models\AdviserQuestion;
use App\Models\Attachment;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\ShareLink;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\Brain\BrainFiles;
use App\Support\Ai\Brain\PhpVectorStore;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Insights\DataQuality;
use App\Support\Law\Advisers\AdviserDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\LawDates;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\SchemaCache;
use App\Support\Security\StepUp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Documents/DocumentPrivilege.php
 *
 * وضعُ السرية المهنية على وثيقةٍ أو مرفق، ورفعُها، وأثرُ من فتحها. والقاعدةُ نفسُها (من يعرف بها، وما لا يخرج منها) في
 * `DocumentPolicy`. ولا يُكتب اسمُ الورقة ولا سببُ وسمها في التدقيق: الأثرُ يقرؤه من لا يعرف بها.
 */
final class Privilege
{
    public const MARKED = 'وضع السرية المهنية على ورقة';

    public const LIFTED = 'رفع السرية المهنية عن ورقة';

    public const OPENED = 'فتح ورقة سرية مهنياً';

    /** ما يُكتب في الأثر مكانَ اسمها */
    public const NAMELESS = 'ورقةٌ سريةٌ مهنياً';

    /** فعلُ تدقيقٍ يُكتب على السجل واسمُ المرفق في أوّله ثم تصنيفُه. وغيرُه يكتب الاسمَ وحدَه */
    private const CLASSIFIED = 'وصول لبيانات مصنَّفة';

    private const REQUESTS = 'approvals';

    // ── من يقرّر ──

    /** من يحمل إذنَها ويعدّل السجلَّ الذي هي عليه. ومن تمرّ تعديلاتُه بالموافقات لا يقرّر: لا طابورَ لهذا */
    private static function decides(?User $u, string $module, string $recordId): bool
    {
        $m = hub_mod($module);

        return $u !== null && $m !== null && DocumentPolicy::opensPrivileged($u) && CompanyAuthority::may($u, $module, 'e', $recordId) && ! hub_needs_approval($u, $module, 'e')
            && (bool) hub_read($module, $u)?->where('id', $recordId)->exists();
    }

    /** الورقةُ لمن يقرّر سريتَها. وبلا إذنها لا بابَ، ولا يُقال إن كانت سرية */
    public static function find(User $u, string $of, string $id): Document|Attachment
    {
        abort_unless(DocumentPolicy::opensPrivileged($u), 403, 'السريةُ المهنية لحامل إذنها');
        if ($of === 'document') {
            abort_unless(hub_can($u, Document::MODULE, 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');

            return hub_scope(Document::where('id', $id), Document::MODULE, $u)->firstOrFail();
        }
        $a = DocumentPolicy::find($id);
        abort_unless(DocumentPolicy::listable($u, $a), 404, EntityScope::GONE);

        return $a;
    }

    /** السجلُّ الذي عليه الورقة @return array{0: string, 1: string} */
    public static function on(Document|Attachment $paper): array
    {
        return $paper instanceof Document ? [Document::MODULE, (string) $paper->id] : [(string) $paper->module, (string) $paper->record_id];
    }

    /** يُوسم ما على سجلِّ شركةٍ مفعَّلة، أو سجلٍّ بلا شركةٍ حين تكون في شركاته شركةٌ مفعَّلة */
    public static function mayMark(?User $u, string $module, string $recordId): bool
    {
        if (! SchemaCache::hasColumn('documents', 'privileged_at') || ! self::decides($u, $module, $recordId)) return false;
        $company = RecordCompany::of($module, $recordId);

        return CompanyFeatures::onlyEnabled(EntityScope::FEATURE, $company === null ? hub_company_ids($u) : [$company]) !== [];
    }

    /** ويُرفع ولو أُطفئت القدرة: لا تبقى ورقةٌ مغلقةً بلا باب */
    public static function mayLift(?User $u, string $module, string $recordId): bool
    {
        return self::decides($u, $module, $recordId);
    }

    /** القضايا التي قد تكون الورقةُ عنها: قضايا شركةِ السجل التي يقرؤها @return array<string, string> */
    public static function cases(User $u, string $module, string $recordId): array
    {
        $company = $module === LegalCase::MODULE || ! self::namesCases($u, 'companyId') ? null : RecordCompany::of($module, $recordId);

        return $company === null ? [] : (hub_read(LegalCase::MODULE, $u)?->where('company_id', $company)->orderByDesc('created_at')->orderBy('id')->limit(200)->pluck('title', 'id')->all() ?? []);
    }

    /** والقائمةُ قضايا الشركة نفسِها، فمن حُجبت عنه شركةُ القضية لا تُعرض عليه */
    private static function namesCases(User $u, string ...$and): bool
    {
        return ! FieldMask::hidden(LegalCase::MODULE, ['title', ...$and], $u);
    }

    /**
     * ما يُعرض عند أوراق سجلّ لحامل إذنها: أيَسِمُ ويرفع، وما كُتب على كلِّ ورقةٍ موسومة. ولغيره لا شيء.
     *
     * @param iterable<int, Document|Attachment> $papers
     * @return array{mark: bool, lift: bool, cases: array<string, string>, notes: array<string, array{by: string, on: string, why: string, case: ?string, same: array{at: list<array{module: string, id: string, name: string, url: string}>, unseen: int}}>}
     */
    public static function panel(?User $u, string $module, string $recordId, iterable $papers): array
    {
        if ($u === null || ! DocumentPolicy::opensPrivileged($u)) return ['mark' => false, 'lift' => false, 'cases' => [], 'notes' => []];
        $marked = collect($papers)->filter(fn ($p) => $p->privileged_at !== null);
        $names = $marked->isEmpty() ? collect() : User::withTrashed()->whereIn('id', $marked->pluck('privileged_by')->filter()->all())->pluck('name', 'id');
        $about = ($ids = $marked->pluck('privileged_for_case_id')->filter()->all()) === [] ? collect() : (hub_read(LegalCase::MODULE, $u)?->whereIn('id', $ids)->pluck('title', 'id') ?? collect());

        return ['mark' => $mark = self::mayMark($u, $module, $recordId), 'lift' => self::mayLift($u, $module, $recordId), 'cases' => $mark ? self::cases($u, $module, $recordId) : [],
            'notes' => $marked->mapWithKeys(fn ($p) => [(string) $p->id => ['by' => (string) ($names[$p->privileged_by] ?? 'شخصٌ غيرُ معروف'), 'on' => $p->privileged_at->format('Y-m-d'),
                'why' => (string) $p->privilege_reason, 'case' => isset($about[$p->privileged_for_case_id]) ? (self::namesCases($u) ? (string) $about[$p->privileged_for_case_id] : LawDates::UNNAMED) : null, 'same' => self::same($u, $p)]])->all()];
    }

    /**
     * الملفُّ نفسُه مرفوعاً على سجلٍّ آخر بلا وسم، فيقرؤه هناك من لا يعرف بهذه. يُسمّى ما يقرؤه هذا الحساب، ويُعدّ الباقي.
     *
     * @return array{at: list<array{module: string, id: string, name: string, url: string}>, unseen: int}
     */
    private static function same(User $u, Document|Attachment $paper): array
    {
        $sums = array_values(array_unique(array_filter($paper instanceof Attachment ? [$paper->checksum]
            : [$paper->getAttribute('privileged_sum'), ...DB::table('attachments')->where('module', Document::MODULE)->where('record_id', $paper->id)->orderBy('id')->pluck('checksum')->all()])));
        $files = $sums === [] ? collect() : DocumentPolicy::outward(Attachment::whereIn('checksum', $sums), 'attachments')->orderBy('created_at')->orderBy('id')->get(['module', 'record_id']);
        $at = [];
        foreach ($files->groupBy('module') as $m => $rows) {
            $m = (string) $m;
            $names = hub_read($m, $u)?->whereIn('id', $rows->pluck('record_id')->unique()->all())->orderBy('id')->pluck(hub_display_col($m), 'id') ?? collect();
            foreach ($names as $id => $name) $at[$m . $id] = ['module' => $m, 'id' => (string) $id, 'name' => hub_mod($m)['label'] . (hub_field_mode($u, $m, (string) hub_mod($m)['display']) === 'hide' ? '' : ': ' . $name), 'url' => route('m.show', [$m, $id]) . '#attachments'];
        }

        return ['at' => array_values($at), 'unseen' => $files->reject(fn ($f) => isset($at[$f->module . $f->record_id]))->count()];
    }

    // ── الفعل ──

    public static function mark(User $by, Document|Attachment $paper, string $reason, ?string $caseId = null): void
    {
        [$module, $record] = self::on($paper);
        abort_unless(self::mayMark($by, $module, $record), 403, 'وضعُ السرية المهنية لحامل إذنها على ما يعدّله');
        $reason = trim($reason);
        self::refuse(mb_strlen($reason) < 5, 'reason', 'اكتب السبب: عمَّ هذه الورقة، ومع أيِّ محامٍ.');
        // ما على قضيةٍ فهو عنها
        if ($module === LegalCase::MODULE) $caseId = $record;
        elseif (filled($caseId)) self::refuse(! isset(self::cases($by, $module, $record)[$caseId]), 'case', 'اختر قضيةً من شركة السجل نفسِه.');

        DB::transaction(function () use ($by, $paper, $reason, $caseId) {
            $row = self::locked($paper);
            self::refuse($row->privileged_at !== null || ($row instanceof Attachment && DocumentPolicy::privileged($row)), 'reason', 'هذه الورقةُ سريةٌ مهنياً أصلاً.');
            $row->forceFill(['privileged_at' => now(), 'privileged_by' => $by->id, 'privilege_reason' => hub_fit($reason, 500), 'privileged_for_case_id' => $caseId ?: null]);
            if ($row instanceof Document) {
                $at = self::namedBy($row);
                self::refuse($at !== null, 'reason', "الوثيقةُ مربوطةٌ بسجلٍّ في «{$at}» يذكرها لمن يقرؤه. افصلها عنه أولاً.");
                $row->forceFill(['privileged_sum' => self::sum($row->att_id), 'audience' => Document::AUDIENCE_INTERNAL]);
            }
            self::write($row, self::MARKED);
            self::unread($row);
        });
        self::settle();
        self::sumLinks();
    }

    /** ورقةٌ وُلدت سرية: رأيٌ كتبه مستشارٌ للشركة. في المعاملة التي رفعتها، فلا يقرؤها أحدٌ بلا وسم */
    public static function born(Attachment $a, User $by, string $reason, ?string $caseId = null): void
    {
        $a->forceFill(['privileged_at' => now(), 'privileged_by' => $by->id, 'privilege_reason' => hub_fit($reason, 500), 'privileged_for_case_id' => $caseId]);
        DocumentPolicy::forget();
        self::write($a, self::MARKED);
        DB::afterCommit(self::settle(...));
    }

    public static function lift(User $by, Document|Attachment $paper, string $reason): void
    {
        [$module, $record] = self::on($paper);
        abort_unless(self::mayLift($by, $module, $record), 403, 'رفعُ السرية المهنية لحامل إذنها على ما يعدّله');
        $reason = trim($reason);
        self::refuse(mb_strlen($reason) < 5, 'reason', 'اكتب لماذا تُرفع. من بعدها يراها كلُّ من يرى سجلَّها.');

        DB::transaction(function () use ($paper, $reason) {
            $row = self::locked($paper);
            self::refuse($row->privileged_at === null, 'reason', $row instanceof Attachment && DocumentPolicy::privileged($row)
                ? 'سريتُها من الوثيقة التي هي ملفُّها، فتُرفع عنها.' : 'هذه الورقةُ ليست سريةً مهنياً.');
            StepUp::demand('action:law:lift');   // من بعده يراها كلُّ من يرى سجلَّها
            $was = $row->privilege_reason;
            $row->forceFill(['privileged_at' => null, 'privileged_by' => null, 'privilege_reason' => null, 'privileged_for_case_id' => null] + ($row instanceof Document ? ['privileged_sum' => null] : []));
            self::write($row, self::LIFTED, ['reason' => hub_fit($reason, 300)], ['كان سببُها' => $was]);
        });
        self::settle();
    }

    /** يُكتب قبل أن تُعطى الورقة، فإن لم يُكتب لم تُعطَ. ومرّةً للطلب الواحد */
    public static function opened(Document|Attachment $paper): void
    {
        if (! ($paper instanceof Attachment ? DocumentPolicy::privileged($paper) : DocumentPolicy::privilegedDocument((string) $paper->getKey()))) return;
        $once = 'privileged.' . $paper->getKey();
        if (request()->attributes->has($once)) return;
        self::log(self::OPENED, $paper);
        request()->attributes->set($once, true);
    }

    // ── ما تسأله المخارج ──

    /** الورقةُ السريةُ مهنياً التي هذا المسارُ ملفُّها، أو null. ومنه المصغَّرةُ والمحذوف */
    public static function ofPath(string $path): Document|Attachment|null
    {
        if (! SchemaCache::hasColumn('attachments', 'privileged_at')) return null;
        foreach (Attachment::query()->withTrashed()->where(fn ($w) => $w->where('path', $path)->orWhere('thumb_path', $path))->orderBy('id')->get() as $a) {
            if (DocumentPolicy::privileged($a)) return $a;
        }

        return Document::query()->withTrashed()->where('att_id', $path)->whereNotNull('privileged_at')->orderBy('id')->limit(1)->get()->get(0);
    }

    /** أهذا المحتوى نفسُه محتوى ورقةٍ سريةٍ مهنياً؟ بصمتُه لا اسمُه: من نزّلها ثم رفعها إلى رابطٍ رفع الورقةَ نفسَها */
    public static function heldContent(?string $sha256): bool
    {
        return filled($sha256) && self::heldAmong([$sha256]) !== [];
    }

    /** ما هو منها محتوى ورقةٍ سريةٍ مهنياً @param list<string> $sums @return array<string, true> */
    public static function heldAmong(array $sums): array
    {
        $sums = array_values(array_unique(array_filter($sums)));
        if ($sums === [] || ! SchemaCache::hasColumn('attachments', 'privileged_at')) return [];
        $papers = DB::table('documents')->whereNotNull('privileged_at');

        return array_fill_keys([
            ...(clone $papers)->whereIn('privileged_sum', $sums)->pluck('privileged_sum')->all(),
            ...DB::table('attachments')->whereIn('checksum', $sums)->whereNotIn('id', AdviserQuestion::repeated())->where(fn ($w) => $w->whereNotNull('privileged_at')
                ->orWhere(fn ($x) => $x->where('module', Document::MODULE)->whereIn('record_id', $papers->select('id'))))->pluck('checksum')->all(),
        ], true);
    }

    /** لماذا لا يشير سجلٌّ إلى هذه الوثيقة، أو null. ومن لا يعرف بها يأخذ جوابَ وثيقةٍ لا وجودَ لها */
    public static function bars(string $documentId, string $unknown): ?string
    {
        if (! DocumentPolicy::privilegedDocument($documentId)) return null;

        return DocumentPolicy::opensPrivileged(auth()->user()) ? 'هذه الوثيقةُ سريةٌ مهنياً، فلا يشير إليها سجلٌّ يقرؤه غيرُ أهلها.' : $unknown;
    }

    /**
     * ما يُكتب في قيد تدقيقٍ على مرفق، بعد فعله: وحدتُه وسجلُّه واسمُه. والسريُّ مهنياً بلا اسمٍ وبلا سجلّ.
     *
     * @param array<string, mixed> $extra
     * @return array{0: ?string, 1: ?string, 2: string, 3: array<string, mixed>}
     */
    public static function trail(Attachment $a, array $extra = []): array
    {
        return DocumentPolicy::privileged($a)
            ? [null, null, self::NAMELESS, $extra + ['company_id' => RecordCompany::of((string) $a->module, (string) $a->record_id)]]
            : [$a->module, $a->record_id, (string) $a->original_name, $extra];
    }

    /** قيودُ التدقيق التي تسمّي ورقةً سريةً مهنياً لا يقرؤها من لا يعرف بها */
    public static function audits($q, ?User $u)
    {
        if (DocumentPolicy::opensPrivileged($u) || ! SchemaCache::hasColumn('attachments', 'privileged_at')) return $q;

        // والمستشارُ لا يُكتب له هذان الفعلان إلا على ورقةٍ سريةٍ سُلّمت إليه أو رأيٍ رفعه، واسمُه على القيد يقول أيَّهما
        return $q->where('audits.action', '!=', AdviserDesk::HELD)
            ->whereNot(fn ($w) => $w->whereIn('audits.action', [self::OPENED, self::MARKED])->whereIn('audits.user_id', User::advisers()))
            ->whereNotExists(fn ($d) => $d->selectRaw('1')->from('documents as held_doc')->whereColumn('held_doc.id', 'audits.record_id')
            ->where('audits.module', Document::MODULE)->whereNotNull('held_doc.privileged_at'))
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('attachments as held_att')->whereColumn('held_att.record_id', 'audits.record_id')
                ->whereColumn('held_att.module', 'audits.module')->whereNotNull('held_att.privileged_at')
                ->where(fn ($n) => $n->whereColumn('held_att.original_name', 'audits.name')->orWhere('audits.action', self::CLASSIFIED)))
            ->whereNotExists(fn ($p) => self::asked($p)->whereColumn('held_req.id', 'audits.record_id')->where('audits.module', self::REQUESTS));
    }

    // ── طلباتُ الموافقة ──

    /** عنوانُ الطلب يسمّي ما يُعدَّل، وفيه ما سيُكتب: ليس في «الموافقات» لمن لا يعرف بالورقة */
    public static function requests($q, ?User $u)
    {
        return DocumentPolicy::opensPrivileged($u) || ! SchemaCache::hasColumn('documents', 'privileged_at') ? $q
            : $q->whereNotExists(fn ($d) => $d->selectRaw('1')->from('documents as held_on')->whereColumn('held_on.id', 'approvals.record_id')
                ->where('approvals.mod', Document::MODULE)->whereNotNull('held_on.privileged_at'));
    }

    /** أسجلٌّ يحمل اسمَ ورقةٍ سرية: هي نفسُها، أو طلبُ موافقةٍ عليها؟ */
    public static function names(string $module, Model $m): bool
    {
        return match ($module) {
            Document::MODULE => DocumentPolicy::privilegedDocument((string) $m->getKey()),
            self::REQUESTS => $m->getAttribute('mod') === Document::MODULE && DocumentPolicy::privilegedDocument((string) $m->getAttribute('record_id')),
            default => false,
        };
    }

    /** ما سمّاها فيما كُتب من إشعارات: هي، وطلباتُ الموافقة عليها @return array<string, true> */
    public static function named(): array
    {
        $papers = DocumentPolicy::privilegedDocuments();

        return $papers === [] ? [] : $papers + self::asked(DB::query())->pluck('held_req.id')->mapWithKeys(fn ($id) => [(string) $id => true])->all();
    }

    private static function asked($q)
    {
        return $q->select('held_req.id')->from('approvals as held_req')->join('documents as held_on', 'held_on.id', '=', 'held_req.record_id')
            ->where('held_req.mod', Document::MODULE)->whereNotNull('held_on.privileged_at');
    }

    // ── داخلي ──

    /** الصفُّ مقفلاً وكما هو الآن */
    private static function locked(Document|Attachment $paper): Document|Attachment
    {
        DocumentPolicy::forget();

        return $paper instanceof Document
            ? Document::whereKey($paper->id)->lockForUpdate()->firstOrFail()
            : Attachment::whereKey($paper->id)->lockForUpdate()->firstOrFail();
    }

    /** بلا أحداث: `Auditable` و`HasVersions` يكتبان الأعمدةَ المتغيّرة، ومنها السبب @param array<string, mixed> $extra @param array<string, ?string> $after */
    private static function write(Document|Attachment $row, string $action, array $extra = [], array $after = []): void
    {
        $row->saveQuietly();
        self::log($action, $row, $extra, $after);
    }

    /** @param array<string, mixed> $extra @param array<string, ?string> $after */
    private static function log(string $action, Document|Attachment $paper, array $extra = [], array $after = []): void
    {
        [$module, $record] = self::on($paper);
        // بلا وحدةٍ ولا سجلّ: يقرؤه حاملُ راية التدقيق وحدَه، ولا يظهر في خطِّ السجل ولا في «آخر النشاطات»
        hub_audit($action, null, null, self::NAMELESS, $extra + ['company_id' => RecordCompany::of($module, $record),
            'after' => ['paper' => (string) $paper->getKey(), 'kind' => $paper->getTable()] + $after]);
    }

    /** أيُّ وحدةٍ فيها سجلٌّ يشير إلى هذه الوثيقة بحقلٍ من حقوله؟ */
    private static function namedBy(Document $d): ?string
    {
        foreach (hub_modules() as $def) {
            foreach ($def['fields'] ?? [] as $f) {
                if (($f['type'] ?? '') !== 'ref' || ($f['ref'] ?? '') !== Document::MODULE || ! empty($f['multi'])) continue;
                if (DB::table((string) $def['table'])->where((string) $f['col'], $d->id)->whereNull('deleted_at')->exists()) return (string) $def['label'];
            }
        }

        return null;
    }

    /** بصمةُ ملفٍّ محفوظ، مفتوحاً. ورابطٌ خارجيٌّ في الحقل لا بصمةَ له */
    public static function sum(?string $path): ?string
    {
        if (blank($path) || str_contains($path, '..') || str_contains($path, '://')) return null;
        $abs = Storage::disk('local')->path($path);

        return is_file($abs) ? (hash_file('sha256', KeptFile::at($abs)) ?: null) : null;
    }

    /** نصٌّ استُخرج منها لنموذجٍ أو فُهرس له يُمحى مع القرار، لا في جولةٍ تأتي */
    private static function unread(Document|Attachment $row): void
    {
        $files = $row instanceof Attachment ? [$row->id] : DB::table('attachments')->where('module', Document::MODULE)->where('record_id', $row->id)->orderBy('id')->pluck('id')->all();
        $was = SchemaCache::hasTable('attachment_texts') ? DB::table('attachment_texts')->whereIn('attachment_id', $files)->delete() : 0;
        if ($row instanceof Document && PhpVectorStore::hasTable()) Brain::store()->forget(Document::MODULE, (string) $row->id);
        // ومرفقٌ: مقاطعُه وحدَها من سجلّه
        if ($row instanceof Attachment && $row->record_id && PhpVectorStore::hasTable()) {
            $all = array_keys(Brain::store()->hashes((string) $row->module, (string) $row->record_id));
            Brain::store()->forget((string) $row->module, (string) $row->record_id, array_values(array_filter($all, fn ($k) => ! str_starts_with((string) $k, BrainFiles::PREFIX . $row->id . '#'))));
        }
        // وما كتبه نموذجٌ عن المشروع بعد أن قرأها: يُبنى في الجولة التالية بلاها
        $project = match (true) {
            $row instanceof Document => $row->project_id,
            $row->module === 'projects' => $row->record_id,
            $row->module === Document::MODULE => DB::table('documents')->where('id', $row->record_id)->value('project_id'),
            default => null,
        };
        if ($was && $project !== null && SchemaCache::hasTable('project_understanding')) DB::table('project_understanding')->where('project_id', $project)->delete();
    }

    /** روابطُ مشاركةٍ أُنشئت قبل أن تُحفظ بصمةُ ملفِّها: تُحسب الآن، فيُعرف منها ما يحمل ورقةً كهذه */
    private static function sumLinks(): void
    {
        foreach (ShareLink::whereNull('checksum')->where('revoked', false)->orderBy('id')->get() as $l) rescue(fn () => $l->summed());
    }

    /** ما حُسب أو نُسخ قبل القرار لا يبقى بعده */
    private static function settle(): void
    {
        DocumentPolicy::forget();
        foreach (['documents', 'attachments', 'document_access_rules'] as $t) hub_data_bump($t);
        hub_expiry_bust();
        Cache::forget(DataQuality::SCAN);   // وفيه أسماء
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
