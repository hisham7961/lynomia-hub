<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\User;
use App\Support\Access\RecordReads;
use App\Support\Platform\DecisionFields;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * **ما سيتغيّر إن اعتُمد** — للويب والجوال من حسابٍ واحد، وبحقِّ القارئ حقلاً حقلاً.
 *
 * المحجوبُ عنه لا يُعرض اسمُه ولا قيمتُه، بل يُقال إنّ في الطلب ما لا يراه. وما لا يملك كتابتَه
 * (محجوبٌ أو للقراءة، أو قرارٌ ليس له كاعتماد أمر شراءٍ أعدّه) لا يكتبه محرّكُ التنفيذ باعتماده، فيُقال ذلك
 * قبل الحسم لا بعده.
 */
final class ApprovalChanges
{
    private const EMPTY = '—';

    private const NEW_SECRET = 'قيمة جديدة';

    /** لماذا لا يُكتب باعتماد هذا الشخص؟ */
    private const HELD = ['field' => 'لا تملك كتابتَه، فلا يُكتب باعتمادك', 'decision' => 'قرارٌ ليس لك في هذا السجل، فلا يُكتب باعتمادك'];

    /** @return array{rows: list<array{key:string,label:string,current:string,requested:string,applies:bool,why:?string}>, hidden:int, held:int} */
    public static function for(Approval $ap, User $viewer, ?Model $target = null): array
    {
        $target ??= ApprovalContent::target($ap);
        $out = ['rows' => [], 'hidden' => 0, 'held' => 0];
        if (! $target || $ap->op !== 'e') return $out;

        $names = null;
        $sees = self::sees($ap, $viewer, $target);          // من لا يرى السجلَّ لا يقرأ قيمَه من صفحة الطلب
        $changed = self::changed($ap, $target);
        $barred = self::barred($ap, $viewer, $target, $changed);
        foreach ($changed as [$f, $cur, $new]) {
            $why = $barred[$f['key']] ?? null;
            if ($why !== null) $out['held']++;
            if (! $sees || $why === 'hide') { $out['hidden']++; continue; }
            $names ??= self::names($changed, $viewer);
            $out['rows'][] = ['key' => (string) $f['key'], 'label' => (string) $f['label'],
                'current' => self::text($f, $cur, $names), 'requested' => $f['type'] === 'sec' ? self::NEW_SECRET : self::text($f, $new, $names),
                'applies' => $why === null, 'why' => $why === null ? null : self::HELD[$why]];
        }
        // الفرقُ يحمل قيمَ السجل الحاضرة، فقراءتُه من صفحة الطلب قراءةٌ له
        if ($out['rows']) RecordReads::saw((string) $ap->mod, (string) $target->getKey(), 'approval', array_column($out['rows'], 'key'), $viewer);

        return $out;
    }

    private static function sees(Approval $ap, User $viewer, Model $target): bool
    {
        return hub_can($viewer, (string) $ap->mod, 'v')
            && hub_scope(DB::table($target->getTable())->where('id', $target->getKey()), (string) $ap->mod, $viewer)->exists();
    }

    /** كم حقلاً في الطلب لن يكتبه اعتمادُ هذا الشخص */
    public static function held(Approval $ap, User $approver, Model $target): int
    {
        return $ap->op === 'e' ? count(self::barred($ap, $approver, $target, self::changed($ap, $target))) : 0;
    }

    /**
     * ما يردّه محرّكُ التعبئة عند التنفيذ بيد هذا الشخص: حقلٌ لا يملكه، أو قيمةُ قرارٍ («معتمد») لا يملكها على هذا
     * السجل (`DecisionFields::enforce`). وتُسأل على السجل وقد كُتب فيه ما سواها، كما تُسأل هناك.
     *
     * @param  list<array{0:array<string,mixed>,1:mixed,2:mixed}>  $changed
     * @return array<string, 'hide'|'field'|'decision'>
     */
    private static function barred(Approval $ap, User $who, Model $target, array $changed): array
    {
        [$module, $out, $after, $asks] = [(string) $ap->mod, [], clone $target, []];
        foreach ($changed as [$f, , $new]) {
            if (! empty($f['custom'])) continue;
            $k = (string) $f['key'];
            if (($mode = hub_field_mode($who, $module, $k)) !== '') { $out[$k] = $mode === 'hide' ? 'hide' : 'field'; continue; }
            $after->setAttribute($f['col'], $new === '' ? null : $new);
            if (DecisionFields::isDecidedValue($module, $k, $new)) $asks[] = $k;
        }
        if ($asks && ! DecisionFields::mayDecide($module, $who, $after)) foreach ($asks as $k) $out[$k] = 'decision';

        return $out;
    }

    /** أسماءُ ما في القديم وليس في الجديد — لمن حلّ طلبُه محلَّ طلبٍ له سابق @return list<string> */
    public static function dropped(Approval $old, Approval $new, Model $target): array
    {
        $kept = array_map(fn (array $c) => $c[0]['key'], self::changed($new, $target));

        return array_values(array_map(fn (array $c) => (string) $c[0]['label'],
            array_filter(self::changed($old, $target), fn (array $c) => ! in_array($c[0]['key'], $kept, true))));
    }

    /**
     * ما يخالف الحاضرَ من الحمولة، والحقولُ المخصّصةُ معه.
     *
     * @return list<array{0:array<string,mixed>,1:mixed,2:mixed}>
     */
    private static function changed(Approval $ap, Model $target): array
    {
        $payload = (array) $ap->payload;
        $typed = HeldSecrets::open((string) $ap->mod, $payload);       // وسرٌّ لا يفتحه مفتاحٌ هنا يُعدّ تغييراً
        $out = [];
        foreach ((array) (hub_mod((string) $ap->mod)['fields'] ?? []) as $f) {
            if (! array_key_exists($f['key'], $payload)) continue;
            $cur = $target->getAttribute($f['col']);
            if ($f['type'] === 'sec') {
                if (blank($payload[$f['key']])) continue;                       // الفراغُ يُبقي السرَّ القديم
                if ($typed !== null && (string) $cur === (string) $typed[$f['key']]) continue;
            } elseif (self::same($f, $cur, $payload[$f['key']])) {
                continue;
            }
            $out[] = [$f, $cur, $payload[$f['key']]];
        }
        if (array_key_exists('custom', $payload)) {
            foreach (hub_custom_fields((string) $ap->mod) as $cf) {
                $f = ['key' => 'custom.' . $cf['key'], 'label' => $cf['label'] ?? $cf['key'], 'type' => $cf['type'] ?? 'text', 'ref' => $cf['ref'] ?? null, 'custom' => true];
                [$cur, $new] = [data_get($target->getAttribute('custom'), $cf['key']), data_get($payload['custom'], $cf['key'])];
                if (! self::same($f, $cur, $new)) $out[] = [$f, $cur, $new];
            }
        }

        return $out;
    }

    private static function same(array $f, mixed $a, mixed $b): bool
    {
        if (in_array($f['type'], ['num', 'big'], true) && is_numeric($a) && is_numeric($b)) {
            try { return BigDecimal::of((string) $a)->isEqualTo(BigDecimal::of((string) $b)); } catch (\Throwable) { return false; }
        }

        return self::plain($f, $a) === self::plain($f, $b);
    }

    /** صورةٌ واحدةٌ للمقارنة: التاريخُ يومٌ، والقائمةُ عناصرُها، ونعم/لا قيمةٌ واحدة @return string|list<string> */
    private static function plain(array $f, mixed $v): string|array
    {
        if ($f['type'] === 'bool') return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        if ($f['type'] === 'tags' || ! empty($f['multi'])) return self::items($v);
        if ($v === null || $v === '' || is_array($v)) return '';
        if (in_array($f['type'], ['date', 'dt'], true)) {
            try { return Carbon::parse($v)->setTimezone(config('app.timezone'))->format($f['type'] === 'date' ? 'Y-m-d' : 'Y-m-d H:i'); } catch (\Throwable) {}
        }

        return trim(str_replace("\r\n", "\n", is_scalar($v) || $v instanceof \Stringable ? (string) $v : ''));
    }

    /** @return list<string> */
    private static function items(mixed $v): array
    {
        if (is_string($v)) $v = json_decode($v, true) ?? preg_split('/[,،]/u', $v);

        return array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : '', (array) $v), fn ($x) => $x !== ''));
    }

    private static function text(array $f, mixed $v, array $names): string
    {
        if ($f['type'] === 'sec') return blank($v) ? self::EMPTY : '••••';
        $p = self::plain($f, $v);
        if ($f['type'] === 'bool') return $p === '1' ? 'نعم' : 'لا';
        if ($p === '' || $p === []) return self::EMPTY;
        if ($f['type'] === 'ref' && ! empty($f['ref'])) {
            return implode('، ', array_map(fn ($id) => $names[$f['ref']][$id] ?? 'سجلٌّ لا تراه', (array) $p));
        }

        return is_array($p) ? implode('، ', $p) : $p;
    }

    /** أسماءُ المراجع بنطاق القارئ: ما خرج عنه يُقال إنه لا يُرى، ولا يُطبع معرّفُه @return array<string,array<string,string>> */
    private static function names(array $changed, User $viewer): array
    {
        $ids = [];
        foreach ($changed as [$f, $cur, $new]) {
            if ($f['type'] !== 'ref' || empty($f['ref'])) continue;
            $ids[$f['ref']] = [...$ids[$f['ref']] ?? [], ...(array) self::plain($f, $cur), ...(array) self::plain($f, $new)];
        }
        $out = [];
        foreach ($ids as $ref => $list) {
            $list = array_values(array_unique(array_filter($list, fn ($x) => $x !== '')));
            if (in_array($ref, ['users', 'roles'], true)) { $out[$ref] = hub_ref_labels($ref, $list); continue; }
            $out[$ref] = $list && ($table = hub_ref_table($ref)) && hub_can($viewer, $ref, 'v')
                ? hub_scope(DB::table($table)->whereIn('id', $list), $ref, $viewer)->pluck(hub_ref_display($ref), 'id')->map(fn ($n) => (string) $n)->all()
                : [];
        }

        return $out;
    }
}
