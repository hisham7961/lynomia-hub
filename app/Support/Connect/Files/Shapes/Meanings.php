<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\TableFile;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;

/**
 * كلُّ ما قد يعنيه عمودٌ في جدولٍ من نوع، كلٌّ بكلمةٍ واحدة: `key` رقمُه، أو حقلٌ منه (`booked_on`)، أو أحدُ جانبي مبلغ
 * (`amount:in` و`amount:out`، أو `amount:side` لما يقول أيَّهما هو)، أو حقلٌ من جزءٍ منه (`part:2:amount`: ثالثُ الأجزاء التي يعرفها النوع).
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/lib/enterprise/fileShape.js (meaningsOf) وbackend/app/Domain/Connect/Files/Kinds/Template.php (parts)
 *
 * @phpstan-type Meaning array{label: string, field: ?Field, dataset: Dataset, part: ?int, name: string, side: ?string}
 */
final class Meanings
{
    /** رقمُ السطر، أو رقمُ المستند الذي تنتمي إليه أسطرٌ عدّة */
    public const NUMBER = 'key';

    /** @var array<string, Meaning> */
    private readonly array $all;

    public function __construct(private readonly Kind $kind)
    {
        $dataset = Datasets::get($kind->dataset);
        // حيث يرقّم السطرَ ما يقوله عن نفسه لا عمودَ لرقمه
        $all = $kind->number === Kind::TOGETHER ? [] : [self::NUMBER => ['label' => Labels::number($kind->children === []), 'field' => null, 'dataset' => $dataset, 'part' => null, 'name' => self::NUMBER, 'side' => null]];
        foreach ($dataset->fields as $name => $field) {
            if ($field->type === 'map') continue;
            $all[$name] = ['label' => Labels::field($name), 'field' => $field, 'dataset' => $dataset, 'part' => null, 'name' => $name, 'side' => null];
            if ($dataset->key !== 'movements' || $name !== 'amount') continue;
            foreach (['in' => 'الداخل', 'out' => 'الخارج', 'side' => 'مدين أو دائن'] as $side => $called) $all["{$name}:{$side}"] = [...$all[$name], 'label' => $all[$name]['label'] . ': ' . $called, 'side' => $side];
        }
        foreach ($kind->children as $at => $part) {
            foreach ($dataset->children[$part['dataset']]->fields as $name => $field) {
                // ما يقوله الجزءُ بنفسه لا يُسأل عنه عمود
                if ($field->type === 'map' || array_key_exists($name, $part['fixed'])) continue;
                $all["part:{$at}:{$name}"] = ['label' => $this->nameOf($at) . ': ' . Labels::field($name), 'field' => $field, 'dataset' => $dataset->children[$part['dataset']], 'part' => $at, 'name' => $name, 'side' => null];
            }
        }
        $this->all = $all;
    }

    /** @return array<string, Meaning> */
    public function all(): array
    {
        return $this->all;
    }

    public function has(string $token): bool
    {
        return isset($this->all[$token]);
    }

    /** @return Meaning */
    public function get(string $token): array
    {
        return $this->all[$token];
    }

    /** أهو حقلٌ يقول إحدى كلماتنا، فتُشرح كلماتُ عموده؟ */
    public function isOfWords(string $token): bool
    {
        return ($this->all[$token]['field'] ?? null)?->type === 'one_of';
    }

    /** @return list<array{label: ?string, options: array<string, string>}> كما تُعرض: ما هو من السطر نفسِه، ثم كلُّ جزءٍ وحدَه */
    public function choices(): array
    {
        $groups = [];
        foreach ($this->all as $token => $its) $groups[$its['part'] ?? -1][$token] = $its['label'];

        return array_map(fn (int $at): array => ['label' => $at < 0 ? null : $this->nameOf($at), 'options' => $groups[$at]], array_keys($groups));
    }

    /** كلمتُنا حيث تُفهم كلمةُ الجدول بلا أن يشرحها أحد (كما يفعل {@see Shaper})، أو null */
    public function understood(string $token, string $theirs): ?string
    {
        ['name' => $name, 'dataset' => $dataset, 'field' => $field] = $this->all[$token];
        $itself = str_replace([' ', '-'], '_', mb_strtolower($theirs));

        return Kinds::wordsOf($dataset->key, $name)[TableFile::plain($theirs)] ?? (in_array($itself, $field->words ?? [], true) ? $itself : null);
    }

    /**
     * ما تعنيه كلماتُ عمودٍ اختير الآن، في الأرجح.
     *
     * @param  list<string>  $there  ما يقف فيه
     * @return array{words: array<string, string>, else: string}
     */
    public function guessed(string $token, array $there): array
    {
        ['part' => $part, 'name' => $name, 'dataset' => $dataset, 'field' => $field] = $this->all[$token];
        $guess = $field === null ? [] : Proposal::explained($field, $dataset, $there);
        $known = $part === null ? [] : $this->kind->children[$part]['columns'][$name][2]['words'] ?? [];
        // للنوع المجهّز كلماتٌ معروفةٌ في هذا الحقل، فما ليس منها يُسأل عنه
        $isAsked = $part === null && isset($this->kind->fixed[$name]) && Kinds::wordsOf($dataset->key, $name) !== [];

        return ['words' => ($guess['words'] ?? []) + $known, 'else' => $isAsked ? '' : $guess['else'] ?? ''];
    }

    /** اسمُ جزء: ما هو، وأيُّ نوعٍ منه */
    private function nameOf(int $at): string
    {
        ['dataset' => $dataset, 'fixed' => $fixed] = $this->kind->children[$at];
        $field = isset($fixed['kind']) ? 'kind' : 'action';

        return Labels::dataset($dataset) . (isset($fixed[$field]) ? ': ' . Labels::word($dataset, $field, (string) $fixed[$field]) : '');
    }
}
