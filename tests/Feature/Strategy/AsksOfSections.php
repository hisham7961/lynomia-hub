<?php

namespace Tests\Feature\Strategy;

use App\Models\AskTurn;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use Tests\Feature\AskHub\ScriptedGenerator;

/** «اسأل Hub» فوق تجهيز القسم. الصنفُ على `AskReadyCase`، والسائلُ يقرأ ولا يكتب */
trait AsksOfSections
{
    private bool $seeded = false;

    /** الأساسُ يبذره المساعدُ والقسم: مرةً واحدة */
    protected function seedCore(): void
    {
        if (! $this->seeded) parent::seedCore();
        $this->seeded = true;
    }

    /** @param list<string> $modules @param list<string>|null $companies @param array<string, mixed> $role */
    protected function asks(array $modules, ?array $companies = null, array $role = []): User
    {
        return $this->reader($companies ?? [$this->co->id], array_fill_keys($modules, ['v' => 1]), $role + ['flags' => [AskPolicy::FLAG => 1]]);
    }

    /** ما تعيده الأداة، وما تعيده كلَّه يصل النموذجَ بلا قصّ @param array<string, mixed> $args @return array<string, mixed> */
    protected function reads(string $tool, User $u, array $args = []): array
    {
        $r = AskTools::run($tool, $args, $u);
        $this->assertTrue($r['ok'], (string) $r['error']);
        foreach ($r['rows'] as $row) $this->assertLessThanOrEqual(AskContext::MAX_FIELDS_PER_ROW, count($row));
        $this->assertLessThanOrEqual(AskContext::MAX_NOTE_CHARS, mb_strlen((string) $r['note']));

        return $r;
    }

    protected function offers(string $tool, User $u): bool
    {
        return isset(AskToolRegistry::current()->offered($u, AskTools::catalog($u))[$tool]);
    }

    /** يسأل، فيقرأ النموذجُ الأداةَ ثم يقول هذا @param array<string, mixed> $args @return array<string, mixed> */
    protected function says(string $tool, User $u, string $answer, array $args = []): array
    {
        $end = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return AskPipeline::ask('ما الحال؟', $u, new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => $args], $end, $end]));
    }

    /** أيبقى الجوابُ المحفوظُ لصاحبه الآن؟ @param list<array<string, mixed>> $sources كما أعادتها `saved` */
    protected function kept(User $u, array $sources): bool
    {
        return AskMemory::answerVisible($u->fresh(), new AskTurn(['sources' => $sources]));
    }

    /** @param array<string, mixed> $result @return list<array<string, mixed>> المصادرُ كما تُحفظ في القاعدة */
    protected function saved(User $u, array $result): array
    {
        $this->assertTrue($result['ok'], (string) $result['message']);

        return json_decode((string) json_encode(AskMemory::sourcesOf($u, $result['sources'])), true);
    }

    /** يُحجب حقلٌ عن دوره بعد أن قُرئ له */
    protected function hides(User $u, string $module, string $field): void
    {
        $u->role->update(['field_rules' => [$module => [$field => 'hide']]]);
    }

    /** @param array<string, mixed> $r @return array<string, string> ما قيس: الاسمُ ⇒ القيمة */
    protected static function figures(array $r): array
    {
        return array_column($r['measured'], 'value', 'label');
    }

    /** @param array<string, mixed> $r */
    protected static function raw(array $r): string
    {
        return static::withoutOpaqueIds((string) json_encode([$r['rows'], $r['measured'], $r['note']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
