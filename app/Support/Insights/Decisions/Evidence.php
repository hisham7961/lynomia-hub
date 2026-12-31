<?php

namespace App\Support\Insights\Decisions;

use App\Models\Attachment;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Evidence/EvidenceDesk.php وConfidence.php
 *
 * الدليلُ رابطٌ إلى سجلٍّ في النظام، أو صفحةٌ عامة بيوم رؤيتها، أو قولٌ، أو تقديرٌ بطريقته. والدليلُ نفسُه
 * مرتين صفٌّ واحد. ومن لا يفتح السجلَّ يُقال له إن شيئاً حُجب، ولا يُقال ما هو.
 */
final class Evidence
{
    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    public const UNKNOWN = 'unknown';

    public const LEVELS = [self::HIGH => 'قوي', self::MEDIUM => 'متوسط', self::LOW => 'ضعيف', self::UNKNOWN => 'بلا دليل'];

    public const KINDS = ['record' => 'سجل في النظام', 'public' => 'صفحة عامة', 'statement' => 'قول', 'estimate' => 'تقدير'];

    /** ملفٌّ مرفقٌ بالسجلّ نفسِه، يُسند من بابه (`attachFile`) لا من قائمة الأنواع */
    public const FILE = 'file';

    public const AUDIT_ACTION = 'دليل';

    public const ROLES = ['supports' => 'يؤيّد', 'contradicts' => 'يعارض', 'context' => 'للسياق'];

    /** ما يُتحقَّق منه بفتحه، بخلاف قولٍ أو تقدير */
    public const CHECKABLE = ['record', 'public', self::FILE];

    /** تاريخا الدليل كما يُقالان في قيد تبديلهما */
    private const DATES = ['seen_on' => 'تاريخ الدليل', 'valid_until' => 'سارٍ حتى'];

    /** حقولٌ يصلح أن تُحفظ قيمتُها يومَ الإسناد */
    private const FIGURES = ['num', 'date', 'sel'];

    /**
     * @param  array<string, mixed>  $in  role, kind, option_id, link, field, statement, url, seen_on, valid_until (بعد التحقق). و`dated` تاريخُ سجلٍّ لا تاريخَ له (`Proof::link`)
     * @param  string|null  $company  شركةُ السجلّ إن كان خارجَ سجل الوحدات (بندُ تحليلٍ في خطة)
     * @param  (\Closure(EvidenceLink): bool)|null  $mayChange  أيبدّل تاريخَ ما هو مسنَد؟ وبلا هذا الوسيط: من يُسند يبدّل
     */
    public static function attach(User $user, string $module, Model $record, array $in, ?string $company = null, ?\Closure $mayChange = null): EvidenceLink
    {
        $row = ['module' => $module, 'record_id' => (string) $record->getKey(), 'option_id' => $in['option_id'] ?? null,
            'role' => $in['role'], 'kind' => $in['kind'], 'statement' => filled($in['statement'] ?? null) ? trim($in['statement']) : null,
            'valid_until' => $in['valid_until'] ?? null];
        $row += match ($in['kind']) {
            'record' => self::source($user, $module, $record, (string) ($in['link'] ?? ''), $in['field'] ?? null, $company) + ['seen_on' => $in['dated'] ?? null],
            'public' => ['url' => self::must($in, 'url', 'اكتب رابط الصفحة.'), 'seen_on' => self::must($in, 'seen_on', 'اكتب اليوم الذي رأيت فيه الصفحة.')],
            default => [],
        };
        if (! in_array($in['kind'], self::CHECKABLE, true)) {
            self::must($in, 'statement', $in['kind'] === 'estimate' ? 'اكتب التقدير وكيف حُسب.' : 'اكتب القول ومن قاله.');
        }

        return self::keep($user, $module, $row, $company, $mayChange);
    }

    /**
     * ملفٌّ رُفع على السجلّ يصير دليلاً عليه ببصمته، فتبديلُ الملفّ يُسقط الدليل.
     *
     * @param  array{valid_until?: ?string, seen_on?: ?string, statement?: ?string}  $in
     */
    public static function attachFile(User $user, string $module, Model $record, Attachment $file, array $in = []): EvidenceLink
    {
        abort_unless($file->module === $module && (string) $file->record_id === (string) $record->getKey(), 404);

        return self::keep($user, $module, ['module' => $module, 'record_id' => (string) $record->getKey(), 'option_id' => null, 'role' => 'supports', 'kind' => self::FILE,
            'source_module' => 'attachments', 'source_id' => (string) $file->id, 'source_value' => (string) $file->checksum,
            'statement' => filled($in['statement'] ?? null) ? trim((string) $in['statement']) : null, 'valid_until' => $in['valid_until'] ?? null, 'seen_on' => $in['seen_on'] ?? null]);
    }

    public static function kindLabel(string $kind): string
    {
        return $kind === self::FILE ? 'ملف مرفق' : self::KINDS[$kind];
    }

    /** قضيةُ القرار تكتب بفعلها، وغيرُها بفعل الدليل */
    private static function auditAs(string $module): string
    {
        return $module === 'decisions' ? DecisionCase::AUDIT_ACTION : self::AUDIT_ACTION;
    }

    /**
     * الدليلُ نفسُه مرّتين صفٌّ واحد: فراغُ الثانية لا يمحو تاريخاً، وتبديلُه لمن له ذلك وبقيدٍ يقول ما كان وما صار.
     *
     * @param  array<string, mixed>  $row
     * @param  (\Closure(EvidenceLink): bool)|null  $mayChange
     */
    private static function keep(User $user, string $module, array $row, ?string $company = null, ?\Closure $mayChange = null): EvidenceLink
    {
        $digest = self::digest($row);

        return DB::transaction(function () use ($user, $module, $row, $digest, $company, $mayChange) {
            $what = self::ROLES[$row['role']] . '، ' . self::kindLabel($row['kind']);
            $one = EvidenceLink::createOrFirst(['module' => $module, 'record_id' => $row['record_id'], 'digest' => $digest], $row + ['added_by' => $user->id]);
            // القفلُ قبل المقارنة: تبديلان معاً يقرأ ثانيهما ما كتبه الأوّل
            if (! $one->wasRecentlyCreated) $one = EvidenceLink::whereKey($one->id)->lockForUpdate()->firstOrFail();
            if ($one->wasRecentlyCreated || $one->withdrawn_at !== null) {
                // ما سُحب ثم أُعيد إسنادُه إسنادٌ جديد: تاريخُه ويومُه ومن أسنده الآن
                if ($one->withdrawn_at !== null) $one->update(['withdrawn_at' => null, 'withdrawn_by' => null, 'valid_until' => $row['valid_until'], 'seen_on' => $row['seen_on'] ?? null, 'created_at' => now(), 'added_by' => $user->id]);
                self::log($module, $row['record_id'], 'إسناد دليل: ' . $what, $company);

                return $one;
            }

            $new = array_filter(['seen_on' => $row['seen_on'] ?? null, 'valid_until' => $row['valid_until']], fn ($v, string $k) => filled($v) && $v !== $one->{$k}?->toDateString(), ARRAY_FILTER_USE_BOTH);
            if ($new === []) return $one;
            abort_unless($mayChange === null || $mayChange($one), 403, 'يبدّل تاريخَ الدليل من أسنده أو من يملك تعديلَ السجلّ');
            $said = fn (\Closure $v) => array_combine(array_map(fn (string $k) => self::DATES[$k], array_keys($new)), array_map($v, array_keys($new)));
            $diff = ['before' => $said(fn (string $k) => $one->{$k}?->toDateString()), 'after' => $said(fn (string $k) => $new[$k])];
            $one->update($new);
            self::log($module, $row['record_id'], 'تبديل تاريخ دليل: ' . $what, $company, $diff);

            return $one;
        });
    }

    public static function withdraw(User $user, string $module, string $recordId, string $id, ?string $company = null): void
    {
        $one = EvidenceLink::where('module', $module)->where('record_id', $recordId)->whereNull('withdrawn_at')->findOrFail($id);
        // ما لا يُرى لا يُسحب
        $it = collect([$one]);
        abort_if(self::shown($user, $one, self::sources($it), self::opened($it, $user), self::files($it, $user)) === null, 404);
        $one->update(['withdrawn_at' => now(), 'withdrawn_by' => $user->id]);
        self::log($module, $recordId, 'سحب دليل: ' . self::ROLES[$one->role] . '، ' . self::kindLabel($one->kind), $company);
    }

    /**
     * @param  bool  $words  أيقرأ هذا القارئ ما كُتب؟
     * @return array{rows: Collection<int, array>, withheld: bool, strength: array<string, array>}
     */
    public static function read($user, string $module, string $recordId, bool $words = true): array
    {
        $all = EvidenceLink::where('module', $module)->where('record_id', $recordId)->whereNull('withdrawn_at')
            ->orderBy('created_at')->orderBy('id')->get();

        return self::sift($user, $all, self::sources($all), self::opened($all, $user), self::files($all, $user), $words);
    }

    /**
     * ما حُجب عن هذا القارئ الآن من كلِّ دليل، ولو سُحب بعد أن قُرئ: null = لا يعرف به، و`name` و`value` حقلان حُجبا وحدَهما.
     *
     * @param  Collection<int, EvidenceLink>  $links
     * @return array<string, ?list<string>> بمعرّف الدليل
     */
    public static function hidden($user, Collection $links): array
    {
        [$src, $open, $files] = [self::sources($links), self::opened($links, $user), self::files($links, $user)];
        $out = [];
        foreach ($links as $e) {
            $s = self::shown($user, $e, $src, $open, $files);
            $display = $e->kind === 'record' ? (string) (hub_mod($e->source_module)['display'] ?? 'name') : null;
            $out[(string) $e->id] = $s === null ? null : array_keys(array_filter(['name' => $display !== null && hub_field_mode($user, $e->source_module, $display) === 'hide', 'value' => ($s['figure']['value'] ?? null) === '•••']));
        }

        return $out;
    }

    /** أدلّةُ سجلّاتٍ كثيرة بقراءةٍ واحدة لكلِّ وحدة @param Collection<int, EvidenceLink> $links @return array<string, array{rows: Collection<int, array>, withheld: bool, strength: array<string, array>}> بمعرّف السجل */
    public static function readMany($user, Collection $links, bool $words = true): array
    {
        [$src, $open, $files] = [self::sources($links), self::opened($links, $user), self::files($links, $user)];

        return $links->groupBy('record_id')->map(fn ($g) => self::sift($user, $g, $src, $open, $files, $words))->all();
    }

    /** @param Collection<int, EvidenceLink> $all @param array<string, Collection<string, object>> $src @param array<string, Collection<string, object>> $open @param array<string, array<string, mixed>> $files */
    private static function sift($user, Collection $all, array $src, array $open, array $files, bool $words): array
    {
        // ما سُحب لا يصل إلى هنا إلا من نسخةٍ ثُبِّت معها
        $stale = $all->mapWithKeys(fn ($e) => [$e->id => $e->withdrawn_at ? 'سُحب بعد اعتماد النسخة' : self::stale($e, $src[$e->source_module][$e->source_id] ?? null)]);
        $rows = $all->map(fn ($e) => ($s = self::shown($user, $e, $src, $open, $files)) === null ? null : $s + [
            'id' => $e->id, 'option' => $e->option_id, 'role' => $e->role, 'kind' => $e->kind, 'url' => $e->url,
            'statement' => $words ? $e->statement : ($e->statement === null ? null : '•••'),
            'seen_on' => $e->seen_on, 'valid_until' => $e->valid_until, 'added_at' => $e->created_at, 'stale' => $stale[$e->id]])->filter()->values();

        return ['rows' => $rows, 'withheld' => $rows->count() < $all->count(),
            'strength' => $all->groupBy(fn ($e) => (string) $e->option_id)->map(fn ($g) => self::strength($g, $stale))->all()];
    }

    /** دليلٌ كُتب لشركةٍ على سجلٍّ مشترك (ورقةُ فرصة) يُقيَّد عندها، فلا يظهر في أثر السجل لمن لا يقرؤها @param array<string, array<string, ?string>> $diff ما كان وما صار */
    private static function log(string $module, string $recordId, string $what, ?string $company, array $diff = []): void
    {
        $company === null ? hub_audit(self::auditAs($module), $module, $recordId, $what, $diff) : hub_audit(self::auditAs($module), 'okrs', null, $what, ['company_id' => $company] + $diff);
    }

    /** بصمةُ الدليل: الدليلُ نفسُه على الخيار نفسِه صفٌّ واحد، كُتب أو نُسخ مع جولةٍ جديدة @param array<string, mixed> $row */
    public static function digest(array $row): string
    {
        $same = ['option_id', 'role', 'kind', 'source_module', 'source_id', 'source_field', 'source_value', 'statement', 'url'];

        return hash('sha256', json_encode(array_map(fn ($k) => $row[$k] ?? null, array_combine($same, $same)), JSON_THROW_ON_ERROR));
    }

    /**
     * قوةُ الدليل درجةٌ بسببها لا نسبة، فلا أحد قاسها. والدرجةُ واحدةٌ لكل القرّاء.
     *
     * @param  Collection<int, EvidenceLink>  $links
     * @param  Collection<string, ?string>  $stale
     * @return array{level: string, because: string}
     */
    public static function strength(Collection $links, Collection $stale): array
    {
        $for = $links->where('role', 'supports');
        $fresh = $for->filter(fn ($e) => ($stale[$e->id] ?? null) === null);
        $checkable = $fresh->whereIn('kind', self::CHECKABLE)
            ->unique(fn ($e) => $e->kind === 'public' ? parse_url((string) $e->url, PHP_URL_HOST) : $e->source_module . ':' . $e->source_id)->count();
        [$at, $because] = match (true) {
            $for->isEmpty() => [3, ['قول بلا دليل.']],
            $checkable >= 2 => [0, ['أكثر من مصدر يمكن فتحه والتحقق منه.']],
            $checkable === 1 => [1, ['مصدر واحد يمكن التحقق منه.']],
            $fresh->isEmpty() => [2, ['كل ما يؤيده قديم أو تغيّر.']],
            default => [2, ['يستند إلى أقوال أو تقديرات.']],
        };
        if ($at < 3 && $links->where('role', 'contradicts')->isNotEmpty()) [$at, $because[]] = [$at + 1, 'وهناك ما يعارضه.'];
        if ($at < 2 && $fresh->count() < $for->count()) [$at, $because[]] = [$at + 1, 'وبعضه قديم أو تغيّر.'];

        return ['level' => array_keys(self::LEVELS)[$for->isEmpty() ? 3 : min(2, $at)], 'because' => implode(' ', $because)];
    }

    /** قوّةُ كلِّ سجلٍّ من أدلّته (قائمةُ فرصٍ أو بنودُ تحليل) @param Collection<int, EvidenceLink> $links @return array<string, array{level: string, because: string}> بمعرّف السجل */
    public static function strengths(Collection $links): array
    {
        $stale = self::staleMany($links);

        return $links->groupBy('record_id')->map(fn ($g) => self::strength($g, $stale))->all();
    }

    /**
     * أسماءُ الملفّات المرفقة لمن تُجيزها له قواعدُ الوثائق وحقلُها وسجلُّها، بقراءةٍ واحدةٍ لها ولكلِّ وحدةٍ تتبعها. وما غاب منها حُجب: يُقال
     * إن شيئاً حُجب ولا يُسمّى.
     *
     * @param  Collection<int, EvidenceLink>  $links
     * @return array<string, array{label: ?string, link: ?string, figure: null}>
     */
    private static function files(Collection $links, $user): array
    {
        $ids = $links->where('kind', self::FILE)->pluck('source_id')->filter()->unique()->values();
        if ($user === null || $ids->isEmpty()) return [];
        $out = [];
        $all = DocumentPolicy::filterListable($user, Attachment::withTrashed()->whereIn('id', $ids)->orderBy('id')->get())
            ->reject(fn (Attachment $a) => $a->field && hub_field_mode($user, (string) $a->module, (string) $a->field) === 'hide');
        foreach ($all->groupBy('module') as $module => $of) {
            $open = hub_read((string) $module, $user)?->whereIn('id', $of->pluck('record_id')->unique()->values())->pluck('id')->flip();
            foreach ($of as $a) if (isset($open[$a->record_id])) $out[(string) $a->id] = ['label' => (string) $a->original_name, 'link' => $a->trashed() ? null : route('att.view', $a->id), 'figure' => null];
        }

        return $out;
    }

    /** ما يُعرض من المصدر، أو null إن لم يكن لهذا القارئ أن يعرفه @param array<string, Collection<string, object>> $src @param array<string, Collection<string, object>> $open @param array<string, array<string, mixed>> $files */
    private static function shown($user, EvidenceLink $e, array $src, array $open, array $files): ?array
    {
        if ($e->kind === self::FILE) return $files[(string) $e->source_id] ?? null;
        if ($e->kind !== 'record') return ['label' => null, 'link' => null, 'figure' => null];
        $def = hub_mod($e->source_module);
        // المحذوفُ يبقى دليلاً زال أصلُه: يُقال لمن كان له أن يقرأ الوحدة، بلا اسمه
        if (! isset($open[$e->source_module])) return null;
        if (! $row = $open[$e->source_module][$e->source_id] ?? null) {
            return ! isset($src[$e->source_module][$e->source_id]) && hub_company_ids($user) === null && ! hub_scoped($user)
                ? ['label' => $def['label'] . ': سجلٌّ لم يعد موجوداً', 'link' => null, 'figure' => null] : null;
        }
        $field = self::field($e->source_module, $e->source_field);
        $display = hub_field_mode($user, $e->source_module, (string) ($def['display'] ?? 'name')) !== 'hide';

        return ['label' => $def['label'] . ($display ? ': ' . $row->{hub_display_col($e->source_module)} : ''),
            'link' => route('m.show', [$e->source_module, $e->source_id]),
            'figure' => ! $field ? null : ['label' => $field['label'],
                'value' => hub_field_mode($user, $e->source_module, $field['key']) === 'hide' ? '•••' : (string) $e->source_value]];
    }

    /**
     * لماذا لم يعد كلُّ دليلٍ كما كان، أو null. بقراءةٍ واحدةٍ لكلِّ وحدةِ مصدرٍ مهما كثرت الأدلّة.
     *
     * @param  Collection<int, EvidenceLink>  $links
     * @param  array<string, Collection<string, object>>|null  $src  ما قُرئ من `sources`
     * @return Collection<string, ?string>
     */
    public static function staleMany(Collection $links, ?array $src = null): Collection
    {
        $src ??= self::sources($links);

        return $links->mapWithKeys(fn ($e) => [$e->id => self::stale($e, $src[$e->source_module][$e->source_id] ?? null)]);
    }

    /** صفوفُ المصادر ممّا لم يُحذف، بقراءةٍ واحدةٍ لكلِّ وحدة @param Collection<int, EvidenceLink> $links @return array<string, Collection<string, object>> */
    public static function sources(Collection $links): array
    {
        $src = [];
        foreach ($links->whereIn('kind', ['record', self::FILE])->groupBy('source_module') as $module => $g) {
            $table = $module === 'attachments' ? 'attachments' : (hub_mod((string) $module)['table'] ?? null);
            $src[$module] = $table === null ? collect() : DB::table($table)->whereIn('id', $g->pluck('source_id')->unique()->values())
                ->when(hub_has_col($table, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->get()->keyBy('id');
        }

        return $src;
    }

    /** ومنها ما يفتحه هذا القارئ وحده. والملفُّ له بابُه (`files`) @param Collection<int, EvidenceLink> $links @return array<string, Collection<string, object>> */
    private static function opened(Collection $links, $user): array
    {
        $open = [];
        foreach ($links->where('kind', 'record')->groupBy('source_module') as $module => $g) {
            $q = self::open((string) $module, $user);
            if ($q !== null) $open[$module] = $q->whereIn('id', $g->pluck('source_id')->unique()->values())->get()->keyBy('id');
        }

        return $open;
    }

    private static function stale(EvidenceLink $e, ?object $row): ?string
    {
        if ($e->valid_until && $e->valid_until->lt(today())) return 'انتهت صلاحيته في ' . $e->valid_until->toDateString();
        if ($e->kind === self::FILE) {
            return match (true) {
                $row === null => 'حُذف الملف',
                ($row->av_status ?? null) === 'infected' => 'الملف مصاب',
                (string) $row->checksum !== (string) $e->source_value => 'تغيّر الملف بعد إسناده',
                default => null,
            };
        }
        if ($e->kind !== 'record') return null;
        if ($row === null) return 'السجل لم يعد موجوداً';
        $field = self::field($e->source_module, $e->source_field);

        return $field && self::plain($field, $row->{$field['col']} ?? null) !== (string) $e->source_value
            ? 'تغيّر «' . $field['label'] . '» في السجل بعد إسناده' : null;
    }

    /** أسطولُ النقاط الطرفية بابُه أضيقُ من مصفوفة الصلاحيات */
    private static function open(string $module, $user)
    {
        return $module === 'endpoints' && ! hub_fleet_ok($user) ? null : hub_read($module, $user);
    }

    /**
     * السجلُّ الذي يُشير إليه الرابط، لمن يفتحه ومن شركة السجلّ نفسِها. وكلُّ ما سواه 422.
     *
     * @return array{source_module: string, source_id: string, source_field: ?string, source_value: ?string}
     */
    public static function source(User $user, string $module, Model $record, string $link, ?string $fieldKey = null, ?string $company = null): array
    {
        if (! preg_match('~(?:^|/)m/([a-z0-9_]+)/([0-9a-f-]{36})(?:$|[/?#])~i', trim($link), $m) || ! hub_mod($m[1])) {
            throw ValidationException::withMessages(['link' => 'ألصق رابط صفحة السجل كما يظهر في المتصفح.']);
        }
        [, $from, $id] = $m;
        // كلُّ منعٍ بالرسالة نفسها، فلا يُعرف من الجواب أن السجل موجود
        $row = self::open($from, $user)?->where('id', $id)->first();
        if (! $row || ($from === $module && $id === (string) $record->getKey())) {
            throw ValidationException::withMessages(['link' => 'لا يوجد سجل يمكنك فتحه بهذا الرابط.']);
        }
        [$mine, $theirs] = [$company ?? self::companyOf($module, $record), self::companyOf($from, $row)];
        if ($mine && $theirs && $mine !== $theirs) {
            throw ValidationException::withMessages(['link' => 'هذا السجل لشركة أخرى، فلا يكون دليلاً لهذه الشركة.']);
        }

        $field = self::field($from, $fieldKey);
        if (filled($fieldKey) && (! $field || hub_field_mode($user, $from, $field['key']) === 'hide')) {
            throw ValidationException::withMessages(['field' => 'لا يمكن حفظ قيمة هذا الحقل مع الدليل.']);
        }

        return ['source_module' => $from, 'source_id' => $id, 'source_field' => $field['key'] ?? null,
            'source_value' => $field ? self::plain($field, $row->{$field['col']} ?? null) : null];
    }

    /** الحقلُ بمفتاحه أو باسمه كما يراه المستخدم */
    private static function field(?string $module, ?string $key): ?array
    {
        if (blank($key)) return null;
        $f = collect(hub_mod((string) $module)['fields'] ?? [])->first(fn ($f) => $f['key'] === $key || $f['label'] === trim($key));

        return $f && in_array($f['type'], self::FIGURES, true) ? $f : null;
    }

    private static function plain(array $field, $value): string
    {
        if ($value === null || $value === '') return '';

        return match ($field['type']) {
            'num' => (string) \Brick\Math\BigDecimal::of((string) $value)->strippedOfTrailingZeros()->toBigDecimal(),
            'date' => substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }

    private static function companyOf(string $module, object $row): ?string
    {
        $col = hub_company_col($module);

        return ($col && filled($row->{$col} ?? null) ? (string) $row->{$col} : null) ?? hub_company_from_parent($module, $row);
    }

    private static function must(array $in, string $key, string $says): string
    {
        return filled($in[$key] ?? null) ? trim((string) $in[$key]) : throw ValidationException::withMessages([$key => $says]);
    }
}
