<?php

namespace App\Support\Ai\Ask;

use App\Models\AskThread;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * **السجلُّ المفتوحُ أمام السائل.** العميلُ يرسل وحدتَه ومعرّفَه فقط؛ والخادمُ يفحص الصلاحيّةَ ويقرأ السجلَّ ويصوغ السؤال.
 *
 *  - لا يُؤخذ من الطلب عنوانٌ ولا وصف: ما يُعرض ويُقرأ من السجلِّ نفسِه، بنطاقِ صاحبه وحقولِه المرئيّة.
 *  - غيرُ الموجود وما ليس له سواء: `null` ثمّ ٤٠٤.
 *  - ويُقرأ من جديدٍ عند كلِّ سؤالٍ في المحادثة، فمن سُحب منه السجلُّ لا يُكمل السؤالَ عنه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Chat/AskedAbout.php و Subjects.php
 */
final class AskSubject
{
    /** ما يسع السجلَّ من المظروف (نصفُ سعته)، والباقي لما يُقرأ بعده */
    public const ROOM = 12000;

    /** أقصرُ ما تُقصّ إليه قيمةٌ حين يضيق المكان */
    private const SHORTEST = 150;

    /** أكثرُ ما يُذكر من الوحدات التي تشير إلى السجل */
    private const LINKED = 40;

    private const ANY = ['هذا السجل', 'لخّص هذا السجل: أهمُّ ما فيه، وما يحتاج انتباهاً.'];

    /** كيف يُسمّى السجلُّ، وما يُسأل عنه حين لا يكتب صاحبُه سؤالاً */
    private const ASK = [
        'contracts' => ['هذا العقد', 'لخّص هذا العقد: طرفُه وقيمتُه ومدّتُه، وما يجب الانتباهُ إليه قبل انتهائه.'],
        'projects' => ['هذا المشروع', 'لخّص حالَ هذا المشروع: أين وصل، وما المتأخّرُ أو المتوقّفُ من مهامّه، وما يحتاج قراراً.'],
        'clients' => ['هذا العميل', 'لخّص ما بيننا وبين هذا العميل: مرحلتُه وآخرُ تواصلٍ معه، وعقودُه ومشاريعُه، والخطوةُ التالية.'],
        'tasks' => ['هذه المهمّة', 'لخّص هذه المهمّة: المطلوبُ فيها وحالُها وموعدُها، وما يعطّلها.'],
        'hr' => ['هذا الموظّف', 'لخّص ملفَّ هذا الموظّف: عملُه وتواريخُه، وما قارب الانتهاءَ من وثائقه.'],
        'apps' => ['هذا التطبيق', 'لخّص حالَ هذا التطبيق: نسختُه ومتجرُه وآخرُ تحديثٍ له، وما ينقصه.'],
        'quotes' => ['هذا العرض', 'لخّص عرضَ السعر هذا: لمن وبكم وحالُه، ومتى تنتهي صلاحيّتُه.'],
        'fin' => ['هذا المستند', 'لخّص هذا المستندَ المالي: لمن وبكم، وما دُفع منه وما بقي وموعدُه.'],
        'meetings' => ['هذا الاجتماع', 'لخّص هذا الاجتماع: ما قُرّر فيه، وما خرج عنه من عملٍ لم يُنجز.'],
        'decisions' => ['هذا القرار', 'لخّص هذا القرار: ما هو وسببُه وما ترتّب عليه.'],
        'issues' => ['هذه المشكلة', 'لخّص هذه المشكلة: أثرُها وحالُها ومن يعمل عليها.'],
        'tickets' => ['هذه التذكرة', 'لخّص هذه التذكرة: ما يطلبه العميلُ وأين وصلت.'],
        'assets' => ['هذا الأصل', 'لخّص حالَ هذا الأصل: عند من هو، وضمانُه وصيانتُه.'],
        'suppliers' => ['هذا المورّد', 'لخّص ما بيننا وبين هذا المورّد.'],
        'obligations' => ['هذا الالتزام', 'لخّص هذا الالتزام: ما المطلوبُ ومتى، ومن يقوم به.'],
    ];

    private function __construct(public readonly string $module, public readonly string $id) {}

    /** ما أرسله العميلُ بعد فحصه، أو `null`: وحدةٌ أو معرّفٌ ليسا له أو لا وجودَ لهما */
    public static function resolve(User $u, mixed $module, mixed $id): ?self
    {
        if (! is_string($module) || ! is_string($id)) return null;
        if (AskPipeline::authorize('hub_record', ['module' => $module, 'id' => $id], $u) !== null) return null;

        return AskTools::sees($u, $module, $id) ? new self($module, $id) : null;
    }

    /** سجلُّ المحادثةِ المحفوظ. لا يُفحص هنا: `read` و`card` يفحصانه عند كلِّ استعمال */
    public static function ofThread(?AskThread $t): ?self
    {
        return blank($t?->about_module) || blank($t->about_id) ? null : new self((string) $t->about_module, (string) $t->about_id);
    }

    /** ما يُعرض له زرُّ السؤال في صفحته، أو `null`: لا يستطيع صاحبُ الجلسة السؤالَ الآن، أو لا يُقرأ له هذا السجل */
    public static function offered(?User $u, string $module, string $id): ?self
    {
        return $u !== null && AskPolicy::canAsk($u) && AskPolicy::ready($u) && AskTools::sees($u, $module, $id) ? new self($module, $id) : null;
    }

    public function is(self $other): bool
    {
        return $this->module === $other->module && $this->id === $other->id;
    }

    public function noun(): string
    {
        return (self::ASK[$this->module] ?? self::ANY)[0];
    }

    /** السؤالُ الذي يصوغه الخادم. ولا اسمَ سجلٍّ فيه: يُحفظ في المحادثة، والاسمُ يُقرأ عند العرض */
    public function question(): string
    {
        return (self::ASK[$this->module] ?? self::ANY)[1];
    }

    /** ما يُضاف قبل سؤالِ صاحبه حين يُرسل */
    public function framed(string $asked): string
    {
        return "سؤالي عن {$this->noun()} المفتوحِ أمامي ما لم أذكر غيرَه، وقد قرأه الخادمُ الآن وهو في المظروف (`about`).\n" . $asked;
    }

    /**
     * بطاقتُه للعرض: عنوانُه كما هو الآن، أو أنّه لم يعد متاحاً لصاحبه.
     *
     * @return array{module: string, id: ?string, label: string, noun: string, title: ?string, available: bool}
     */
    public function card(User $u): array
    {
        return self::cards($u, [$this])[0];
    }

    /**
     * @param  list<self>  $subjects
     * @return list<array{module: string, id: ?string, label: string, noun: string, title: ?string, available: bool}>
     */
    public static function cards(User $u, array $subjects): array
    {
        $ids = [];
        foreach ($subjects as $s) $ids[$s->module][] = $s->id;
        $catalog = $ids === [] ? [] : AskTools::catalog($u);
        $titles = [];
        foreach ($ids as $module => $list) $titles[$module] = isset($catalog[$module]) ? AskTools::titles($u, $module, $list) : [];

        return array_map(function (self $s) use ($titles) {
            $title = $titles[$s->module][$s->id] ?? null;

            return ['module' => $s->module, 'id' => $title === null ? null : $s->id, 'label' => (string) (hub_mod($s->module)['label'] ?? ''),
                'noun' => $s->noun(), 'title' => $title, 'available' => $title !== null];
        }, array_values($subjects));
    }

    /**
     * بطاقاتُ محادثاتٍ عن سجلّات، بمعرّفِ المحادثة
     *
     * @param  iterable<AskThread>  $threads
     * @return array<string, array{module: string, id: ?string, label: string, noun: string, title: ?string, available: bool}>
     */
    public static function ofThreads(User $u, iterable $threads): array
    {
        $about = [];
        foreach ($threads as $t) if (($s = self::ofThread($t)) !== null) $about[(string) $t->id] = $s;

        return array_combine(array_keys($about), self::cards($u, array_values($about)));
    }

    /**
     * يقرؤه بالأداة نفسِها (`hub_record`) وبحارسيها، ويضمّه إلى السياق كاملاً. `null`: لم يعد متاحاً لصاحبه.
     *
     * @return array<string, mixed>|null خطوةٌ في الحوار كأيِّ قراءة
     */
    public function read(User $u, AskContext $ctx): ?array
    {
        $args = ['module' => $this->module, 'id' => $this->id];
        if (AskPipeline::authorize('hub_record', $args, $u) !== null) return null;
        $r = AskTools::run('hub_record', $args, $u, AskContext::MAX_VALUE_WHOLE);
        if (! $r['ok'] || ! isset($r['rows'][0])) return null;

        $catalog = AskTools::catalog($u);
        [$row, $links] = $this->named($u, $r['rows'][0], $catalog);
        [$row, $cut] = self::fit($row, array_fill_keys((array) ($r['clipped'] ?? []), true));
        $refs = array_values(array_unique(array_merge(...array_values($links ?: [[]]))));
        $added = $ctx->addResult(['rows' => [$row], 'whole' => true, 'refs' => $refs, 'truncated' => $cut !== []] + $r);
        if (! $added['accepted'] || $added['rows'] === 0) return null;

        $labels = [];
        foreach ((array) (hub_mod($this->module)['fields'] ?? []) as $f) {
            if (in_array($f['key'], $catalog[$this->module]['fields'], true)) $labels[(string) $f['key']] = (string) ($f['label'] ?? $f['key']);
        }
        $ctx->trust('about', array_filter([
            'source' => $added['source'], 'module' => $this->module, 'id' => $this->id, 'what' => $this->noun() . ' مفتوحٌ أمام صاحبِ الجلسة',
            'field_labels' => $labels,
            'empty_fields' => array_values(array_diff_key($labels, $row)),
            'cut_fields' => array_keys($cut),
            'references' => array_map(fn (array $x) => implode(' ', $x), $links),
            // ولقراءةِ ما يرتبط به: `hub_list` أو `hub_count` بهذه الوحدة، وهذا الحقلُ `eq` معرّفَه
            'linked_modules' => $this->linked($catalog),
            'not_read' => 'مرفقاتُه وتعليقاتُه وحقولُه المخصّصة',
        ], fn ($v) => $v !== []));

        return ['tool' => 'hub_record', 'ok' => true, 'rows' => 1, 'source' => $added['source'], 'why' => null];
    }

    /**
     * القيمُ كما تُقرأ على الشاشة: المرجعُ باسمه لا بمعرّفه. واسمُ سجلٍّ لا يراه صاحبُ الجلسة لا يُقال، ولو ظهر في صفحته.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array{label: string, fields: list<string>, searchable: bool}>  $catalog
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>} الصفّ، و`وحدة:معرّف` لكلِّ مرجعٍ سُمّي
     */
    private function named(User $u, array $row, array $catalog): array
    {
        $at = $by = $names = $links = [];
        foreach ((array) (hub_mod($this->module)['fields'] ?? []) as $f) {
            $k = (string) $f['key'];
            $v = $row[$k] ?? null;
            if (! is_string($v)) continue;
            $type = (string) ($f['type'] ?? '');
            if ($type === 'ref') {
                $ids = array_values(array_filter(str_starts_with($v, '[') ? (array) json_decode($v, true) : [$v], fn ($x) => is_string($x) && $x !== ''));
                $at[$k] = [(string) $f['ref'], $ids];
                $by[(string) $f['ref']] = [...($by[(string) $f['ref']] ?? []), ...$ids];
            } elseif ($type === 'bool') {
                $row[$k] = in_array($v, ['1', 'true'], true) ? 'نعم' : 'لا';
            } elseif ($type === 'tags' && is_array($tags = json_decode($v, true))) {
                $row[$k] = implode('، ', array_filter($tags, 'is_string'));
            } elseif (in_array($type, ['file', 'img'], true)) {
                $row[$k] = 'ملفٌّ مرفوع لم يُقرأ';
            }
            if (($row[$k] ?? '') === '') unset($row[$k]);
        }
        foreach ($by as $ref => $ids) {
            $names[$ref] = $ref === 'users' ? hub_ref_labels('users', $ids) : (isset($catalog[$ref]) ? AskTools::titles($u, $ref, $ids) : []);
        }
        foreach ($at as $k => [$ref, $ids]) {
            if ($ids === []) { unset($row[$k]); continue; }
            $known = array_intersect_key($names[$ref], array_flip($ids));
            $row[$k] = implode('، ', $known) . (count($known) < count(array_unique($ids)) ? ($known === [] ? '' : '، ') . '(مرجعٌ لا تراه)' : '');
            if ($ref !== 'users' && $known !== []) $links[$k] = array_map(fn ($id) => $ref . ':' . $id, array_map('strval', array_keys($known)));
        }

        return [$row, $links];
    }

    /**
     * يسعه نصفُ المظروف: أطولُ قيمةٍ تُقصّ إلى نصفها حتى يسع، وما قُصّ يُسمّى.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $cut
     * @return array{0: array<string, mixed>, 1: array<string, true>}
     */
    private static function fit(array $row, array $cut): array
    {
        while (mb_strlen((string) json_encode($row, JSON_UNESCAPED_UNICODE)) > self::ROOM) {
            $len = array_map(fn ($v) => is_string($v) ? mb_strlen($v) : 0, $row);
            $k = (string) array_search(max($len), $len, true);
            if ($len[$k] <= self::SHORTEST) break;
            $row[$k] = Str::limit((string) $row[$k], max(self::SHORTEST, intdiv($len[$k], 2)) - 1, '…');
            $cut[$k] = true;
        }

        return [$row, $cut];
    }

    /**
     * الوحداتُ التي تشير إلى السجلِّ وحقلُ الإشارة، ممّا يراه صاحبُ الجلسة ويُرشَّح به.
     *
     * @param  array<string, array{label: string, fields: list<string>, searchable: bool}>  $catalog
     * @return array<string, string>
     */
    private function linked(array $catalog): array
    {
        $out = [];
        foreach (hub_children($this->module) as [$child, $f]) {
            if (isset($catalog[$child]) && ! isset($out[$child]) && in_array($f['key'], $catalog[$child]['fields'], true) && empty($f['multi'])) $out[$child] = (string) $f['key'];
            if (count($out) === self::LINKED) break;
        }

        return $out;
    }
}
