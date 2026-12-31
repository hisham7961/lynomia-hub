<?php

namespace Tests\Feature\Strategy;

use App\Models\User;
use App\Support\Mobile\MobileOpenApi;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** ما يصل إلى الهاتف هو ما تعلنه المواصفة: لا مفتاحَ زائد، ولا ناقص، ولا `null` لم يُعلن، ولا قيمةَ خارج قائمتها */
trait DeclaredShape
{
    use InteractsWithMobileAuth;

    /** @var array<string, mixed> */
    private array $spec = [];

    /** @var array<string, string> رمزُ كلِّ حسابٍ في يومه: الدخولُ محدودٌ بعشرٍ في الدقيقة */
    private array $tokens = [];

    private function phone(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->bearer($this->tokens[$u->id . now()] ??= $this->mobileLogin($u)['access_token']));
    }

    /** حسابُ عميلٍ في البوابة: لا يعرف أن هذه الأقسامَ موجودة */
    private function clientAccount(): User
    {
        $u = $this->reader([(string) $this->co->id], array_fill_keys(array_keys((array) config('hub.modules')), ['v' => 1, 'a' => 1, 'e' => 1]), ['flags' => ['approve' => 1]]);
        $u->update(['account_type' => 'client']);

        return $u;
    }

    /** يُسحب من دوره ما كان به يكتب @param array<string, mixed> $role */
    private function without(User $u, array $role): static
    {
        $u->role->update($role);

        return $this->phone($u->fresh());
    }

    /** ردٌّ ناجحٌ بشكله المعلن. يعيد `data` @return array<string, mixed> */
    private function declared(TestResponse $res, string $route, string $verb = 'get', int $status = 200): array
    {
        $res->assertStatus($status);
        $this->spec = $this->spec ?: MobileOpenApi::spec();
        $path = '/' . ltrim((string) Route::getRoutes()->getByName($route)?->uri(), '/');
        $schema = $this->spec['paths'][$path][$verb]['responses'][(string) $status]['content']['application/json']['schema'] ?? null;
        $this->assertNotNull($schema, "{$route} بلا مخططٍ لـ{$status}");
        $this->assertSame([], $this->wrong($schema, $res->json(), ''), $route);

        return $res->json('data');
    }

    /** @param array<string, mixed> $schema @return list<string> */
    private function wrong(array $schema, mixed $v, string $at): array
    {
        $none = $schema['nullable'] ?? false;
        $schema = $this->flat($schema);
        if ($v === null) return $none || ($schema['nullable'] ?? false) ? [] : ["{$at}: null ولم يُعلن"];
        if (isset($schema['enum']) && ! in_array($v, $schema['enum'], true)) return ["{$at}: " . json_encode($v, JSON_UNESCAPED_UNICODE) . ' ليست من قائمتها'];
        $out = [];
        switch ($schema['type'] ?? '') {
            case 'object':
                if (! is_array($v)) return ["{$at}: ليس كائناً"];
                foreach (array_diff(array_keys($v), array_keys($schema['properties'] ?? [])) as $k) $out[] = "{$at}.{$k}: لم يُعلن";
                foreach ($schema['properties'] ?? [] as $k => $s) $out = [...$out, ...(array_key_exists($k, $v) ? $this->wrong($s, $v[$k], "{$at}.{$k}") : ["{$at}.{$k}: أُعلن ولم يصل"])];

                return $out;
            case 'array':
                if (! is_array($v) || ! array_is_list($v)) return ["{$at}: ليس قائمة"];
                foreach ($v as $n => $x) $out = [...$out, ...$this->wrong($schema['items'], $x, "{$at}[{$n}]")];

                return $out;
            default:
                return ['string' => is_string($v), 'integer' => is_int($v), 'boolean' => is_bool($v)][$schema['type'] ?? ''] ?? false ? [] : ["{$at}: " . gettype($v) . ' لا ' . ($schema['type'] ?? '?')];
        }
    }

    /** المرجعُ وما ضُمّ في `allOf` شكلٌ واحد @param array<string, mixed> $s @return array<string, mixed> */
    private function flat(array $s): array
    {
        if (isset($s['$ref'])) return $this->flat($this->spec['components']['schemas'][basename($s['$ref'])]);
        if (! isset($s['allOf'])) return $s;
        $out = ['type' => 'object', 'properties' => []];
        foreach ($s['allOf'] as $one) $out['properties'] += $this->flat($one)['properties'];

        return $out;
    }
}
