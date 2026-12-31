<?php

namespace App\Support\Ai\Ask;

/**
 * **ما يعرضه الخادمُ مع الجواب ممّا قرأه هو** (C-021): بطاقةُ العدد من `hub_count`، وجدولُ الصفوف من `hub_list`.
 *
 * تُبنى من القراءة بعد حجب الحقول وقصّها، لا من نصّ النموذج. والجوابُ كاملٌ بدونها: عميلٌ لا يعرفها يقرأ `answer` كما كان.
 * وأرقامُ الأدوات المسجَّلة لها عرضُها (`AskFigures`). ولا تُحفظ مع الجواب: دورٌ قديمٌ يُعرض نصُّه وحدَه.
 */
final class AskBlocks
{
    public const KINDS = ['figure', 'table'];

    public const MAX_ROWS = 10;

    public const MAX_COLUMNS = 5;

    /** لا تُعرض في خليّة: معرّفُ سجلٍّ آخر، ونصٌّ طويل، وملفٌّ وصورة */
    private const SKIP = ['ref', 'ta', 'file', 'img', 'sec', 'tags'];

    /**
     * @param  list<array<string, mixed>>  $readings  من `AskContext::readings`
     * @param  list<int>  $cited  ما أشار إليه الجواب؛ وفارغةً يُعرض كلُّ ما قُرئ
     * @return list<array<string, mixed>>
     */
    public static function of(array $readings, array $cited = []): array
    {
        $out = [];
        foreach ($readings as $r) {
            $module = $r['module'] ?? null;
            if (! is_string($module) || ($cited !== [] && ! in_array((int) $r['source'], $cited, true))) continue;
            $block = match ($r['tool']) {
                'hub_count' => self::figure($module, $r),
                'hub_list' => self::table($module, $r),
                default => null,
            };
            if ($block !== null) $out[] = $block;
        }

        return $out;
    }

    /** @param array<string, mixed> $r @return array<string, mixed>|null */
    private static function figure(string $module, array $r): ?array
    {
        if (! is_int($r['count'] ?? null)) return null;
        $label = (string) (hub_mod($module)['label'] ?? $module);

        return ['kind' => 'figure', 'source' => (int) $r['source'], 'title' => 'عدد السجلّات في «' . $label . '»', 'module' => $module, 'value' => (string) $r['count'],
            'note' => 'ما تراه أنت' . (isset($r['by']) ? '، حيث ' . $r['by'] : '، بلا ترشيح') . self::only($r), 'url' => route('m.index', $module)];
    }

    /** @param array<string, mixed> $r @return array<string, mixed>|null */
    private static function table(string $module, array $r): ?array
    {
        $rows = array_values(array_filter((array) $r['rows'], fn ($x) => is_array($x) && is_string($x['id'] ?? null)));
        if (count($rows) < 2) return null;
        $def = (array) hub_mod($module);
        $fields = array_column((array) ($def['fields'] ?? []), null, 'key');
        // اسمُ السجلّ أوّلاً ثمّ أعمدةُ قائمته. ولا عمودَ لحقلٍ لم يصل في صفٍّ واحد، فالمحجوبُ لا يُرى عنوانُه أيضاً
        $keys = array_filter(array_unique([(string) ($def['display'] ?? ''), ...(array) ($def['columns'] ?? [])]), fn (string $k) => isset($fields[$k])
            && ! in_array($fields[$k]['type'] ?? '', self::SKIP, true) && array_filter($rows, fn (array $x) => isset($x[$k])) !== []);
        $keys = array_slice(array_values($keys), 0, self::MAX_COLUMNS);
        if ($keys === []) return null;

        $shown = array_slice($rows, 0, self::MAX_ROWS);
        $whole = $r['complete'] && count($shown) === count($rows);

        return ['kind' => 'table', 'source' => (int) $r['source'], 'title' => (string) ($def['label'] ?? $module), 'module' => $module,
            'note' => ($whole ? 'كلُّ ما طابق ممّا تراه' : 'أوّلُ ' . count($shown) . ' ممّا قُرئ، وليست كلَّ السجلّات') . self::only($r),
            'columns' => array_map(fn (string $k) => ['key' => $k, 'label' => (string) ($fields[$k]['label'] ?? $k), 'type' => (string) ($fields[$k]['type'] ?? 'text')], $keys),
            'rows' => array_map(fn (array $x) => ['id' => $x['id'], 'cells' => array_map(fn (string $k) => self::cell($x[$k] ?? null, (string) ($fields[$k]['type'] ?? '')), $keys)], $shown),
            'url' => route('m.index', $module)];
    }

    private static function cell(mixed $v, string $type): ?string
    {
        if ($v === null || ! is_scalar($v)) return null;

        return $type === 'bool' ? (in_array((string) $v, ['', '0'], true) ? 'لا' : 'نعم') : (string) $v;
    }

    /** @param array<string, mixed> $r */
    private static function only(array $r): string
    {
        return is_string($r['only'] ?? null) && $r['only'] !== '' ? '، في شركة «' . $r['only'] . '» المختارة' : '';
    }
}
