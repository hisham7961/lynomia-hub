<?php

namespace App\Support\Ai\Ask;

use App\Models\AskThread;
use App\Models\User;

/**
 * **ما يفتح به السائلُ سؤالَه**: محادثتُه، والسجلُّ الذي أمامه. بابٌ واحدٌ للويب والجوال، بالبثّ وبدونه.
 *
 * والمحادثةُ عن سجلٍّ تبقى عنه: سؤالُ المتابعةِ يرسل المحادثةَ وحدَها، والخادمُ يعرف عمَّ هي. ومن فتح سجلّاً آخرَ بدأ محادثةً عنه.
 */
final class AskOpening
{
    /** @param  bool  $typed  كتبه صاحبُه، أو صاغه الخادمُ عن السجل */
    private function __construct(public readonly string $question, public readonly bool $typed, public readonly ?AskThread $thread, public readonly ?AskSubject $about) {}

    /**
     * @param  array<string, mixed>  $in  `q` و`thread` و`module` و`id` كما وصلت
     * @return ?self `null` ⇒ ٤٠٤: محادثةُ غيره، أو سجلٌّ ليس له أو لا وجودَ له
     */
    public static function of(User $u, array $in): ?self
    {
        $given = fn (string $k) => ($in[$k] ?? null) !== null && $in[$k] !== '';
        $thread = null;
        if ($given('thread') && ($thread = AskMemory::open($u, is_string($in['thread']) ? $in['thread'] : '-')) === null) return null;
        $about = AskSubject::ofThread($thread);
        $q = is_string($in['q'] ?? null) ? $in['q'] : '';
        if ($given('module') || $given('id')) {
            $opened = AskSubject::resolve($u, $in['module'] ?? null, $in['id'] ?? null);
            if ($opened === null) return null;
            if ($about === null || ! $opened->is($about)) $thread = null;
            $about = $opened;
        }
        // فتح سجلّاً ولم يكتب سؤالاً: الخادمُ يصوغه
        $typed = ! isset($opened) || trim($q) !== '';

        return new self($typed ? $q : $opened->question(), $typed, $thread, $about);
    }

    /** @return array<string, mixed> شكلُ `AskPipeline::ask` */
    public function ask(User $u, ?\Closure $progress = null): array
    {
        return AskPipeline::ask($this->question, $u, null, AskMemory::earlierQuestions($this->current()), $progress, $this);
    }

    /** يحفظ السؤالَ وجوابَه في محادثته ويعيدها. `null`: لا تُحفظ، أو محاها صاحبُها والجوابُ في الطريق */
    public function record(User $u, array $result): ?AskThread
    {
        return AskMemory::record($u, $this->current(), $this->question, $result, $this->about);
    }

    /** ما بلغ سقفَ أدواره لا يُزاد عليه: محادثةٌ جديدةٌ عن السجلِّ نفسِه */
    private function current(): ?AskThread
    {
        return $this->thread !== null && AskMemory::full($this->thread) ? null : $this->thread;
    }

    /** ما يُضاف قبل السؤالِ حين يُرسل */
    public function framed(string $asked): string
    {
        return $this->about?->framed($asked) ?? $asked;
    }

    /**
     * ما فُتح عليه السؤالُ، يُقرأ قبل أوّلِ نداءٍ بصلاحيّةِ صاحبه الآن. وسياسةٌ تمنع الأدواتِ تمنع هذه القراءةَ أيضاً.
     *
     * @return array{stop: ?string, history: list<array<string, mixed>>} رمزُ التوقّف، أو القراءاتُ كما تُسجَّل في الحوار
     */
    public function read(User $u, AskContext $ctx, bool $tools, ?\Closure $progress = null): array
    {
        if ($this->about === null) return ['stop' => null, 'history' => []];
        if (! $tools) return ['stop' => AskFailures::POLICY_DENIED, 'history' => []];
        $read = $this->about->read($u, $ctx);
        if ($read === null) return ['stop' => AskFailures::SUBJECT_GONE, 'history' => []];
        if ($progress) $progress(['stage' => 'read', 'tool' => $read['tool'], 'rows' => 1, 'label' => (string) (hub_mod($this->about->module)['label'] ?? '')]);

        return ['stop' => null, 'history' => [$read]];
    }
}
