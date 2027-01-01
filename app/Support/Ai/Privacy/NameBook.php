<?php

namespace App\Support\Ai\Privacy;

use App\Support\Ai\Verify\Text;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Identities.php (الفكرةُ لا الشكل)
 *
 * أيُّ اسمٍ مسجّلٍ في Hub مكتوبٌ في هذا النص؟ الأصلُ يتعلّم الاسمَ حين تعيده أداة، فاسمٌ كتبه السائلُ قبلها يخرج
 * كما هو. وهنا تُسأل القاعدة. والمقارنةُ بالكلمة بعد الطيّ: «احمد» هو «أحمد»، و«للنور» هو «النور»، ولا يُقتطَع اسمٌ
 * من وسط كلمة. ويُعرَف معه القصير: «النور للتجارة» من «شركة النور للتجارة العامة»، وأوّلُ اسم الشخص مع أيِّ ما بعده منه:
 * «سالم خالد» و«سالم المطيري» من «سالم خالد فهد المطيري». و«عبد الله» و«عبدالله» و«بن عبدالله» واحد.
 */
final class NameBook
{
    /**
     * سجلٌّ عن شخصٍ أو جهة، واسمُه في `name`. فصفّان باسمٍ واحد اثنان لا واحد.
     * والصفةُ شخصٌ (U) أو جهةٌ (N) لا «عميل» ولا «مورّد»: تُكتب للنموذج، وقد يكون السائلُ لا يرى هذا السجل.
     */
    public const RECORDS = ['clients' => 'N', 'suppliers' => 'N', 'employees' => 'U', 'users' => 'U', 'candidates' => 'U', 'hcps' => 'U', 'facilities' => 'N', 'odoo_partners' => 'N'];

    /** أسماءٌ مكتوبةٌ في سجلٍّ عن غيرها. وما لم يُذكر هنا ولا أعلاه يسمّيه `NameBookTest` */
    public const MENTIONS = [
        'clients' => ['contact' => 'U'],
        'suppliers' => ['contact' => 'U'],
        'companies' => ['owner' => 'U'],
        'contracts' => ['party' => 'N'],
        'contract_signers' => ['name' => 'U'],
        'sign_requests' => ['signer_name' => 'U'],
        'inbox_documents' => ['party' => 'N'],
        'fin_documents' => ['partner' => 'N'],
        'recurring_docs' => ['partner' => 'N'],
        'stock_moves' => ['partner' => 'N'],
        'tickets' => ['customer' => 'N'],
        'assets' => ['vendor' => 'N'],
        'asset_maintenance' => ['vendor' => 'N'],
        'legal_cases' => ['opponent' => 'N'],
        'adviser_engagements' => ['name' => 'U'],   // مستشارٌ من خارج المنشأة، باسمه
        'fabric_supplies' => ['supplier_name' => 'N'],   // كما كتبه نظامُ المشتريات
    ];

    private const TITLES = ['د', 'دكتور', 'الدكتور', 'دكتوره', 'الدكتوره', 'م', 'مهندس', 'المهندس', 'المهندسه', 'ا', 'استاذ', 'الاستاذ', 'الاستاذه', 'السيد', 'السيده', 'الشيخ', 'mr', 'mrs', 'ms', 'dr', 'eng'];

    /** كلمةٌ تُكتب ملتصقةً بما بعدها ومنفصلةً عنه، ومعها حرفُ عطفٍ أو جرّ */
    private const JOINED = '/^(?:[وفبلك]?عبد|al|el|abd|abd[ue]l|abdal)$/u';

    private const SON = ['بن', 'ابن', 'بنت', 'bin', 'ibn', 'bint'];

    private const FORMS = ['شركه', 'الشركه', 'موسسه', 'الموسسه', 'مجموعه', 'the', 'company', 'group'];

    private const TRADES = ['للتجاره', 'التجاريه', 'والتجاره', 'العامه', 'المحدوده', 'القابضه', 'الدوليه', 'العالميه', 'والمقاولات', 'للمقاولات', 'والخدمات', 'للخدمات', 'ذ', 'م', 'ش', 'ك',
        'w', 'l', 'c', 'co', 'company', 'ltd', 'limited', 'llc', 'wll', 'inc', 'corp', 'group', 'holding', 'trading', 'general', 'international', 'intl', 'est', 'for', 'and'];

    /** @var array<string, array{words: list<string>, show: string, gaps: string, lead: string, tail: string, kind: string, ids: array<string, array<string, string>>, of: array<string, true>, common: bool}> و`ids` السجلُّ وكتابتُه */
    private array $forms = [];

    /** @var array<string, list<string>> أوّلُ كلمةٍ => صيغُها، والأطولُ أوّلاً */
    private array $first = [];

    /** @var array<string, true> كلماتٌ سُئلت القاعدةُ عنها */
    private array $asked = [];

    /** @var array<string, string> */
    private array $folded = [];

    /** @var array<string, true>|null */
    private ?array $ordinary = null;

    /**
     * الأسماءُ في هذا النصّ، بترتيبها ولا يتداخل اثنان.
     *
     * @return list<array{form: string, from: int, to: int}> مواضعُها بالبايت
     */
    public function in(string $text): array
    {
        $words = $this->words($text);
        $this->learn($words);

        $found = [];
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $hit = $this->at($text, $words, $i);
            if ($hit === null) continue;
            $found[] = $hit[0];
            $i += $hit[1] - 1;
        }

        return $found;
    }

    /** @return array{words: list<string>, show: string, kind: string, ids: array<string, array<string, string>>, of: array<string, true>, common: bool} */
    public function form(string $form): array
    {
        return $this->forms[$form];
    }

    /** @return array{0: array{form: string, from: int, to: int}, 1: int}|null */
    private function at(string $text, array $words, int $i): ?array
    {
        [$word, $from, $to] = $words[$i];
        foreach (self::heads($word) as [$head, $letters]) {
            foreach ($this->first[$head] ?? [] as $form) {
                $f = $this->forms[$form];
                $last = $i;
                foreach (array_slice($f['words'], 1) as $w) {
                    do $next = $words[++$last][0] ?? null; while (in_array($next, self::SON, true));
                    if ($next !== $w) continue 2;
                }
                $end = $words[$last][2];
                if (self::breaks(substr($text, $from, $end - $from)) !== $f['gaps']) continue;
                if ($f['common'] && preg_match('/\G"\s*:/', $text, $m, 0, $end) === 1) continue;   // مفتاحُ حقلٍ في JSON

                $skip = $letters > 0 && preg_match('/^(?:\p{L}\p{M}*){' . $letters . '}/u', substr($text, $from, $to - $from), $m) === 1 ? strlen($m[0]) : 0;
                foreach (self::marks($f['tail']) as $mark) if ($mark !== '' && substr($text, $end, strlen($mark)) === $mark) { $end += strlen($mark); break; }
                foreach ($skip > 0 ? [] : self::marks($f['lead']) as $mark) if ($mark !== '' && substr($text, max(0, $from - strlen($mark)), min($from, strlen($mark))) === $mark) { $skip = -strlen($mark); break; }

                return [['form' => $form, 'from' => $from + $skip, 'to' => $end], $last - $i + 1];
            }
        }

        return null;
    }

    /** الكلمةُ، وهي بلا حرف العطف والجرّ في أوّلها @return list<array{0: string, 1: int}> وكم حرفاً تُرك */
    private static function heads(string $word): array
    {
        $heads = [[$word, 0]];
        foreach ([1 => '/^[وفبلك](.{2,})$/us', 2 => '/^[وف][بلك](.{2,})$/us'] as $letters => $re) {
            if (preg_match($re, $word, $m) !== 1) continue;
            $heads[] = [$m[1], $letters];
            if (str_starts_with($m[1], 'ل')) $heads[] = ['ا' . $m[1], $letters];   // «للنور»
        }

        return $heads;
    }

    /** علامةٌ من الاسم في أوّله أو آخره، كما تُكتب وكما يكتبها JSON. والاقتباسُ المكشوفُ قد يُنهي نصَّ JSON فلا يُؤخذ @return list<string> */
    private static function marks(string $mark): array
    {
        $json = substr((string) json_encode($mark, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);

        return array_unique([$json, str_contains($mark, '"') ? '' : $mark]);
    }

    /** فاصلٌ يقطع الجملة بين كلمتي الاسم: «مع أحمد. محمد قال» ليس «أحمد محمد» */
    private static function breaks(string $between): string
    {
        return (string) preg_replace(['/(?<!\p{L})(\p{L})\./u', '/[^.,،؛;:!؟?\n\r{}\[\]|]+/u'], ['$1', ''], $between);
    }

    /** @return list<array{0: string, 1: int, 2: int}> الكلمةُ مطويّةً وأوّلُها وآخرُها بالبايت */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $m, PREG_OFFSET_CAPTURE);

        $out = [];
        foreach ($m[0] as [$word, $from]) {
            $folded = $this->folded[$word] ??= Text::loose($word);
            $prev = end($out);
            if ($prev !== false && preg_match(self::JOINED, $prev[0]) === 1 && (! str_ends_with($prev[0], 'عبد') || str_starts_with($folded, 'ال'))
                && preg_match('/^(?:[^\S\r\n]{1,2}|-)$/u', substr($text, $prev[2], $from - $prev[2])) === 1) {
                $out[count($out) - 1] = [$prev[0] . $folded, $prev[1], $from + strlen($word)];
            } else {
                $out[] = [$folded, $from, $from + strlen($word)];
            }
        }

        return $out;
    }

    /** يسأل القاعدةَ عن كلماتٍ لم يُسأل عنها. ولا يبقى في الذاكرة إلا اسمٌ كلماتُه كلُّها في النصّ */
    private function learn(array $words): void
    {
        $new = false;
        foreach ($words as [$word]) {
            foreach (self::heads($word) as [$head]) {
                $new = $new || ! isset($this->asked[$head]);
                $this->asked[$head] = true;
            }
        }
        if (! $new) return;

        foreach (self::RECORDS as $table => $kind) {
            foreach (DB::table($table)->select('id', 'name')->orderBy('id')->cursor() as $row) $this->keep((string) $row->name, $kind, $table, (string) $row->id);
        }
        foreach (self::MENTIONS as $table => $columns) {
            if (! SchemaCache::hasTable($table)) continue;   // كودٌ جديدٌ قبل هجرته
            foreach ($columns as $column => $kind) {
                if (! hub_has_col($table, $column)) continue;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة
                foreach (DB::table($table)->whereNotNull($column)->distinct()->orderBy($column)->pluck($column) as $name) $this->keep((string) $name, $kind);
            }
        }
        $this->first = [];
        foreach ($this->forms as $key => $f) $this->first[$f['words'][0]][] = (string) $key;
        foreach ($this->first as &$keys) usort($keys, fn (string $a, string $b) => [count($this->forms[$b]['words']), $a] <=> [count($this->forms[$a]['words']), $b]);
    }

    private function keep(string $name, string $kind, string $table = '', string $id = ''): void
    {
        $words = $this->words($name);
        while (count($words) > 1 && in_array($words[0][0], self::TITLES, true)) array_shift($words);
        $words = array_values(array_filter($words, fn (array $w, int $i) => $i === 0 || ! in_array($w[0], self::SON, true), ARRAY_FILTER_USE_BOTH));
        if ($words === [] || ($kind === 'U' && ! isset($this->asked[$words[0][0]]))) return;
        $cut = fn (array $from, array $to) => substr($name, $from[1], $to[2] - $from[1]);

        // علامةٌ ملتصقةٌ بأوّله أو آخره منه: «شركة "الصقر"»
        $lead = (string) preg_replace('/^.*\s/us', '', substr($name, 0, $words[0][1]));
        $tail = (string) preg_replace('/\s.*$/us', '', substr($name, end($words)[2]));
        $full = $this->written($words, $kind, $cut($words[0], end($words)), $lead, $tail);
        if ($full !== null && $id !== '') $this->forms[$full]['ids'][$table][$id] = $lead . $cut($words[0], end($words)) . $tail;

        foreach ($kind === 'U' ? $this->shorter($words) : [self::core($words)] as $short) {
            if (count($short) >= count($words)) continue;
            $alias = $this->written($short, $kind, $kind === 'U' ? implode(' ', array_map(fn (array $w) => $cut($w, $w), $short)) : $cut($short[0], end($short)));
            if ($alias !== null) $this->forms[$alias]['of'][implode(' ', array_column($words, 0))] = true;
        }
    }

    /** أوّلُ الاسم مع كلِّ اختيارٍ ممّا بعده بترتيبه، ممّا كُتب في النصّ @param list<array{0: string, 1: int, 2: int}> $words @return list<list<array{0: string, 1: int, 2: int}>> */
    private function shorter(array $words): array
    {
        $out = [[array_shift($words)]];
        foreach (array_slice(array_filter($words, fn (array $w) => isset($this->asked[$w[0]])), -6) as $w) {
            foreach ($out as $some) $out[] = [...$some, $w];
        }

        return array_slice($out, 1);
    }

    /** يحفظ الصيغةَ إن كانت كلماتُها كلُّها في النصّ، ويعيد مفتاحَها */
    private function written(array $words, string $kind, string $as, string $lead = '', string $tail = ''): ?string
    {
        foreach ($words as [$w]) if (! isset($this->asked[$w])) return null;
        $folded = array_column($words, 0);
        $key = implode(' ', $folded);
        if (preg_match('/\p{L}/u', $key) !== 1) return null;

        if ($kind === 'U' && isset($this->forms[$key])) $this->forms[$key]['kind'] = 'U';
        $this->forms[$key] ??= ['words' => $folded, 'show' => $lead . $as . $tail, 'gaps' => self::breaks($as), 'lead' => $lead, 'tail' => $tail, 'kind' => $kind, 'ids' => [], 'of' => [],
            'common' => count($folded) === 1 && (mb_strlen($key) < 3 || isset($this->ordinary()[$key]))];

        return $key;
    }

    /** بلا «شركة» في أوّله ولا «للتجارة العامة» في آخره @return list<array{0: string, 1: int, 2: int}> */
    private static function core(array $words): array
    {
        while (count($words) > 1 && in_array($words[0][0], self::FORMS, true)) array_shift($words);
        while (count($words) > 1 && in_array(end($words)[0], self::TRADES, true)) array_pop($words);

        return $words;
    }

    /** كلماتُ Hub نفسِه: عميلٌ اسمُه «المتجر» لا يُخفى من كلِّ جملةٍ فيها متجر، بل من صفّه وحدَه @return array<string, true> */
    private function ordinary(): array
    {
        if ($this->ordinary !== null) return $this->ordinary;

        $said = ['hub lynomia admin system user test demo api json model client customer supplier'];
        foreach (hub_modules() as $key => $def) {
            $said[] = $key . ' ' . ($def['label'] ?? '');
            foreach ((array) ($def['fields'] ?? []) as $f) {
                $said[] = ($f['key'] ?? '') . ' ' . ($f['label'] ?? '') . ' ' . implode(' ', array_filter((array) ($f['options'] ?? []), 'is_string'));
            }
        }
        $this->ordinary = [];
        foreach ($this->words(implode(' ', $said)) as [$w]) {
            foreach (self::heads($w) as [$head]) $this->ordinary[$head] = true;
        }

        return $this->ordinary;
    }
}
