<?php

namespace App\Support\Fabric\Datasets;

/**
 * نوعٌ واحدٌ ممّا يقوله مصدر: حقولُه، والحقلُ الذي يقول متى، وما يتبعه، ومجالُ قراءته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Datasets/Dataset.php
 */
final class Dataset
{
    /** @var list<string> */
    private readonly array $needed;

    private readonly ?string $about;

    /**
     * @param  array<string, Field>  $fields
     * @param  array<string, Dataset>  $children  صفوفٌ تدخل معه وتتغيّر وتخرج معه
     * @param  ?GoesOn  $goesOn  null لما وقع في يومٍ وانتهى فيه
     */
    private function __construct(public readonly string $key, public readonly string $area, public readonly string $moment, public readonly array $fields, public readonly array $children, public readonly ?GoesOn $goesOn = null)
    {
        $needed = [];
        $about = null;
        foreach ($fields as $name => $field) {
            if ($field->isRequired) $needed[] = $name;
            if ($field->isAboutAPerson()) $about ??= $name;
        }
        [$this->needed, $this->about] = [$needed, $about];
    }

    /**
     * @param  array<string, string>  $fields  كما يقرؤها `Field::read`
     * @param  array<string, array<string, string>>  $children
     */
    public static function of(string $key, string $area, string $moment, array $fields, array $children = [], ?GoesOn $goesOn = null): self
    {
        $below = [];
        foreach ($children as $name => $theirs) $below[$name] = new self($name, $area, $moment, self::readAll($theirs), []);

        return new self($key, $area, $moment, self::readAll($fields), $below, $goesOn);
    }

    public function table(): string
    {
        return 'fabric_' . $this->key;
    }

    /** @return list<string> */
    public function required(): array
    {
        return $this->needed;
    }

    /** ما يقوم بلا يومٍ له، كعرضٍ أو حملة: له آخرُ مرّةٍ قيل فيها لا غير */
    public function isStanding(): bool
    {
        return $this->moment === 'seen_at';
    }

    /** الحقلُ الذي يقول عمّن هو. لا نوعَ له اثنان */
    public function person(): ?string
    {
        return $this->about;
    }

    /** @return list<string> حقولٌ لا يراها من يقرأ النوعَ وحده: بصمةُ شخصٍ أو بيانُ البنك */
    public function withheld(): array
    {
        return array_keys(array_filter($this->fields, static fn (Field $f): bool => in_array($f->type, ['person', 'private'], true)));
    }

    /** @param array<string, string> $told @return array<string, Field> */
    private static function readAll(array $told): array
    {
        $read = [];
        foreach ($told as $name => $said) $read[$name] = Field::read($name, $said);

        return $read;
    }
}
