<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Template;
use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Fabric\CanonicalJson;

/**
 * **معنى أعمدة جدول: كما يقوله شخصٌ على الشاشة عموداً عموداً ({@see Meanings})، وكما يُحفظ شكلاً ({@see Shape}) حقلاً حقلاً.**
 *
 * يُبدأ من أساس: ما اقتُرح، أو ما يُقرأ به الآن. وما لم يغيّره الشخصُ يبقى كما هو بكلِّ ما فيه، ومنه ما لا يختاره ويُقال له: عمودٌ
 * يُضاف مبلغُه، ومبلغٌ كُتب بلا إشارته.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/lib/enterprise/fileShape.js وbackend/resources/js/components/enterprise/files/FileShape.vue
 *
 * @phpstan-type Said array{means: array<string, list<string>>, words: array<string, array<string, string>>, others: array<string, string>, always: array<string, mixed>, days: ?string, amounts: ?string, currency: ?string}
 */
final class ShapeForm
{
    /** ما يُشرح من كلمات عمود، وما تحمله كلٌّ منها */
    private const MOST_WORDS = 60;

    private const LONGEST_WORD = 120;

    public readonly Meanings $meanings;

    /** @var array<string, array<string, mixed>> بالمعنى، ما يقوله الأساس */
    private array $told = [];

    /** @var array<int, true> الأجزاءُ التي في الأساس */
    private array $parts = [];

    /** @var list<string> ما قد يُقرأ من أعمدة الجدول */
    private readonly array $open;

    /**
     * @param  array<string, mixed>  $base  بدنُ الشكل الذي يُبدأ منه
     * @param  list<string>  $headings  أعمدةُ الجدول بترتيبها
     * @param  list<string>  $leftOut  ما لا يُقرأ منه شيءٌ أبداً
     */
    public function __construct(public readonly Kind $kind, private readonly array $base, public readonly array $headings, public readonly array $leftOut = [])
    {
        $this->meanings = new Meanings($kind);
        $this->open = array_values(array_diff($headings, $leftOut));
        $shape = Shape::of($base);
        foreach ($shape->columns as $name => $told) $this->told[$name] = $told;
        foreach ($this->placed($shape->children) as $at => $columns) {
            $this->parts[$at] = true;
            foreach ($columns as $name => $told) $this->told["part:{$at}:{$name}"] = $told;
        }
    }

    /**
     * بصمةُ ما بُنيت عليه الاستمارة. وجوابٌ عن غيرها لا يُؤخذ: ربما أعاد أحدٌ فحصَ الملفّ بنوعٍ آخر في هذه الأثناء.
     *
     * @param  ?int  $mapping  الشكلُ الذي قُرئ به
     */
    public function mark(?int $mapping): string
    {
        return CanonicalJson::digest([$this->kind->key, $mapping, $this->headings, $this->leftOut, Shape::of($this->base)->body()]);
    }

    /** @return Said الاستمارةُ قبل أن يغيّر فيها أحدٌ شيئاً */
    public function asItStands(): array
    {
        $shape = Shape::of($this->base);
        $said = ['means' => [], 'words' => [], 'others' => [], 'always' => $this->always(), 'days' => $shape->days, 'amounts' => $shape->amounts, 'currency' => $shape->currency];
        $means = array_fill_keys(array_filter((array) ($shape->key['from'] ?? []), is_string(...)), [Meanings::NUMBER]);
        foreach ($this->told as $token => $told) {
            foreach ((array) ($told['from'] ?? []) as $heading) $means[$heading][] = $token;
            foreach (['in', 'out', 'side'] as $side) if (isset($told[$side])) $means[$told[$side]][] = "{$token}:{$side}";
            if (isset($told['from']) && $this->meanings->isOfWords($token)) [$said['words'][$token], $said['others'][$token]] = [self::withWords([], $told['words'] ?? []), $told['else'] ?? ''];
        }
        foreach ($this->open as $heading) {
            $its = array_values(array_filter($means[$heading] ?? [], $this->meanings->has(...)));
            if ($its !== []) $said['means'][$heading] = $its;
        }

        return $said;
    }

    /**
     * ما في الاستمارة كما أرسلها المتصفّح، ولا شيءَ غيرُه: `means[موضعُ العمود][]`، و`also[at|means]` لعمودٍ يُضاف إليه معنىً آخر،
     * و`words[معنى][n][said|is]`، و`others[معنى]`، و`always[معنى]`، و`days` و`amounts` و`currency`.
     *
     * @param  array<array-key, mixed>  $in
     * @return Said
     */
    public function heard(array $in): array
    {
        $list = static fn (mixed $one): array => is_array($one) ? $one : [];
        $text = static fn (mixed $one): string => is_string($one) ? trim($one) : '';
        [$days, $amounts] = [$text($in['days'] ?? null), $text($in['amounts'] ?? null)];
        $said = [
            'means' => [], 'words' => [], 'others' => [], 'always' => $this->always(),
            'days' => in_array($days, WrittenDays::ALL, true) ? $days : null, 'amounts' => in_array($amounts, Amounts::ALL, true) ? $amounts : null,
            'currency' => mb_strtoupper(mb_substr($text($in['currency'] ?? null), 0, 16)) ?: null,
        ];

        [$means, $also] = [$list($in['means'] ?? null), $list($in['also'] ?? null)];
        if (ctype_digit($at = $text($also['at'] ?? null))) $means[(int) $at] = [...array_values($list($means[(int) $at] ?? null)), $also['means'] ?? null];
        foreach ($means as $at => $tokens) {
            $heading = $this->headings[$at] ?? null;
            $its = array_values(array_unique(array_filter(array_map($text, array_values($list($tokens))), $this->meanings->has(...))));
            if ($its !== [] && in_array($heading, $this->open, true)) $said['means'][$heading] = $its;
        }
        foreach ($list($in['others'] ?? null) as $token => $is) {
            if (! $this->meanings->isOfWords((string) $token)) continue;

            $words = [];
            foreach (array_slice(array_filter($list($in['words'][$token] ?? null), is_array(...)), 0, 4 * self::MOST_WORDS) as $one) $words[$text($one['said'] ?? null)] = $text($one['is'] ?? null);
            $said['others'][$token] = $text($is);
            $said['words'][$token] = self::withWords($this->told[$token]['words'] ?? [], $words);
        }
        foreach ($list($in['always'] ?? null) as $token => $is) if ($this->meanings->isOfWords((string) $token)) $said['always'][$token] = $text($is);

        return $said;
    }

    /**
     * معانٍ لها كلماتٌ لم تُعرض على الشخص: عمودٌ اختير الآن، فيرى كلماتِه قبل أن يؤكّده.
     *
     * @param  Said  $said
     * @return list<string>
     */
    public function unseen(array $said): array
    {
        return array_values(array_filter(self::chosen($said), fn (string $token): bool => $this->meanings->isOfWords($token) && ! array_key_exists($token, $said['others'])));
    }

    /**
     * الشكلُ الذي تقوله الاستمارة. وما ينقصه يقوله {@see Shape::problems()}.
     *
     * @param  Said  $said
     *
     * @throws ImportRefused
     */
    public function shape(array $said): Shape
    {
        $told = $columns = $parts = [];
        foreach (self::chosen($said) as $token) {
            ['side' => $side, 'name' => $name] = $this->meanings->get($token);
            $from = $this->headingsOf($token, $said);
            if ($token === Meanings::NUMBER || $from === []) continue;
            if ($side === null) {
                $told[$token] = $this->entry($token, $from, $said) + ($told[$token] ?? []);

                continue;
            }
            // للمبلغ عمودٌ واحد، أو عمودٌ لما دخل وعمودٌ لما خرج. ولا يُختار من غير ذلك شيءٌ بلا سؤال
            if (count($from) > 1 || in_array($side === 'side' ? "{$name}:in" : $name, self::chosen($said), true) || ($side === 'side' && in_array("{$name}:out", self::chosen($said), true))) throw new ImportRefused('shape.amount_told_twice');
            $told[$name][$side] = $from[0];
        }
        foreach ($said['always'] as $token => $is) if ($is !== '') $told[$token] ??= ['is' => $is];

        foreach ($told as $token => $one) {
            ['part' => $part, 'name' => $name] = $this->meanings->get($token);
            if ($part === null) $columns[$name] = $one;
            else $parts[$part][$name] = $one;
        }
        $base = Shape::of($this->base);
        $asked = [...$base->asked(), ...$this->kind->asks];
        foreach ($asked as $name) if ($name !== Meanings::NUMBER) $columns[$name] ??= ['asked' => true];
        $children = $this->children($parts);
        $columns = Proposal::summed($this->kind, $columns, $children);
        $number = $this->headingsOf(Meanings::NUMBER, $said);

        return Shape::of([
            ...$base->body(), 'dataset' => $this->kind->dataset, 'headings' => $this->headings, 'columns' => $columns, 'children' => $children, 'days' => $said['days'], 'amounts' => $said['amounts'], 'currency' => $said['currency'],
            'key' => match (true) {
                $this->kind->number === Kind::TOGETHER => Proposal::together($this->kind, $columns),
                $number !== [] => ['from' => self::inOrder((array) ($base->key['from'] ?? []), $number)],
                default => in_array(Meanings::NUMBER, $asked, true) ? ['asked' => true] : null,
            },
        ]);
    }

    /**
     * كلماتُ الأعمدة المختارة التي تحتاج إلى معنى: ما يقف منها في الجدول، ثم ما يُعرف من قبل وليس فيه.
     *
     * @param  Said  $said
     * @param  array<string, list<string>>  $there  بالعمود، ما يقف في أوّل أسطره
     * @return list<array{token: string, label: string, columns: list<string>, here: list<array{said: string, is: string, isOurs: bool}>, known: list<array{said: string, is: string, isOurs: bool}>, else: string, words: array<string, string>}>
     */
    public function explaining(array $said, array $there): array
    {
        $all = [];
        foreach (self::chosen($said) as $token) {
            ['field' => $field, 'dataset' => $dataset, 'label' => $label] = $this->meanings->get($token);
            if ($field === null || ! $this->meanings->isOfWords($token)) continue;

            $columns = $this->headingsOf($token, $said);
            $standing = array_slice(array_values(array_unique(array_merge(...array_map(static fn (string $one): array => $there[$one] ?? [], $columns)))), 0, self::MOST_WORDS);
            $its = array_key_exists($token, $said['others']) ? ['words' => $said['words'][$token] ?? [], 'else' => $said['others'][$token]] : $this->meanings->guessed($token, $standing);

            $known = [];
            foreach ($its['words'] as $theirs => $is) $known[TableFile::plain((string) $theirs)] = [(string) $theirs, $is];
            // كلمةٌ نفهمها بلا شرحٍ لا تُترك «كأيِّ كلمةٍ أخرى»: تُقرأ بمعناها على أيِّ حال
            $told = function (string $theirs, string $is) use ($token): array {
                $ours = $this->meanings->understood($token, $theirs);

                return ['said' => $theirs, 'is' => $is === '' ? (string) $ours : $is, 'isOurs' => $ours !== null];
            };
            $here = array_map(static fn (string $theirs): array => $told($theirs, $known[TableFile::plain($theirs)][1] ?? ''), $standing);
            foreach ($standing as $theirs) unset($known[TableFile::plain($theirs)]);

            $all[] = ['token' => $token, 'label' => $label, 'columns' => $columns, 'here' => $here, 'known' => array_map(static fn (array $one): array => $told($one[0], $one[1]), array_values($known)), 'else' => $its['else'], 'words' => Template::words($dataset->key, $field)];
        }

        return $all;
    }

    /**
     * ما لا بدّ أن يقوله كلُّ سطرٍ ولا يقوله عمود، فيُقال مرّةً للأسطر كلِّها.
     *
     * @param  Said  $said
     * @return array<string, array{label: string, is: string, words: array<string, string>}>
     */
    public function constants(array $said): array
    {
        $chosen = self::chosen($said);
        $inUse = array_filter(array_map(fn (string $token): ?int => $this->meanings->get($token)['part'], $chosen), is_int(...));

        $all = [];
        foreach ($this->meanings->all() as $token => ['field' => $field, 'part' => $part, 'name' => $name, 'dataset' => $dataset, 'label' => $label]) {
            if ($field === null || ! $this->meanings->isOfWords($token) || in_array($token, $chosen, true)) continue;
            $usual = $part === null ? $this->kind->fixed[$name] ?? null : null;
            $isNeeded = $field->isRequired && ($part === null || in_array($part, $inUse, true));
            if (! $isNeeded && $usual === null && ! array_key_exists($token, $said['always']) && ! ($part === null && in_array($name, $this->kind->needs, true))) continue;

            // ما يقوله النوعُ عادةً يقف هنا مختاراً ليراه الشخص. ولا يُكتب ما لم يُرسَل
            $all[$token] = ['label' => $label, 'is' => (string) ($said['always'][$token] ?? $usual), 'words' => Template::words($dataset->key, $field)];
        }

        return $all;
    }

    /**
     * ما يُقرأ مع عمودٍ ولم يختره أحد، ليُقال له: ما يُضاف إلى مبلغه، وأنّه يُقرأ بعكس إشارته.
     *
     * @param  Said  $said
     * @return array<string, list<array{label: string, plus: ?string, isTurned: bool}>> بالعمود
     */
    public function notes(array $said): array
    {
        $notes = [];
        foreach (self::chosen($said) as $token) {
            ['field' => $field, 'side' => $side, 'label' => $label] = $this->meanings->get($token);
            if ($field === null || $side !== null) continue;

            $from = $this->headingsOf($token, $said);
            $told = $this->entry($token, $from, $said);
            [$plus, $isTurned] = [$told['plus'] ?? null, ($told['minus'] ?? false) === true];
            if ($plus !== null || $isTurned) foreach ($from as $heading) $notes[$heading][] = ['label' => $label, 'plus' => $plus, 'isTurned' => $isTurned];
        }

        return $notes;
    }

    /** @return array<string, mixed> ما هو واحدٌ في كلِّ سطرٍ من الأساس. وما يقوله الجزءُ بنفسه ليس منه */
    private function always(): array
    {
        return array_map(static fn (array $told): mixed => $told['is'], array_filter($this->told, fn (array $told, string $token): bool => array_key_exists('is', $told) && $this->meanings->has($token), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * ما يُحفظ لحقلٍ تقوله هذه الأعمدة. حقلٌ بقيت أعمدتُه هي هي يبقى كما كان بترتيبها وما معها، وحقلٌ اختيرت له أعمدةٌ أخرى
     * يأخذ ما يعرفه النوعُ عنه.
     *
     * @param  list<string>  $headings
     * @param  Said  $said
     * @return array<string, mixed>
     */
    private function entry(string $token, array $headings, array $said): array
    {
        $before = $this->told[$token] ?? [];
        $was = array_values((array) ($before['from'] ?? []));
        $isTheSame = $was !== [] && array_diff($was, $headings) === [] && array_diff($headings, $was) === [];
        $told = ['from' => self::inOrder($was, $headings)] + ($isTheSame ? array_diff_key($before, ['side' => true]) : $this->alsoSaid($token, $headings));

        // عمودٌ قال الشخصُ إنّه غيرُ مستعملٍ لا يُضاف منه شيء
        if (isset($told['plus']) && ! isset($said['means'][$told['plus']])) unset($told['plus']);
        if (! $this->meanings->isOfWords($token)) return $told;

        $words = array_filter($said['words'][$token] ?? [], static fn (string $is): bool => $is !== '');
        $else = $said['others'][$token] ?? '';

        return array_diff_key($told, ['words' => true, 'else' => true]) + ($words === [] ? [] : ['words' => $words]) + ($else === '' ? [] : ['else' => $else]);
    }

    /**
     * ما يعرفه النوعُ المجهّزُ عن مبلغٍ فوق اسم عموده: عمودٌ خُصم منه، وأنّه يُكتب بلا إشارته.
     *
     * @param  list<string>  $headings
     * @return array<string, mixed>
     */
    private function alsoSaid(string $token, array $headings): array
    {
        ['part' => $part, 'name' => $name] = $this->meanings->get($token);
        $more = $part === null ? [] : $this->kind->children[$part]['columns'][$name][2] ?? [];
        $names = array_map(TableFile::plain(...), $more['plus'] ?? []);
        $plus = array_values(array_filter($this->open, static fn (string $one): bool => in_array(TableFile::plain($one), $names, true) && ! in_array($one, $headings, true)));

        return ($plus === [] ? [] : ['plus' => $plus[0]]) + (($more['minus'] ?? false) === true ? ['minus' => true] : []);
    }

    /**
     * أجزاءُ الجدول بما قيل عنها. وجزءٌ كان فيه وأُلغي عمودُه اللازمُ لم يعد فيه.
     *
     * @param  array<int, array<string, array<string, mixed>>>  $parts
     * @return list<array{dataset: string, columns: array<string, array<string, mixed>>}>
     */
    private function children(array $parts): array
    {
        ksort($parts);
        $children = [];
        foreach ($parts as $at => $columns) {
            // ما هو واحدٌ في كلِّ سطرٍ لا يضع جزءاً في جدولٍ لا عمودَ له فيه
            if (array_column($columns, 'from') === []) continue;

            $part = $this->kind->children[$at];
            // العنوانُ يقول رقمُ أيِّ شيءٍ تحته
            $about = $part['about'][TableFile::plain((string) ($columns['for_key']['from'][0] ?? ''))] ?? null;
            $columns = [...array_map(static fn (mixed $is): array => ['is' => $is], $about === null ? $part['fixed'] : ['for_kind' => $about] + $part['fixed']), ...$columns];
            $required = array_filter($this->meanings->all(), static fn (array $one): bool => $one['part'] === $at && $one['field']?->isRequired === true && $one['field']->type !== 'currency');
            $isWhole = array_diff(array_column($required, 'name'), array_keys($columns)) === [];
            if ($isWhole || ! isset($this->parts[$at])) $children[] = ['dataset' => $part['dataset'], 'columns' => $columns];
        }

        return $children;
    }

    /**
     * أيُّ جزءٍ ممّا يعرفه النوعُ هو كلُّ جزءٍ في الشكل. أكثرُها تحديداً أوّلاً، و`for_kind` لا يُقارن حيث يقوله العنوان.
     *
     * @param  list<array{dataset: string, columns: array<string, array<string, mixed>>}>  $children
     * @return array<int, array<string, array<string, mixed>>>
     */
    private function placed(array $children): array
    {
        $fixed = array_map(static fn (array $part): array => ($part['about'] ?? []) === [] ? $part['fixed'] : array_diff_key($part['fixed'], ['for_kind' => true]), $this->kind->children);
        uasort($fixed, static fn (array $one, array $other): int => count($other) <=> count($one));

        $placed = [];
        foreach ($children as $child) {
            foreach ($fixed as $at => $its) {
                $isIt = ! isset($placed[$at]) && $this->kind->children[$at]['dataset'] === $child['dataset'] && array_filter($its, static fn (mixed $is, string $name): bool => ($child['columns'][$name]['is'] ?? null) !== $is, ARRAY_FILTER_USE_BOTH) === [];
                if (! $isIt) continue;
                $placed[$at] = $child['columns'];

                break;
            }
        }

        return $placed;
    }

    /**
     * كلماتٌ قيل معناها فوق ما قيل من قبل. والكلمةُ هي هي كيفما كُتبت: كبُرت أحرفُها أو شُكّلت. ورقمُ بطاقةٍ ليس كلمة، ولا يُحفظ.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $told
     * @return array<string, string>
     */
    private static function withWords(array $before, array $told): array
    {
        $words = array_map(static fn (mixed $is): string => is_string($is) ? $is : '', $before);
        foreach ($told as $theirs => $is) {
            $theirs = mb_substr((string) $theirs, 0, self::LONGEST_WORD);
            if ($theirs === '' || ! is_string($is) || Unwelcome::without($theirs) !== $theirs) continue;

            $same = array_values(array_filter(array_keys($words), static fn (int|string $one): bool => TableFile::plain((string) $one) === TableFile::plain($theirs)));
            // آخرُ ما قيل عنها هو ما يُقرأ
            if ($same !== [] && $words[$same[count($same) - 1]] === $is) continue;
            foreach ($same as $one) unset($words[$one]);
            $words[$theirs] = $is;
        }

        return $words;
    }

    /**
     * @param  Said  $said
     * @return list<string> الأعمدةُ التي قيل إنّها تعني هذا
     */
    private function headingsOf(string $token, array $said): array
    {
        return array_values(array_filter($this->open, static fn (string $one): bool => in_array($token, $said['means'][$one] ?? [], true)));
    }

    /**
     * @param  Said  $said
     * @return list<string> كلُّ معنىً اختير لعمود
     */
    private static function chosen(array $said): array
    {
        return array_values(array_unique(array_merge(...array_values($said['means']))));
    }

    /**
     * ما بقي من أعمدة الحقل بترتيبه الأوّل، ثم ما أُضيف: يُقرأ أوّلُ واحدٍ منها فيه شيء.
     *
     * @param  array<int, mixed>  $was
     * @param  list<string>  $headings
     * @return list<string>
     */
    private static function inOrder(array $was, array $headings): array
    {
        return [...array_values(array_intersect($was, $headings)), ...array_values(array_diff($headings, $was))];
    }
}
