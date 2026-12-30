<?php

namespace App\Support\Ai\Ask\Tools;

/** ناتجُ أداةٍ مسجَّلة — والأرقامُ التي يجوز قولُها هي `measured` وقيمُ `rows` */
final readonly class AskToolResult
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<MeasuredValue>  $measured
     * @param  list<string>  $sources  سجلّاتٌ قُرئت `module:id` — يُعاد فحصُها قبل عرضِ جوابٍ محفوظ
     * @param  string|null  $note  نصٌّ كتبته الأداةُ نفسُها (تعريفٌ · تحذيرٌ · كيف يُقرأ)
     * @param  array<string, mixed>  $seen  ما يلزم `AskTool::stillVisible` لاحقاً — معرّفاتٌ لا قيم
     */
    private function __construct(
        public ?string $error,
        public array $rows,
        public array $measured,
        public array $sources,
        public ?string $note,
        public bool $truncated,
        public array $seen,
    ) {}

    public static function ok(array $rows, array $measured = [], array $sources = [], ?string $note = null,
                              bool $truncated = false, array $seen = []): self
    {
        return new self(null, array_values($rows), array_values($measured), array_values($sources), $note, $truncated, $seen);
    }

    /** لا قراءةَ: السببُ يصل النموذجَ، ولا رقمَ بعده — المجهولُ ليس صفراً */
    public static function unavailable(string $why): self
    {
        return new self($why, [], [], [], null, false, []);
    }

    /** بشكلِ `AskTools::run` ومعه ما زاده العقد @return array<string, mixed> */
    public function toArray(string $tool, ?string $module): array
    {
        return ['ok' => $this->error === null, 'tool' => $tool, 'module' => $module, 'rows' => $this->rows,
            'count' => null, 'error' => $this->error, 'truncated' => $this->truncated, 'directory' => false,
            'registered' => true, 'measured' => array_map(fn (MeasuredValue $m) => $m->toArray(), $this->measured),
            'refs' => $this->sources, 'note' => $this->note, 'seen' => $this->seen];
    }
}
