<?php

namespace App\Support\Platform\Modules;

use App\Models\RecordVersion;
use App\Support\Platform\DecisionFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * **استعادةُ نسخةٍ سابقة تعديلٌ، فلا تكتب إلا ما يكتبه نموذجُ التعديل.**
 *
 * كانت تكتب كلَّ عمودٍ في اللقطة فتُتلف ما لم يُقصد: سرُّ الخزنة (اللقطةُ تحمل بصمتَه لا السرّ)، وكلُّ نصٍّ
 * فوق ٣٠٠ حرف (كانت تُحفظ مقصوصة)، والقوائمُ (تُرمَّز مرّتين فلا تعود تُقرأ)، وما حرّكته العمليّاتُ بعد
 * النسخة: مدفوعُ الفاتورة ورصيدُ البنك وكميّةُ المخزون.
 *
 * فما لا يُستعاد يبقى على حاله ويُقال، وما حُجب عن القارئ لا يُذكر له.
 */
final class VersionRestore
{
    /** لقطاتُ ما قبل v2.635.4 كُتبت كقيد التدقيق: ما زاد على هذا قُصّ وأُلحقت به «…» */
    private const CUT = 300;

    /** في نموذج التعديل، لكنّ العمليّاتِ تحرّكها بعد النسخة: القديمُ منها يمحو أثرَها أو يكرّرها */
    private const MOVED = [
        'banks' => ['balance' => 'تغيّره الدفعات'],
        'stock' => ['qty' => 'تغيّرها حركات المخزون'],
        'hr' => ['leave_bal' => 'تغيّره الإجازات', 'user_id' => 'يُربط من إدارة الحسابات'],
        'recur' => ['next' => 'يقدّمه التوليد التلقائي'],
        'tasks' => ['act_h' => 'تجمعه تقارير العمل'],
        'entries' => ['state' => 'يغيّرها الترحيل'],
        'stockmv' => ['status' => 'يغيّرها الترحيل'],
        'payroll' => ['status' => 'يغيّرها الاعتماد والصرف', 'pay_date' => 'يختمه الصرف'],
        'purchases' => ['status' => 'تغيّرها خطوات الشراء', 'received_at' => 'يختمه الاستلام'],
        'quotes' => ['status' => 'تغيّرها خطوات العرض', 'engagement_id' => 'يملؤه تحويل العرض'],
        'changeorders' => ['status' => 'يغيّرها الاعتماد والتطبيق'],
        'contracts' => ['status' => 'يغيّرها التوقيع والتجديد'],
        'products' => ['status' => 'يغيّرها التوثيق والدمج'],
        'policyacks' => ['status' => 'يختمها الإقرار', 'ver' => 'يختمها الإقرار', 'ack_at' => 'يختمه الإقرار', 'ip' => 'يختمه الإقرار', 'device' => 'يختمه الإقرار'],
    ];

    /** لها نموذجٌ وحدها بصلاحية تعديل السجلّ نفسِها، فليست بين حقول الوحدة */
    private const OWN_FORM = ['specs' => 'المواصفات'];

    /** مكانُ السجلّ وإن لم يكن في نموذجه: يعود مع نسخته إن كان لها مكانٌ ما زال قائماً، ونطاقُ المستعيد يفحصه المُنادي */
    private const PLACES = ['companies' => ['hub_company_col', 'الشركة'], 'clients' => ['hub_client_col', 'العميل'], 'projects' => ['hub_project_col', 'المشروع']];

    /** لماذا لا تُستعاد نسخُ هذا السجلّ الآن؟ `null`: تُستعاد. يقولها نموذجٌ يُقفَل بعد قرار (`restoreRefusal`) */
    public static function refusal(Model $m): ?string
    {
        return method_exists($m, 'restoreRefusal') ? $m->restoreRefusal() : null;
    }

    /** نسخةٌ بعينها من سجلّ */
    public static function version(Model $m, int $version): ?RecordVersion
    {
        return RecordVersion::where('module', self::module($m))->where('record_id', $m->getKey())
            ->where('version', $version)->orderBy('id')->first();
    }

    /** ما يُحفظ مع كلِّ نسخة: السجلُّ كما هو، وأسرارُه بصمةً */
    public static function snapshot(Model $m): array
    {
        return Arr::except(self::redacted($m, $m->getAttributes()), ['search_vec', 'meta']);
    }

    /** لقطةُ النسخة الحاليّة إن كانت مقصوصةً تُكمَل قبل أن يُكتب فوق النصّ: بعدها لا يبقى منه إلا أوّلُه */
    public static function complete(Model $m): void
    {
        $long = array_filter(
            Arr::except(array_intersect_key($m->getRawOriginal(), $m->getDirty()), self::secrets($m)),
            fn ($v) => is_string($v) && mb_strlen($v) > self::CUT);
        if ($long === []) return;

        $row = self::version($m, (int) $m->getRawOriginal('version'));
        $snap = (array) $row?->snapshot;
        $whole = array_filter($long, fn ($v, $col) => self::isCut($snap[$col] ?? null) && self::alike($snap[$col], $v), ARRAY_FILTER_USE_BOTH);
        if ($row === null || $whole === []) return;
        DB::table('record_versions')->where('id', $row->id)
            ->update(['snapshot' => json_encode($whole + $snap, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * ما تفعله استعادةُ هذه اللقطة بيد المستخدم الحاليّ.
     *
     * @param  array<string, mixed>  $snap
     * @return array{set: array<string, mixed>, keep: array<string, string>} الأعمدةُ بقيمها كما في القاعدة، وما اختلف وبقي على حاله وسببُه
     */
    public static function plan(Model $m, array $snap): array
    {
        $module = self::module($m);
        [$now, $secret, $user] = [$m->getAttributes(), self::secrets($m), auth()->user()];
        [$set, $keep, $files] = [[], [], []];
        $fields = self::fields($module);
        $last = (array) self::version($m, (int) ($now['version'] ?? 0))?->snapshot;
        $places = self::places($m->getTable());

        foreach ($fields as $f) {
            [$col, $type, $label] = [$f['col'], $f['type'], (string) $f['label']];
            $mode = hub_field_mode($user, $module, $f['key']);
            if ($mode === 'hide' || ! array_key_exists($col, $now)) continue;
            if (! array_key_exists($col, $snap)) {   // سجلٌّ أنشأه النظامُ ولم يذكر الحقل: مجهولٌ لا فراغ
                if ($mode === '' && filled($now[$col]) && ! in_array((string) $now[$col], ['0', '[]'], true)) $keep[$label] = 'لم تحفظه تلك النسخة';
                continue;
            }
            $old = is_array($snap[$col]) ? json_encode($snap[$col], JSON_UNESCAPED_UNICODE) : $snap[$col];
            $sealed = in_array($col, $secret, true);
            if ($sealed ? self::print($m, $col, $old) === self::print($m, $col, $now[$col]) : self::same($type, $old, $now[$col], $places[$col] ?? null)) continue;

            $why = match (true) {
                isset($f['place']) && blank($old) => 'لم تحفظه تلك النسخة',
                isset($f['place']) && ! DB::table($f['place'])->where('id', $old)->whereNull('deleted_at')->exists() => 'قيمته في تلك النسخة لم تعد مقبولة',
                $mode !== '' => empty($f['locked']) ? 'للقراءة فقط في حسابك' : 'يتغيّر بإجرائه لا بالتعديل',
                $sealed => self::opens($old) ? null : 'لا تحفظ النسخ إلا بصمة السر',
                ($moved = self::moved($module, $col, $now)) !== null => $moved,
                isset(DecisionFields::MAP[$module][$f['key']]) => 'قرارٌ يُتخذ من أزراره',
                // كُتب بلا نسخة (دفعةٌ، أمرُ تغييرٍ، ربطٌ آليّ): لا نسخةَ تحمله، فالكتابةُ فوقه تمحوه
                array_key_exists($col, $last) && ! self::isCut($last[$col]) && ! self::same($type, $last[$col], $now[$col], $places[$col] ?? null) => 'كتبته عمليّةٌ بعد آخر نسخة',
                self::isCut($old) => 'حُفظت تلك النسخة بأول 300 حرف منه فقط',
                in_array($type, ['file', 'img'], true) && filled($old) && ! self::onDisk((string) $old) => 'ملفه لم يعد موجوداً',
                default => null,
            };
            if ($why !== null) {
                $keep[$label] = $why;
                continue;
            }
            $set[$col] = $old;
            if (in_array($type, ['file', 'img'], true)) $files[] = $col;
        }

        foreach (self::refused($module, $fields, $set) as $f) {
            $keep[(string) $f['label']] = 'قيمته في تلك النسخة لم تعد مقبولة';
            unset($set[$f['col']]);
        }
        if (($custom = self::custom($module, $snap, $now)) !== null) $set['custom'] = $custom;

        // الاسمُ المختوم اسمُ الملفّ الحاليّ لا القديم: بلا ختمٍ يُشتقّ من السجل وحقله
        $meta = $files === [] ? [] : self::decoded($now['meta'] ?? null);
        if (array_intersect(array_keys((array) ($meta['files'] ?? [])), $files) !== []) {
            $meta['files'] = Arr::except((array) $meta['files'], $files);
            $set['meta'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
        }

        return ['set' => $set, 'keep' => $keep];
    }

    /** يضع القيمَ كما كانت في القاعدة، بلا مرورٍ بتحويلات النموذج: القائمةُ نصٌّ مُرمَّزٌ أصلاً. ولا يحفظ */
    public static function apply(Model $m, array $set): void
    {
        $m->setRawAttributes($set + $m->getAttributes());
    }

    /**
     * ما ردّه النموذجُ عند الحفظ لم يُستعَد: إجماليُّ العرض من بنوده، وحالةُ الصنف من كميّته، وحالةُ المستند من مدفوعه.
     *
     * @param  array{set: array<string, mixed>, keep: array<string, string>}  $plan
     * @return array{set: array<string, mixed>, keep: array<string, string>}
     */
    public static function settled(Model $m, array $plan): array
    {
        $now = $m->getAttributes();
        foreach (self::fields(self::module($m)) as $f) {
            if (! array_key_exists($f['col'], $plan['set']) || $f['type'] === 'sec' || self::same($f['type'], $plan['set'][$f['col']], $now[$f['col']] ?? null)) continue;
            unset($plan['set'][$f['col']]);
            $plan['keep'][(string) $f['label']] = 'يحسبه النظام من بياناته';
        }

        return $plan;
    }

    /** ما اختلف ولم يُستعَد، يُقال بعد الاستعادة. @param array<string, string> $keep */
    public static function kept(array $keep): string
    {
        if ($keep === []) return '';
        $lines = array_map(fn ($label, $why) => "{$label} ({$why})", array_keys($keep), $keep);

        return ' وبقي كما هو: ' . implode('، ', array_slice($lines, 0, 6)) . (count($lines) > 6 ? '، وغيرها' : '') . '.';
    }

    /** أهي القيمةُ نفسُها في لقطتين؟ نصٌّ قصّته لقطةٌ قديمة لا يُقال إنه تغيّر ما دام أوّلُه أوّلَه */
    public static function alike(mixed $a, mixed $b): bool
    {
        if (self::isCut($a) || self::isCut($b)) return mb_substr((string) $a, 0, self::CUT) === mb_substr((string) $b, 0, self::CUT);

        return json_encode($a) === json_encode($b);
    }

    private static function module(Model $m): string
    {
        return (string) constant($m::class . '::MODULE');
    }

    /** @return list<string> */
    private static function secrets(Model $m): array
    {
        return method_exists($m, 'auditSecretCols') ? $m->auditSecretCols() : [];
    }

    private static function redacted(Model $m, array $row): array
    {
        return method_exists($m, 'auditRedact') ? $m->auditRedact($row) : $row;
    }

    /** @param array<string, mixed> $now */
    private static function moved(string $module, string $col, array $now): ?string
    {
        // بلا دفعةٍ تعود الحالةُ كأيّ حقل، وإحياءُ الملغى يمرّ بحارس النموذج
        if ($module === 'fin' && $col === 'state' && (float) ($now['paid'] ?? 0) > 0) return 'تغيّرها الدفعات';
        if ($module === 'projects' && in_array($col, ['rev_exp', 'budget'], true)
            && ! empty(self::decoded($now['meta'] ?? null)['baseline']['change_orders'])) return 'غيّرته أوامر تغييرٍ مطبّقة';

        return self::MOVED[$module][$col] ?? null;
    }

    private static function isCut(mixed $v): bool
    {
        return is_string($v) && mb_strlen($v) === self::CUT + 1 && str_ends_with($v, '…');
    }

    /** @return list<array<string, mixed>> */
    private static function fields(string $module): array
    {
        $form = hub_mod($module)['fields'] ?? [];
        $own = array_map(fn ($col, $label) => ['key' => $col, 'col' => $col, 'type' => 'tags', 'label' => $label],
            array_keys(self::OWN_FORM), self::OWN_FORM);
        foreach (self::PLACES as $table => [$col, $label]) {
            $col = $col($module);
            if (! in_array($col, [null, 'id', ...array_column($form, 'col')], true)) $own[] = ['key' => $col, 'col' => $col, 'type' => 'ref', 'label' => $label, 'place' => $table];
        }

        return [...$form, ...$own];
    }

    /**
     * منازلُ كلِّ عمودٍ يقرّب المحرّكُ ما يُكتب فيه: اللقطةُ تحمل ما كُتب، والقاعدةُ ما قُرّب منه، وليس الفرقُ عمليّةً كتبته.
     *
     * @return array<string, int>
     */
    private static function places(string $table): array
    {
        $out = [];
        foreach (Schema::getColumns($table) as $c) {
            if (preg_match('/^decimal\(\d+,(\d+)\)/i', (string) $c['type'], $d)) $out[$c['name']] = (int) $d[1];
            elseif (preg_match('/^(?:tiny|small|medium|big)?int\b/i', (string) $c['type'])) $out[$c['name']] = 0;
        }

        return $out;
    }

    private static function same(string $type, mixed $old, mixed $now, ?int $places = null): bool
    {
        if ((string) $old === (string) $now) return true;
        if ($type === 'date') return substr((string) $old, 0, 10) === substr((string) $now, 0, 10);
        if ($type === 'dt') return filled($old) && filled($now) && strtotime((string) $old) === strtotime((string) $now);
        if ($type === 'bool') return (bool) $old === (bool) $now;
        if (in_array($type, ['num', 'big'], true)) {
            return is_numeric($old) && is_numeric($now)
                && ((float) $old === (float) $now || ($places !== null && round((float) $old, $places) === round((float) $now, $places)));
        }
        $clock = fn ($v) => preg_match('/^\d\d:\d\d(:\d\d)?$/', (string) $v) ? substr((string) $v, 0, 5) : null;
        if ($clock($old) !== null && $clock($old) === $clock($now)) return true;
        // عمودُ JSON يعود من MySQL بمسافاتٍ وترتيبِ مفاتيحَ غيرِ ما كُتب
        [$a, $b] = [self::decoded($old), self::decoded($now)];

        return $a !== [] && $a == $b;
    }

    /**
     * ما يردّه نموذجُ التعديل لا تكتبه الاستعادة: خيارٌ أُزيل، ومرجعٌ حُذف، ورقمٌ أخذه غيرُه، وإلزاميٌّ كان فارغاً.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $set
     * @return list<array<string, mixed>>
     */
    private static function refused(string $module, array $fields, array $set): array
    {
        $values = [];
        foreach ($fields as $f) {
            if (! array_key_exists($f['col'], $set) || in_array($f['type'], ['file', 'img', 'tags', 'sec'], true)) continue;
            $values[$f['key']] = empty($f['multi']) ? $set[$f['col']] : self::decoded($set[$f['col']]);
        }
        $rules = ModuleValidation::rules(['key' => $module] + (array) hub_mod($module), creating: false);
        // نقلُ السجلّ نفسِه خارج نطاقه يردّ الاستعادةَ كلَّها ويقول لماذا (`restoreScopeError`)، فلا يُسقط هنا حقلاً
        $home = array_filter([hub_project_col($module), hub_client_col($module), ModuleTenancy::owner($module)[0] ?? null]);
        foreach ($fields as $f) if (in_array($f['col'], $home, true) && isset($rules[$f['key']])) $rules[$f['key']] = array_filter($rules[$f['key']], fn ($r) => ! $r instanceof \Closure);
        $bad = Validator::make($values, Arr::only($rules, array_keys($values)))->errors();

        return array_values(array_filter($fields, fn ($f) => $bad->has($f['key'])));
    }

    /** الحقولُ المخصّصة كما كانت، وما لا يعرفه باني الحقول يبقى. `null`: لا تغيير، ومنه لقطةٌ قديمةٌ لا تحملها */
    private static function custom(string $module, array $snap, array $now): ?string
    {
        if (! array_key_exists('custom', $snap)) return null;
        [$was, $is] = [self::decoded($snap['custom']), self::decoded($now['custom'] ?? null)];
        $then = $is;
        foreach (hub_custom_fields($module) as $cf) {
            unset($then[$cf['key']]);
            if (isset($was[$cf['key']])) $then[$cf['key']] = $was[$cf['key']];
        }

        return $then == $is ? null : json_encode($then, JSON_UNESCAPED_UNICODE);
    }

    private static function decoded(mixed $json): array
    {
        $v = is_string($json) ? json_decode($json, true) : $json;

        return is_array($v) ? $v : [];
    }

    private static function print(Model $m, string $col, mixed $v): string
    {
        return str_starts_with((string) $v, 'sha256:') ? (string) $v : (string) self::redacted($m, [$col => $v])[$col];
    }

    /** لقطةٌ من قبل البصمات تحمل السرَّ مشفّراً، فيُستعاد */
    private static function opens(mixed $v): bool
    {
        return rescue(fn () => filled($v) && Crypt::decryptString((string) $v) !== '', false, false);
    }

    private static function onDisk(string $path): bool
    {
        return ! str_starts_with($path, 'hub/') || Storage::disk('local')->exists($path) || Storage::disk('public')->exists($path);
    }
}
