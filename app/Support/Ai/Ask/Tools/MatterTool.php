<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Platform\Redactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** **سجلٌّ عُرض على موظفٍ رقميٍّ ليقول فيه رأيَه (E-019 وE-013).** يقرؤه بحقِّ الشخص المسؤول، وما حُجب عنه لا يُقرأ ولا يُعدّ معلوماً */
abstract class MatterTool implements AskTool, AskOnlyDigital
{
    private const CHARS = 1200;

    abstract protected function module(): string;

    /** السجلُّ ممّا يراه في شركته، وnull = لا يراه أو لا يُقرأ */
    abstract protected function find(User $u, string $id): ?Model;

    /** @return array{rows:list<array<string, mixed>>, note:string, seen:array<string, mixed>} */
    abstract protected function read(User $u, Model $row): array;

    public function modules(): array
    {
        return [$this->module()];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (! self::digital($u)) return null;

        return ['description' => $this->about(), 'properties' => ['id' => ['type' => 'string', 'description' => 'معرّف السجل المعروض عليك']], 'required' => ['id']];
    }

    abstract protected function about(): string;

    public function check(array $args): ?string
    {
        return is_string($args['id'] ?? null) && Str::isUuid($args['id']) ? null : 'معرّفُ السجل المعروض مطلوب';
    }

    public function run(User $u, array $args): AskToolResult
    {
        $row = self::digital($u) && $this->check($args) === null ? $this->find($u, (string) $args['id']) : null;
        if ($row === null) return AskToolResult::unavailable('السجلُّ المعروض خارج ما يراه الشخص المسؤول');
        $r = $this->read($u, $row);

        return AskToolResult::ok($r['rows'], [], [$this->module() . ':' . $row->getKey()], $r['note'], false, $r['seen'] + ['id' => (string) $row->getKey()]);
    }

    protected static function digital(User $u): bool
    {
        return ! $u->exists && array_key_exists('digital_office', $u->getAttributes());
    }

    protected static function text(mixed $s): ?string
    {
        $s = trim(Redactor::text((string) $s));

        return $s === '' ? null : mb_substr($s, 0, self::CHARS);
    }
}
