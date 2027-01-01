<?php

namespace App\Support\Insights\Duties;

use App\Models\Attachment;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Duties\Filings\FilingPapers;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * **أدلّةُ سجلّاتٍ كثيرةٍ بقراءةٍ واحدة، وأيُّها قائم.** القولُ والتقديرُ لا يُعدّان دليلاً هنا، وكذلك ما سُحب أو انتهى أو
 * تغيّر مصدرُه، وما هو لشركةٍ أخرى، وما لم يبدأ سريانُه، وما لا تاريخَ له، وسجلٌّ من نوعٍ لا يُثبت (`PROVES`)، وملفٌّ ليس على
 * القرص. والحكمُ واحدٌ لكلِّ القرّاء؛ أمّا اسمُ الوثيقة وتاريخُها فلمن يراها (`Evidence::read`، `hiddenFrom`).
 *
 * والقرصُ لا يُسأل لكلِّ صفٍّ في قائمة: يُسأل عند الإسناد وفي الرصد اليوميّ وحين يُطلب الملفُّ فلا يوجد، ويُحفظ الجوابُ بيومه.
 */
final class Proof
{
    /** ما يُثبت: عمودا بدايةِ السريان ونهايتِه، وحقلاهما (من حُجب عنه أحدُهما لا يُقال له تاريخ)، والحالةُ التي يُعتدّ به فيها */
    private const PROVES = [
        'attachments' => ['from' => 'issued_at', 'to' => 'expires_at'],
        'files' => ['from' => 'issue_date', 'to' => 'expiry', 'keys' => ['from' => 'issueDate', 'to' => 'expiry'], 'state' => 'doc_status', 'not' => ['منتهي', 'ملغى']],
        'contracts' => ['from' => 'date_start', 'to' => 'date_end', 'keys' => ['from' => 'start', 'to' => 'end'], 'state' => 'status', 'is' => ['ساري']],
        'ip' => ['from' => 'reg_date', 'to' => 'expiry', 'keys' => ['from' => 'regDate', 'to' => 'expiry'], 'state' => 'status', 'is' => ['مسجلة']],
        'fin' => ['from' => 'date', 'to' => null, 'keys' => ['from' => 'date'], 'state' => 'state', 'is' => ['مدفوعة']],
    ];

    /** وما يُثبت زوالَ خطرٍ فوق ذلك: عملٌ تمّ */
    private const MENDS = [
        'tasks' => ['from' => null, 'to' => null, 'state' => 'status', 'is' => ['منجزة', 'مكتملة']],
        'changes' => ['from' => null, 'to' => null, 'state' => 'status', 'is' => ['منفّذ']],
        'restores' => ['from' => 'test_date', 'to' => null, 'keys' => ['from' => 'testDate'], 'state' => 'status', 'is' => ['نجحت كاملة']],
    ];

    public const UNDATED = 'بلا تاريخ: لا تاريخَ وثيقةٍ ولا سريان';

    /**
     * إيصالُ تقديمٍ عن شركةٍ كان لها السجلُّ ليس من أدلّة من صار له، ولا يُقال لهم إنّ له دليلاً.
     *
     * @param  list<string>  $ids
     * @param  ?string  $for  تُسأل عن أدلّةٍ أُسندت وهو لهذه الشركة، أيّاً كانت شركتُه الآن
     * @return array<string, list<array{id: string, key: string, stands: bool, until: ?string, on: ?string, why: ?string, added: string, own: bool}>>
     */
    public static function of(string $module, array $ids, ?string $for = null): array
    {
        return array_map(fn (array $of) => array_values(array_map(fn (array $p) => array_diff_key($p, ['foreign' => 1]), array_filter($of, fn (array $p) => ! $p['foreign']))), self::judged($module, $ids, $for));
    }

    /** @param list<string> $ids @return array<string, list<array{id: string, key: string, stands: bool, until: ?string, on: ?string, why: ?string, added: string, own: bool, foreign: bool}>> */
    private static function judged(string $module, array $ids, ?string $for = null): array
    {
        $out = array_fill_keys($ids, []);
        foreach (array_chunk($ids, 500) as $some) {
            $links = EvidenceLink::where('module', $module)->whereIn('record_id', $some)->whereNull('withdrawn_at')->where('role', 'supports')
                ->whereIn('kind', Evidence::CHECKABLE)->orderBy('created_at')->orderBy('id')->get();
            if ($links->isEmpty()) continue;
            $src = Evidence::sources($links);
            $stale = Evidence::staleMany($links, $src);
            $mine = self::companies(DB::table((string) hub_mod($module)['table'])->whereIn('id', $links->pluck('record_id')->unique()->values())->get()->keyBy('id'));
            if ($for !== null) $mine = array_fill_keys($some, $for);
            $filed = $module === ComplianceItem::MODULE ? FilingPapers::companies($links->where('kind', Evidence::FILE)->pluck('source_id')->filter()->unique()->values()->map('strval')->all()) : [];
            $theirs = array_map(fn ($rows) => self::companies($rows), array_diff_key($src, ['attachments' => 1]));
            foreach ($links as $e) {
                /** @var EvidenceLink $e */
                $m = (string) $e->source_module;
                $row = $src[$m][$e->source_id] ?? null;
                $how = self::proves($module, $m);
                $at = fn (string $end) => ($col = $how[$end] ?? null) !== null && filled($row->{$col} ?? null) ? substr((string) $row->{$col}, 0, 10) : null;
                // الأقربُ من التاريخين: ما كُتب عند الإسناد وما في سجلّ الوثيقة
                $ends = array_filter([$e->valid_until?->toDateString(), $at('to')]);
                $until = $ends === [] ? null : min($ends);
                // وتاريخُ السجلّ هو الحَكَم. وما حُفظ مخالفاً له قبل أن يُمنع (`link`) يُقرأ بالأقدم من التاريخين
                [$typed, $own] = [$e->seen_on?->toDateString(), $at('from')];
                $on = $typed !== null && $own !== null ? min($typed, $own) : $typed ?? $own;
                $today = today()->toDateString();
                $begins = (string) ($own ?? $on);
                [$a, $b] = [$mine[(string) $e->record_id] ?? null, $theirs[$m][(string) $e->source_id] ?? null];
                $foreign = $e->kind === Evidence::FILE && isset($filed[(string) $e->source_id]) && $filed[(string) $e->source_id] !== $a;
                $why = match (true) {
                    $stale[$e->id] !== null => $stale[$e->id],
                    $e->kind === 'record' && ! self::fits($how, $row) => 'سجلٌّ لا يُثبت: ' . (hub_mod($m)['label'] ?? $m) . (filled($row->{$how['state'] ?? ''} ?? null) ? '، حالتُه «' . $row->{$how['state']} . '»' : ''),
                    $e->kind === Evidence::FILE && ($row->module !== $module || (string) $row->record_id !== (string) $e->record_id) => 'نُقل الملفُّ إلى سجلٍّ آخر',
                    $foreign => 'إيصالُ تقديمٍ عن شركةٍ كان لها السجلّ',
                    $a !== null && $b !== null && $a !== $b => 'صار لشركةٍ أخرى',
                    $e->file_found === false => 'الملفُّ غيرُ موجودٍ على القرص',
                    $begins > $today => 'لم يبدأ سريانُه بعد: ' . $begins,
                    $until !== null && $until < $today => 'انتهت صلاحيته في ' . $until,
                    isset(DutyBook::SOURCES[$module]) && $until === null && $on === null => self::UNDATED,
                    default => null,
                };
                $out[(string) $e->record_id][] = ['id' => (string) $e->id, 'key' => $m . ':' . $e->source_id, 'stands' => $why === null, 'until' => $until, 'on' => $on, 'why' => $why, 'added' => $e->created_at->toDateTimeString(), 'own' => $own !== null, 'foreign' => $foreign];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function proves(string $module, string $source): ?array
    {
        return self::PROVES[$source] ?? ($module === 'issues' ? self::MENDS[$source] ?? null : null);
    }

    /** @param array<string, mixed>|null $how */
    private static function fits(?array $how, ?object $row): bool
    {
        if ($how === null || $row === null) return false;
        $state = isset($how['state']) ? (string) ($row->{$how['state']} ?? '') : '';

        return isset($how['is']) ? in_array($state, $how['is'], true) : ! in_array($state, $how['not'] ?? [], true);
    }

    /** أيصلح هذا السجلُّ دليلاً على سجلٍّ من هذه الوحدة؟ لمن يُسنده، قبل أن يُحفظ */
    public static function refuses(string $module, string $link): ?string
    {
        if (preg_match('~(?:^|/)m/([a-z0-9_]+)/~i', $link, $m) !== 1 || hub_mod($m[1]) === null || self::proves($module, $m[1]) !== null) return null;

        return '«' . (hub_mod($m[1])['label'] ?? $m[1]) . '» لا تُثبت ' . ($module === 'issues' ? 'زوالَ خطر' : 'التزاماً') . '. اربط وثيقةً أو عقداً سارياً أو مستنداً مدفوعاً، أو ارفع الملف.';
    }

    /** شركةُ كلِّ صفّ، من عموده وإلا من مشروعه، بقراءةٍ واحدة @param \Illuminate\Support\Collection<string, object> $rows @return array<string, string> */
    private static function companies($rows): array
    {
        $out = $via = [];
        foreach ($rows as $id => $r) {
            if (filled($r->company_id ?? null)) $out[(string) $id] = (string) $r->company_id;
            elseif (filled($r->project_id ?? null)) $via[(string) $id] = (string) $r->project_id;
        }
        if ($via === []) return $out;
        $of = DB::table('projects')->whereIn('id', array_values(array_unique($via)))->whereNotNull('company_id')->pluck('company_id', 'id');

        return $out + array_map('strval', array_filter(array_map(fn (string $p) => $of[$p] ?? null, $via)));
    }

    /**
     * ما لا يراه هذا القارئُ من هذه المصادر، فلا يُقال له تاريخُها. بقراءةٍ لكلِّ وحدة.
     *
     * @param  list<string>  $keys  `وحدة:معرّف`
     * @return array<string, true>
     */
    public static function hiddenFrom(User $u, array $keys): array
    {
        if ($keys === [] || hub_is_owner($u)) return [];
        $by = $out = [];
        foreach (array_unique($keys) as $k) {
            [$m, $id] = explode(':', $k, 2) + [1 => ''];
            $by[$m][] = $id;
        }
        foreach ($by as $m => $ids) {
            foreach (array_chunk($ids, 500) as $some) {
                if ($m === 'attachments') {
                    $seen = DocumentPolicy::filterListable($u, Attachment::withTrashed()->whereIn('id', $some)->orderBy('id')->get())
                        ->reject(fn (Attachment $a) => $a->field && hub_field_mode($u, (string) $a->module, (string) $a->field) === 'hide')->pluck('id')->map('strval')->all();
                } else {
                    $veiled = array_filter((self::PROVES + self::MENDS)[$m]['keys'] ?? [], fn (string $f) => hub_field_mode($u, $m, $f) === 'hide') !== [];
                    $seen = $veiled ? [] : (hub_read($m, $u)?->whereIn('id', $some)->pluck('id')->map('strval')->all() ?? []);
                }
                foreach (array_diff($some, $seen) as $id) $out[$m . ':' . $id] = true;
            }
        }

        return $out;
    }

    // ── القرص ──

    /** ملفّاتُ هذه الأدلّة: أموجودةٌ على القرص؟ يُحفظ الجوابُ بيومه @param Collection<int, EvidenceLink> $links */
    public static function look(Collection $links): void
    {
        $src = Evidence::sources($links->whereIn('source_module', ['attachments', 'files']));
        $found = ['1' => [], '0' => []];
        $down = [];
        foreach ($links as $e) {
            $row = $src[$e->source_module][$e->source_id] ?? null;
            $path = (string) ($e->source_module === 'files' ? ($row->att_id ?? '') : ($row->path ?? ''));
            // وثيقةٌ سجلُّها بلا ملفّ، أو رابطُ خارجٍ: لا شيءَ يُنظر فيه
            if ($path === '' || ($e->source_module === 'files' && ! str_starts_with($path, 'hub/'))) continue;
            $disk = $e->source_module === 'files' ? 'local' : (string) ($row->disk ?: 'local');
            if (isset($down[$disk])) continue;
            try {
                $on = Storage::disk($disk)->exists($path) || ($e->source_module === 'files' && Storage::disk('public')->exists($path));
            } catch (\Throwable) {
                $down[$disk] = true;   // قرصٌ لا يُبلَغ الآن ليس ملفّاً مفقوداً: يبقى ما كان معروفاً

                continue;
            }
            $found[$on ? '1' : '0'][] = $e->id;
        }
        foreach ($found as $is => $ids) foreach (array_chunk($ids, 500) as $some) EvidenceLink::whereIn('id', $some)->update(['file_found' => (bool) $is, 'file_checked_on' => today()]);
        if ($found['0'] !== [] || $found['1'] !== []) hub_data_bump('evidence_links');
    }

    /** الرصدُ اليوميّ: كلُّ أدلّة سجلّات هذه الشركة */
    public static function lookCompany(string $companyId): void
    {
        foreach (self::MODULES as $module) {
            $of = DB::table((string) hub_mod($module)['table'])->select('id')->whereNull('deleted_at')->where(fn ($w) => $w->where('company_id', $companyId)
                ->when($module === 'issues', fn ($q) => $q->orWhere(fn ($n) => $n->whereNull('company_id')->whereIn('project_id', DB::table('projects')->select('id')->where('company_id', $companyId)))));
            EvidenceLink::where('module', $module)->whereNull('withdrawn_at')->whereIn('source_module', ['attachments', 'files'])->whereIn('record_id', $of)->chunkById(500, fn ($some) => self::look($some));
        }
    }

    /** طُلب الملفُّ فلم يوجد: كلُّ ما يستند إليه يسقط الآن لا غداً */
    public static function lost(Attachment $a): void
    {
        EvidenceLink::where('source_module', 'attachments')->where('source_id', $a->getKey())->update(['file_found' => false, 'file_checked_on' => today()]);
        hub_data_bump('evidence_links');
    }

    /** السجلّاتُ التي يُسند إليها دليلٌ من هنا */
    public const MODULES = ['compliance', 'obligations', 'issues'];

    /** أيُسند هذا المستخدمُ دليلاً إلى هذا السجلّ؟ بابُ الإرفاق القائم نفسُه */
    public static function mayAttach(?User $u, string $module, Model $record): bool
    {
        return $u !== null && ! hub_is_client($u) && in_array($module, self::MODULES, true) && (hub_can($u, $module, 'e') || hub_can($u, $module, 'attach'))
            && CompanyFeatures::on(DutyBook::FEATURE, RecordCompany::of($module, $record))
            && hub_scope($record->newQuery(), $module, $u)->whereKey($record->getKey())->exists();
    }

    /** أيكتب الموعدَ القادم؟ لمن يملك تعديلَ حقله @return bool */
    public static function mayMove(User $u, string $module, Model $record): bool
    {
        return isset(DutyBook::SOURCES[$module]) && hub_can($u, $module, 'e') && ! hub_needs_approval($u, $module, 'e') && hub_field_mode($u, $module, 'due') === '' && self::mayAttach($u, $module, $record);
    }

    /**
     * يرفع ملفّاً ويسنده دليلاً بتاريخه وسريانه، وينقل الموعدَ إن كتب صاحبُه موعداً تالياً. كلُّه أو لا شيء.
     *
     * @param  array{issued_at?: ?string, valid_until?: ?string, note?: ?string, next_due?: ?string}  $in
     */
    public static function upload(User $u, string $module, Model $record, UploadedFile $file, array $in): EvidenceLink
    {
        abort_unless(self::mayAttach($u, $module, $record), 403, 'إسنادُ الدليل يحتاج تعديلَ السجلّ أو صلاحيةَ «إرفاق الملفات»');
        $next = filled($in['next_due'] ?? null) ? (string) $in['next_due'] : null;
        abort_if($next !== null && ! self::mayMove($u, $module, $record), 403, 'نقلُ الموعد يحتاج تعديلَ السجلّ');

        return DB::transaction(function () use ($u, $module, $record, $file, $in, $next) {
            // القفلُ قبل القراءة: رفعان معاً يقرآن واحداً بعد الآخر
            DB::table($record->getTable())->where('id', $record->getKey())->lockForUpdate()->value('id');
            // الملفُّ نفسُه مرّتين نقرةٌ مكرّرة لا دليلٌ ثانٍ
            $same = EvidenceLink::where('module', $module)->where('record_id', $record->getKey())->whereNull('withdrawn_at')
                ->where('source_module', 'attachments')->where('source_value', (string) hash_file('sha256', $file->getRealPath()))->pluck('source_id')->map('strval')->all();
            // وما رُفع إيصالاً لتقديمِ شركةٍ أخرى ليس من أدلّة هذه، ولا يُقال لها
            $company = (string) RecordCompany::of($module, $record);
            $same = array_diff($same, array_keys(array_filter(FilingPapers::companies($same), fn (string $c) => $c !== $company)));
            if (Attachment::query()->whereIn('id', $same)->exists()) throw ValidationException::withMessages(['file' => 'هذا الملفُّ نفسُه مُسنَدٌ إلى السجلّ. اسحبه أوّلاً إن أردت تغييرَ تاريخه.']);
            [$a] = AttachmentService::attach($module, (string) $record->getKey(), [$file], ['note' => $in['note'] ?? null, 'issued_at' => $in['issued_at'] ?? null, 'expires_at' => $in['valid_until'] ?? null]);
            $e = Evidence::attachFile($u, $module, $record, $a, ['valid_until' => $in['valid_until'] ?? null, 'seen_on' => $in['issued_at'] ?? null, 'statement' => $in['note'] ?? null]);
            self::look(collect([$e]));
            if ($next !== null) $record->update(['due' => $next] + ($module === 'compliance' ? ['renewed_at' => today()] : []));

            return $e;
        });
    }

    /** ما يُربط دليلاً على سجلٍّ من هذه الوحدة، ممّا يفتحه هذا القارئ @return array<string, string> الوحدةُ ⇒ اسمُها */
    public static function linkable(User $u, string $module): array
    {
        $of = array_keys(array_diff_key(self::PROVES + ($module === 'issues' ? self::MENDS : []), ['attachments' => 1]));

        return array_map(fn (string $m) => (string) hub_mod($m)['label'], array_filter(array_combine($of, $of), fn (string $m) => hub_can($u, $m, 'v')));
    }

    /**
     * سجلٌّ يُربط دليلاً: من نوعٍ يُثبت، وملفُّه موجود. ويُحكم عليه بتاريخه المسجَّل، فلا يُكتب له غيرُه؛ ويُكتب لما لا تاريخَ
     * له. وما هو مسنَدٌ يبدّل تاريخَه من له سحبُه.
     *
     * @param  array{link: string, seen_on?: ?string, valid_until?: ?string}  $in
     */
    public static function link(User $u, string $module, Model $record, array $in): EvidenceLink
    {
        abort_unless(self::mayAttach($u, $module, $record), 403);
        if (($no = self::refuses($module, $in['link'])) !== null) throw ValidationException::withMessages(['link' => $no]);

        return DB::transaction(function () use ($u, $module, $record, $in) {
            $src = Evidence::source($u, $module, $record, $in['link']);
            $e = Evidence::attach($u, $module, $record, ['role' => 'supports', 'kind' => 'record', 'dated' => self::typed($u, $module, $src['source_module'], $src['source_id'], $in['seen_on'] ?? null)] + $in,
                mayChange: fn (EvidenceLink $is) => self::mayWithdraw($u, $module, $record, (string) $is->added_by));
            self::look(collect([$e]));

            return $e;
        });
    }

    /** ما يُحفظ من تاريخٍ كُتب لهذا السجلّ: لا شيءَ إن كان له تاريخُه، ويُردّ ما يخالفه. ومن حُجب عنه لا يُقال له ولا يُجرَّب عليه */
    private static function typed(User $u, string $module, string $source, string $id, ?string $on): ?string
    {
        $how = self::proves($module, $source);
        $own = blank($on) || ($how['from'] ?? null) === null ? null : DB::table((string) hub_mod($source)['table'])->where('id', $id)->value($how['from']);
        if (blank($own)) return filled($on) ? $on : null;
        $own = substr((string) $own, 0, 10);
        if (hub_field_mode($u, $source, $how['keys']['from']) === 'hide') throw ValidationException::withMessages(['seen_on' => 'تاريخُه مسجَّلٌ في مستنده. اتركه فارغاً.']);
        if ($on !== $own) throw ValidationException::withMessages(['seen_on' => "تاريخُه في سجلّه {$own}، ولا يُكتب له غيرُه. اتركه فارغاً، أو صحّحه في السجلّ نفسِه."]);

        return null;
    }

    /**
     * أدلّةُ السجلّ كما يراها هذا القارئ، ومعها سببُ ما لا يُعتدّ به وحقُّه في السحب، ومن أين يُفتح (`source`، و`null` لما زال). و`seen_on`
     * التاريخُ الذي حُكم به، ولا يُقال لمن حُجب عنه تاريخُ مصدره. للصفحة والجوال.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, withheld: bool}
     */
    public static function read(User $u, string $module, Model $record): array
    {
        $id = (string) $record->getKey();
        $all = Evidence::read($u, $module, $id);
        $judged = array_column(self::judged($module, [$id])[$id], null, 'id');
        // ما حُجب لأنّه لشركةٍ أخرى لا يُقال إنه هنا
        $here = array_diff_key($judged, $all['rows']->keyBy('id')->all());
        $told = $here === [] || array_filter($here, fn (array $p) => ! $p['foreign']) !== [];
        $dark = self::hiddenFrom($u, array_column($judged, 'key'));
        $of = EvidenceLink::whereIn('id', $all['rows']->pluck('id'))->get(['id', 'added_by', 'source_module', 'source_id'])->keyBy('id');
        $may = $all['rows']->isNotEmpty() && self::mayAttach($u, $module, $record);

        return ['rows' => $all['rows']->map(function (array $e) use ($u, $module, $may, $judged, $dark, $of) {
            $p = $judged[(string) $e['id']] ?? null;
            $veiled = $p !== null && isset($dark[$p['key']]);
            $why = $veiled && $p['why'] !== null ? 'لم يعد قائماً' : ($p['why'] ?? null);
            $on = $veiled && $p['own'] ? null : ($veiled ? $e['seen_on']?->toDateString() : ($p['on'] ?? null));
            $x = $of[$e['id']] ?? null;

            return ['stale' => $e['stale'] ?? $why, 'seen_on' => $on === null ? null : \Carbon\CarbonImmutable::parse($on), 'can_withdraw' => $may && self::undoes($u, $module, $x?->added_by), 'source' => $x === null || $e['link'] === null ? null : ['module' => (string) $x->source_module, 'id' => (string) $x->source_id]] + $e;
        }), 'withheld' => $all['withheld'] && $told];
    }

    /** يسحبه من أسنده، أو من يملك تعديلَ السجلّ بلا موافقة */
    public static function mayWithdraw(User $u, string $module, Model $record, ?string $addedBy): bool
    {
        return self::mayAttach($u, $module, $record) && self::undoes($u, $module, $addedBy);
    }

    /** بعد أن عُرف أن له الإسنادَ إلى هذا السجلّ: أهذا الدليلُ ممّا يسحبه؟ */
    private static function undoes(User $u, string $module, ?string $addedBy): bool
    {
        return $addedBy === (string) $u->id || (hub_can($u, $module, 'e') && ! hub_needs_approval($u, $module, 'e'));
    }

    public static function withdraw(User $u, string $module, Model $record, string $id): void
    {
        DB::transaction(function () use ($u, $module, $record, $id) {
            DB::table($record->getTable())->where('id', $record->getKey())->lockForUpdate()->value('id');
            $e = EvidenceLink::where('module', $module)->where('record_id', $record->getKey())->whereNull('withdrawn_at')->findOrFail($id);
            abort_unless(self::mayWithdraw($u, $module, $record, (string) $e->added_by), 403, 'يسحب الدليلَ من أسنده أو من يملك تعديلَ السجلّ');
            if ($record instanceof \App\Models\Issue && RiskClosure::rests($record->refresh(), $id)) {
                throw ValidationException::withMessages(['evidence' => 'الخطرُ مغلقٌ بهذا الدليل. أسنِد بديلاً عنه أو أعد فتحَ الخطر، ثم اسحبه.']);
            }
            Evidence::withdraw($u, $module, (string) $record->getKey(), $id);
        });
    }

    /** أله دليلٌ قائمٌ أُسند بعد هذه اللحظة، غيرُ هذا؟ */
    public static function stands(string $module, string $id, ?string $after = null, ?string $but = null): bool
    {
        foreach (self::of($module, [$id])[$id] as $p) if ($p['stands'] && $p['id'] !== $but && ($after === null || $p['added'] > $after)) return true;

        return false;
    }
}
