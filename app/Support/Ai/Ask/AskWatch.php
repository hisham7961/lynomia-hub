<?php

namespace App\Support\Ai\Ask;

use App\Models\User;
use App\Support\Access\CompanyGrants;

/**
 * **ما يوقف سؤالاً في وسطه** (C-016 وC-017): مهلتُه الكلّيّة، وتغيُّرُ حقِّ صاحبه.
 *
 * يُسأل قبل كلِّ دورةٍ وبعدها. والحقُّ يُقرأ من القاعدة لا من هويّة الطلب المحمّلة: دورٌ عُدّل أو حسابٌ أُوقف
 * والنموذجُ يفكّر لا يظهر فيها. ومعه ما قُرئ سجلّاً سجلّاً: مهمّةٌ أُسندت إلى غيره لا تظهر في دوره ولا في شركاته. وما قُرئ قبل التغيير لا يُجاب منه: يقف السؤالُ كلُّه ولا يُصفّى بعضُه.
 */
final class AskWatch
{
    /** أقلُّ ما تبدأ به دورة. ومن سبقته دوراتٌ أبطأُ فمتوسّطُها */
    public const LEAST = 5.0;

    private const RIGHTS = ['role_id', 'status', 'account_type', 'companies', 'clients', 'expires_at'];

    private readonly float $began;

    /** متى تنتهي المهلة، ثوانيَ — يحملها سياقُ الحوكمة إلى النداء نفسِه (`GovernedCompletion`) */
    public readonly float $until;

    private readonly ?string $rights;

    private int $rounds = 0;

    /** @var list<array<string, mixed>> ما قُرئ حتى الآن، بما يكفي لإعادة فحصه */
    private array $read = [];

    private int $known = 0;

    public function __construct(private readonly User $user, int $seconds)
    {
        $this->began = self::now();
        $this->until = $this->began + $seconds;
        $this->rights = $this->rights();
    }

    public static function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }

    /** أتكفي بقيّةُ المهلة لدورةٍ أخرى؟ تُسأل قبلها، فتُعدّ */
    public function hasTime(): bool
    {
        $now = self::now();
        $need = max(self::LEAST, $this->rounds === 0 ? 0.0 : ($now - $this->began) / $this->rounds);
        $this->rounds++;

        return $this->until - $now >= $need;
    }

    /** ما زاد في السياق بعد آخرِ مرّة. ويُسجَّل فورَ قراءته: حقولُه حقولُ لحظتها @param list<array<string, mixed>> $sources `AskContext::sources()` */
    public function read(array $sources): void
    {
        $new = array_slice($sources, $this->known);
        $this->known = count($sources);
        if ($new !== [] && $this->user->exists) array_push($this->read, ...AskMemory::sourcesOf($this->user, $new));
    }

    /** أهو صاحبُ الحقِّ نفسِه الذي بدأ السؤال، وكلُّ ما قُرئ ما زال يفتح له؟ */
    public function sameReader(): bool
    {
        if ($this->rights() !== $this->rights) return false;
        if ($this->read === [] || ($u = User::query()->with('role')->find($this->user->getKey())) === null) return true;

        return AskMemory::stillReads($u, $this->read);
    }

    /** ما يحدّد ما يقرؤه، من القاعدة الآن. وهويّةٌ في الذاكرة لا صفَّ لها فلا يُقارن لها شيء */
    private function rights(): ?string
    {
        if (! $this->user->exists) return null;
        CompanyGrants::forget();
        $u = User::query()->with('role')->find($this->user->getKey());
        if ($u === null) return 'gone';
        $role = array_diff_key($u->role?->getAttributes() ?? [], ['name' => 1, 'created_at' => 1, 'updated_at' => 1]);

        return hash('sha256', serialize([array_intersect_key($u->getAttributes(), array_flip(self::RIGHTS)), $role, hub_company_ids($u)]));
    }
}
