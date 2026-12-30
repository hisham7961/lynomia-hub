<?php

namespace App\Support\Insights\Decisions;

use App\Models\EvidenceLink;
use App\Models\User;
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

    public const ROLES = ['supports' => 'يؤيّد', 'contradicts' => 'يعارض', 'context' => 'للسياق'];

    /** ما يُتحقَّق منه بفتحه، بخلاف قولٍ أو تقدير */
    private const CHECKABLE = ['record', 'public'];

    /** حقولٌ يصلح أن تُحفظ قيمتُها يومَ الإسناد */
    private const FIGURES = ['num', 'date', 'sel'];

    /**
     * @param  array<string, mixed>  $in  role, kind, option_id, link, field, statement, url, seen_on, valid_until (بعد التحقق)
     * @param  string|null  $company  شركةُ السجلّ إن كان خارجَ سجل الوحدات (بندُ تحليلٍ في خطة)
     */
    public static function attach(User $user, string $module, Model $record, array $in, ?string $company = null): EvidenceLink
    {
        $row = ['module' => $module, 'record_id' => (string) $record->getKey(), 'option_id' => $in['option_id'] ?? null,
            'role' => $in['role'], 'kind' => $in['kind'], 'statement' => filled($in['statement'] ?? null) ? trim($in['statement']) : null,
            'valid_until' => $in['valid_until'] ?? null];
        $row += match ($in['kind']) {
            'record' => self::source($user, $module, $record, (string) ($in['link'] ?? ''), $in['field'] ?? null, $company),
            'public' => ['url' => self::must($in, 'url', 'اكتب رابط الصفحة.'), 'seen_on' => self::must($in, 'seen_on', 'اكتب اليوم الذي رأيت فيه الصفحة.')],
            default => [],
        };
        if (! in_array($in['kind'], self::CHECKABLE, true)) {
            self::must($in, 'statement', $in['kind'] === 'estimate' ? 'اكتب التقدير وكيف حُسب.' : 'اكتب القول ومن قاله.');
        }

        $digest = self::digest($row);

        return DB::transaction(function () use ($user, $module, $row, $digest, $company) {
            $one = EvidenceLink::createOrFirst(['module' => $module, 'record_id' => $row['record_id'], 'digest' => $digest], $row + ['added_by' => $user->id]);
            if ($one->withdrawn_at || ! $one->wasRecentlyCreated) {
                $one->update(['withdrawn_at' => null, 'withdrawn_by' => null, 'valid_until' => $row['valid_until'], 'seen_on' => $row['seen_on'] ?? null]);
            }
            if ($one->wasRecentlyCreated) self::log($module, $row['record_id'], 'إسناد دليل: ' . self::ROLES[$row['role']] . '، ' . self::KINDS[$row['kind']], $company);

            return $one;
        });
    }

    public static function withdraw(User $user, string $module, string $recordId, string $id, ?string $company = null): void
    {
        $one = EvidenceLink::where('module', $module)->where('record_id', $recordId)->whereNull('withdrawn_at')->findOrFail($id);
        // ما لا يُرى لا يُسحب
        abort_if(self::shown($user, $one, self::behind(collect([$one])), self::behind(collect([$one]), $user)) === null, 404);
        $one->update(['withdrawn_at' => now(), 'withdrawn_by' => $user->id]);
        self::log($module, $recordId, 'سحب دليل: ' . self::ROLES[$one->role] . '، ' . self::KINDS[$one->kind], $company);
    }

    /**
     * @param  bool  $words  أيقرأ هذا القارئ ما كُتب؟
     * @return array{rows: Collection<int, array>, withheld: bool, strength: array<string, array>}
     */
    public static function read($user, string $module, string $recordId, bool $words = true): array
    {
        $all = EvidenceLink::where('module', $module)->where('record_id', $recordId)->whereNull('withdrawn_at')
            ->orderBy('created_at')->orderBy('id')->get();

        return self::sift($user, $all, self::behind($all), self::behind($all, $user), $words);
    }

    /** أدلّةُ سجلّاتٍ كثيرة بقراءةٍ واحدة لكلِّ وحدة @param Collection<int, EvidenceLink> $links @return array<string, array{rows: Collection<int, array>, withheld: bool, strength: array<string, array>}> بمعرّف السجل */
    public static function readMany($user, Collection $links, bool $words = true): array
    {
        [$raw, $open] = [self::behind($links), self::behind($links, $user)];

        return $links->groupBy('record_id')->map(fn ($g) => self::sift($user, $g, $raw, $open, $words))->all();
    }

    /** @param Collection<int, EvidenceLink> $all @param array<string, array<string, object>> $raw @param array<string, array<string, object>> $open */
    private static function sift($user, Collection $all, array $raw, array $open, bool $words): array
    {
        // ما سُحب لا يصل إلى هنا إلا من نسخةٍ ثُبِّت معها
        $stale = $all->mapWithKeys(fn ($e) => [$e->id => $e->withdrawn_at ? 'سُحب بعد اعتماد النسخة' : self::stale($e, $raw)]);
        $rows = $all->map(fn ($e) => ($s = self::shown($user, $e, $raw, $open)) === null ? null : $s + [
            'id' => $e->id, 'option' => $e->option_id, 'role' => $e->role, 'kind' => $e->kind, 'url' => $e->url,
            'statement' => $words ? $e->statement : ($e->statement === null ? null : '•••'),
            'seen_on' => $e->seen_on, 'added_at' => $e->created_at, 'stale' => $stale[$e->id]])->filter()->values();

        return ['rows' => $rows, 'withheld' => $rows->count() < $all->count(),
            'strength' => $all->groupBy(fn ($e) => (string) $e->option_id)->map(fn ($g) => self::strength($g, $stale))->all()];
    }

    /**
     * السجلاتُ وراء الأدلّة، ممّا لم يُحذف. ومع قارئٍ: ممّا يقرؤه هو
     *
     * @param  Collection<int, EvidenceLink>  $links
     * @return array<string, array<string, object>> الوحدةُ ⇒ المعرّفُ ⇒ الصفّ
     */
    private static function behind(Collection $links, $user = null): array
    {
        $out = [];
        foreach ($links->where('kind', 'record')->groupBy('source_module') as $module => $g) {
            $def = hub_mod((string) $module);
            $q = $user !== null ? self::open((string) $module, $user) : (! $def ? null : DB::table($def['table'])->when(hub_has_col($def['table'], 'deleted_at'), fn ($q) => $q->whereNull('deleted_at')));
            $out[$module] = $q?->whereIn('id', $g->pluck('source_id')->unique())->get()->keyBy('id')->all() ?? [];
        }

        return $out;
    }

    /** دليلٌ كُتب لشركةٍ على سجلٍّ مشترك (ورقةُ فرصة) يُقيَّد عندها، فلا يظهر في أثر السجل لمن لا يقرؤها */
    private static function log(string $module, string $recordId, string $what, ?string $company): void
    {
        $company === null ? hub_audit(DecisionCase::AUDIT_ACTION, $module, $recordId, $what) : hub_audit(DecisionCase::AUDIT_ACTION, 'okrs', null, $what, ['company_id' => $company]);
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
        $raw = self::behind($links);

        return $links->groupBy('record_id')->map(fn ($g) => self::strength($g, $g->mapWithKeys(fn ($e) => [$e->id => self::stale($e, $raw)])))->all();
    }

    /** ما يُعرض من المصدر، أو null إن لم يكن لهذا القارئ أن يعرفه @param array<string, array<string, object>> $raw @param array<string, array<string, object>> $open */
    private static function shown($user, EvidenceLink $e, array $raw, array $open): ?array
    {
        if ($e->kind !== 'record') return ['label' => null, 'link' => null, 'figure' => null];
        $def = hub_mod($e->source_module);
        // المحذوفُ يبقى دليلاً زال أصلُه: يُقال لمن كان له أن يقرأ الوحدة، بلا اسمه
        if (! self::open($e->source_module, $user)) return null;
        if (! $row = $open[$e->source_module][$e->source_id] ?? null) {
            return ! isset($raw[$e->source_module][$e->source_id]) && hub_company_ids($user) === null && ! hub_scoped($user)
                ? ['label' => $def['label'] . ': سجلٌّ لم يعد موجوداً', 'link' => null, 'figure' => null] : null;
        }
        $field = self::field($e->source_module, $e->source_field);
        $display = hub_field_mode($user, $e->source_module, (string) ($def['display'] ?? 'name')) !== 'hide';

        return ['label' => $def['label'] . ($display ? ': ' . $row->{hub_display_col($e->source_module)} : ''),
            'link' => route('m.show', [$e->source_module, $e->source_id]),
            'figure' => ! $field ? null : ['label' => $field['label'],
                'value' => hub_field_mode($user, $e->source_module, $field['key']) === 'hide' ? '•••' : (string) $e->source_value]];
    }

    /** لماذا لم يعد هذا الدليلُ كما كان، أو null @param array<string, array<string, object>> $raw */
    private static function stale(EvidenceLink $e, array $raw): ?string
    {
        if ($e->valid_until && $e->valid_until->lt(today())) return 'انتهت صلاحيته في ' . $e->valid_until->toDateString();
        if ($e->kind !== 'record') return null;
        if (! $row = $raw[$e->source_module][$e->source_id] ?? null) return 'السجل لم يعد موجوداً';
        $field = self::field($e->source_module, $e->source_field);
        if ($field && self::plain($field, $row->{$field['col']} ?? null) !== (string) $e->source_value) {
            return 'تغيّر «' . $field['label'] . '» في السجل بعد إسناده';
        }

        return null;
    }

    /** أسطولُ النقاط الطرفية بابُه أضيقُ من مصفوفة الصلاحيات */
    private static function open(string $module, $user)
    {
        return $module === 'endpoints' && ! hub_fleet_ok($user) ? null : hub_read($module, $user);
    }

    /** @return array<string, mixed> */
    private static function source(User $user, string $module, Model $record, string $link, ?string $fieldKey, ?string $company): array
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
