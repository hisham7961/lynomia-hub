<?php

namespace App\Support\Ai\Ask;

use App\Models\AskThread;
use App\Models\User;
use App\Support\Ai\Ask\Tools\ReadAttachment;
use Illuminate\Http\UploadedFile;

/**
 * **ما يفتح به السائلُ سؤالَه**: محادثتُه، والسجلُّ الذي أمامه، وملفٌّ يرفقه. بابٌ واحدٌ للويب والجوال، بالبثّ وبدونه.
 *
 * والمحادثةُ عن سجلٍّ أو ملفٍّ تبقى عنه: سؤالُ المتابعةِ يرسل المحادثةَ وحدَها، والخادمُ يعرف عمَّ هي. ومن فتح سجلّاً آخرَ بدأ
 * محادثةً عنه، وملفٌّ جديدٌ في المحادثةِ يحلّ محلَّ سابقه.
 */
final class AskOpening
{
    private ?AskFile $file = null;

    /** جُرّبت قراءةُ المرفق، فما منعها مكتوبٌ في الجواب. وقبلها يقف السؤالُ لسببٍ آخر */
    private bool $tried = false;

    /** @param  bool  $typed  كتبه صاحبُه، أو صاغه الخادمُ عن السجلِّ أو الملفّ */
    private function __construct(public readonly string $question, public readonly bool $typed, public readonly ?AskThread $thread, public readonly ?AskSubject $about,
        private readonly ?UploadedFile $upload) {}

    /**
     * @param  array<string, mixed>  $in  `q` و`thread` و`module` و`id` و`file` كما وصلت
     * @return ?self `null` ⇒ ٤٠٤: محادثةُ غيره، أو سجلٌّ ليس له أو لا وجودَ له
     */
    public static function of(User $u, array $in): ?self
    {
        $given = fn (string $k) => ($in[$k] ?? null) !== null && $in[$k] !== '';
        $thread = $opened = null;
        if ($given('thread') && ($thread = AskMemory::open($u, is_string($in['thread']) ? $in['thread'] : '-')) === null) return null;
        $about = AskSubject::ofThread($thread);
        $q = is_string($in['q'] ?? null) ? $in['q'] : '';
        if ($given('module') || $given('id')) {
            $opened = AskSubject::resolve($u, $in['module'] ?? null, $in['id'] ?? null);
            if ($opened === null) return null;
            if ($about === null || ! $opened->is($about)) $thread = null;
            $about = $opened;
        }
        $upload = ($in['file'] ?? null) instanceof UploadedFile ? $in['file'] : null;
        // أرفق ملفّاً أو فتح سجلّاً ولم يكتب سؤالاً: الخادمُ يصوغه
        $worded = trim($q) !== '' ? null : ($upload !== null ? AskFile::QUESTION : $opened?->question());

        return new self($worded ?? $q, $worded === null, $thread, $about, $upload);
    }

    /** @return array<string, mixed> شكلُ `AskPipeline::ask` */
    public function ask(User $u, ?\Closure $progress = null): array
    {
        try {
            return AskPipeline::ask($this->question, $u, null, AskMemory::earlierQuestions($this->current()), $progress, $this);
        } finally {
            ReadAttachment::open(null);
        }
    }

    /** يحفظ السؤالَ وجوابَه في محادثته ويعيدها. `null`: لا تُحفظ، أو محاها صاحبُها والجوابُ في الطريق */
    public function record(User $u, array $result): ?AskThread
    {
        // ملفٌّ لم يُفتح لا يُحفظ سؤالُه: متابعتُه كانت تُسأل بلا الملفّ ولا يُقال
        if ($this->upload !== null && ! $this->tried) return $this->current();

        return AskMemory::record($u, $this->current(), $this->question, $result, $this->about, $this->file);
    }

    /** ما بلغ سقفَ أدواره لا يُزاد عليه: محادثةٌ جديدةٌ عن السجلِّ والملفِّ نفسِهما */
    private function current(): ?AskThread
    {
        return $this->thread !== null && AskMemory::full($this->thread) ? null : $this->thread;
    }

    /** سؤالٌ وحدَه: لا سجلَّ أمامه ولا ملفَّ معه */
    public function bare(): bool
    {
        return $this->about === null && $this->upload === null && blank($this->thread?->file);
    }

    /** يقرأ الملفَّ المرفقَ قبل أن تُعرض الأدوات، ويعيد رمزَ ما منع قراءتَه. وسياسةٌ تمنع الأدواتِ لا يُقرأ معها (`read`) */
    public function openFile(bool $tools, ?\Closure $progress = null): ?string
    {
        if (! $tools) return null;
        $this->tried = true;
        if ($this->upload !== null && $progress) $progress(['stage' => 'file']);
        $file = $this->upload !== null ? AskFile::read($this->upload) : AskFile::ofThread($this->thread);
        if (is_string($file)) return $file;
        ReadAttachment::open($this->file = $file);

        return null;
    }

    /** بطاقةُ الملفِّ الذي قُرئ مع هذا السؤال @return array{name: string, size: string, pages: ?int, unread_pages: list<int>}|null */
    public function fileCard(): ?array
    {
        return $this->file?->card();
    }

    /** ما يُضاف قبل السؤالِ حين يُرسل */
    public function framed(string $asked): string
    {
        $asked = $this->about?->framed($asked) ?? $asked;

        return $this->file === null ? $asked : AskFile::framed($asked);
    }

    /**
     * ما فُتح عليه السؤالُ، يُقرأ قبل أوّلِ نداءٍ بصلاحيّةِ صاحبه الآن. وسياسةٌ تمنع الأدواتِ تمنع هذه القراءةَ أيضاً.
     *
     * @return array{stop: ?string, history: list<array<string, mixed>>} رمزُ التوقّف، أو القراءاتُ كما تُسجَّل في الحوار
     */
    public function read(User $u, AskContext $ctx, bool $tools, ?\Closure $progress = null): array
    {
        if ($this->bare()) return ['stop' => null, 'history' => []];
        if (! $tools) return ['stop' => AskFailures::POLICY_DENIED, 'history' => []];
        $history = [];
        if ($this->about !== null) {
            $read = $this->about->read($u, $ctx);
            if ($read === null) return ['stop' => AskFailures::SUBJECT_GONE, 'history' => []];
            $history[] = $read;
            if ($progress) $progress(['stage' => 'read', 'tool' => $read['tool'], 'rows' => 1, 'label' => (string) (hub_mod($this->about->module)['label'] ?? '')]);
        }
        if ($this->file !== null) {
            $history[] = $read = $this->file->into($ctx, $this->typed ? $this->question : null);
            if ($progress) $progress(['stage' => 'read', 'tool' => $read['tool'], 'rows' => $read['rows']]);
        }

        return ['stop' => null, 'history' => $history];
    }

    /** ما لم يدخل في الجوابِ من الملفّ @param list<array<string, mixed>> $readings `AskContext::readings()` */
    public function missed(array $readings): ?string
    {
        return $this->file?->missed($readings);
    }
}
