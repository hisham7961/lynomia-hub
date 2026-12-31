<?php

namespace Tests\Feature\Mobile;

use App\Support\Mobile\MobileOpenApi;
use Illuminate\Testing\TestResponse;

/**
 * الردُّ الفعليُّ على مواصفته: لا مفتاحَ يصل بلا وصف، ولا موصوفٌ يغيب، ولا نوعٌ غيرُ نوعه ولا قيمةٌ خارج قائمتها.
 * فالتطبيقُ يُبنى على المواصفة، وما سكتت عنه لا يعلم به أحد.
 */
trait MatchesMobileSpec
{
    /** @var array<string, mixed>|null */
    private ?array $mobileSpec = null;

    protected function assertMatchesSpec(string $route, TestResponse $r): TestResponse
    {
        $this->mobileSpec ??= MobileOpenApi::spec();
        $op = collect($this->mobileSpec['paths'])->flatMap(fn (array $verbs) => array_values($verbs))->firstWhere('x-route-name', $route);
        $this->assertNotNull($op, "المسارُ {$route} في المواصفة");
        $said = $op['responses'][(string) $r->getStatusCode()]['content']['application/json']['schema'] ?? null;
        $this->assertNotNull($said, "{$route}: الحالُ {$r->getStatusCode()} غيرُ موصوفة");
        $wrong = $this->unlike($said, json_decode((string) $r->getContent(), true), '');
        $this->assertSame([], $wrong, "{$route}:\n" . implode("\n", $wrong));

        return $r;
    }

    /** @param array<string, mixed> $schema @return list<string> */
    private function unlike(array $schema, mixed $v, string $at): array
    {
        $schema = $this->flat($schema);
        if ($v === null) return ($schema['nullable'] ?? false) ? [] : ["{$at}: null بلا وصف"];
        if (isset($schema['enum']) && ! in_array($v, $schema['enum'], true)) return ["{$at}: «" . json_encode($v, JSON_UNESCAPED_UNICODE) . '» خارج القائمة'];
        $ok = match ($schema['type'] ?? null) {
            'string' => is_string($v), 'integer' => is_int($v), 'number' => is_int($v) || is_float($v), 'boolean' => is_bool($v),
            'array' => is_array($v) && array_is_list($v), 'object' => is_array($v) && ($v === [] || ! array_is_list($v)), default => true,
        };
        if (! $ok) return ["{$at}: نوعُه " . gettype($v) . "، والمواصفةُ تقول {$schema['type']}"];
        $out = [];
        if (($schema['type'] ?? null) === 'array') {
            foreach ($v as $n => $x) $out = array_merge($out, $this->unlike($schema['items'] ?? [], $x, "{$at}[{$n}]"));
        } elseif (isset($schema['properties'])) {
            foreach ($v as $k => $x) {
                $out = array_merge($out, isset($schema['properties'][$k]) ? $this->unlike($schema['properties'][$k], $x, "{$at}.{$k}")
                    : (isset($schema['additionalProperties']) ? [] : ["{$at}.{$k}: يصل ولا تذكره المواصفة"]));
            }
            foreach (array_keys(array_diff_key($schema['properties'], $v)) as $k) $out[] = "{$at}.{$k}: تذكره المواصفةُ ولا يصل";
        } elseif (is_array($schema['additionalProperties'] ?? null)) {
            foreach ($v as $k => $x) $out = array_merge($out, $this->unlike($schema['additionalProperties'], $x, "{$at}.{$k}"));
        }

        return $out;
    }

    /** المرجعُ بما وراءه، و`allOf` شكلاً واحداً @param array<string, mixed> $s @return array<string, mixed> */
    private function flat(array $s): array
    {
        if (isset($s['$ref'])) return $this->flat($this->mobileSpec['components']['schemas'][basename($s['$ref'])]);
        if (! isset($s['allOf'])) return $s;
        $one = array_diff_key($s, ['allOf' => 1]) + ['type' => 'object', 'properties' => []];
        foreach ($s['allOf'] as $x) $one['properties'] += $this->flat($x)['properties'] ?? [];

        return $one;
    }
}
