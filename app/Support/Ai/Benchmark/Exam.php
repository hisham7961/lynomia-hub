<?php

namespace App\Support\Ai\Benchmark;

use App\Support\Ai\Privacy\Classification;
use App\Contracts\AskGenerator;
use App\Models\AiModel;
use App\Support\Ai\Routing\AiPurposes;

/**
 * **سؤالٌ واحدٌ على نموذجٍ بعينِه** (C-054): مولِّدُ «اسأل Hub» نفسُه بتعليماتِه ووصفِ أدواتِه، مقيّداً بهذا النموذجِ بلا
 * احتياط، ومنسوباً في الدفترِ إلى جولةِ القياس، وتُسأل ميزانيّتُها قبل كلِّ محاولة.
 */
final class Exam implements AskGenerator
{
    /** يعرفه `AskAudit`: سؤالٌ عن شركةٍ مصنوعةٍ ليس قراءةَ أحدٍ لبياناتِنا */
    public const LABEL = 'benchmark';

    /** @var list<array{0: string, 1: ?string}> */
    private array $calls = [];

    private bool $broke = false;

    /** @param  \Closure(): int  $left  ما بقي من ميزانيّةِ الجولة الآن (ميكرو) */
    public function __construct(
        private readonly AskGenerator $asks,
        private readonly AiModel $model,
        private readonly string $run,
        private readonly string $case,
        private readonly \Closure $left,
    ) {}

    public function govern(array $ctx): void
    {
        $this->asks->govern([
            'only' => $this->model,
            'sensitivity' => Classification::PUBLIC,   // شركةٌ مصنوعة، ولو حملت أدواتُها درجةَ السجلّات الحقيقيّة
            'affordable' => $this->affords(...),
            'feature' => AiPurposes::BENCHMARK,
            'correlation' => $this->run,
            'request_id' => $this->case,
        ] + $ctx);
    }

    public function asking(string $question): void
    {
        $this->asks->asking($question);
    }

    public function step(string $envelope, array $tools, array $history): array
    {
        $out = $this->asks->step($envelope, $tools, $history);
        if (($out['kind'] ?? null) === 'tool') {
            $module = $out['args']['module'] ?? null;
            $this->calls[] = [(string) ($out['tool'] ?? ''), is_string($module) ? $module : null];
        }

        return $out;
    }

    public function isLive(): bool
    {
        return $this->asks->isLive();
    }

    public function label(): string
    {
        return self::LABEL;
    }

    /** ما طلب قراءتَه بترتيبِه @return list<array{0: string, 1: ?string}> */
    public function calls(): array
    {
        return $this->calls;
    }

    /** أوقفته ميزانيّةُ الجولة في إحدى محاولاتِه، ولو خرج بعدها جواب: فلا يُحكم عليه به */
    public function broke(): bool
    {
        return $this->broke;
    }

    /** ونموذجٌ جُهل سعرُه في الأثناء لا يمرّ تحت سقف */
    private function affords(?int $micro): bool
    {
        if ($micro !== null && $micro <= ($this->left)()) return true;
        $this->broke = true;

        return false;
    }
}
