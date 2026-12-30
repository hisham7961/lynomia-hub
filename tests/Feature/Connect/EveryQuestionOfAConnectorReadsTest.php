<?php

namespace Tests\Feature\Connect;

use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\ShippedManifests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * كلُّ موصلٍ يُمسك إلى القراءة بكلماته المكتوبة وبالحَكَم على أسئلته. وتُفحص الكلماتُ هنا بلا `ManifestCheck`، فلا تُخفي ثغرةٌ
 * فيه نفسَها.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/EveryQuestionOfAConnectorReadsTest.php
 */
class EveryQuestionOfAConnectorReadsTest extends TestCase
{
    public static function connectors(): array
    {
        $all = [];

        foreach (glob(dirname(__DIR__, 3).'/resources/connect/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            in_array($name, ShippedManifests::NO_CONNECTOR, true) || $all[$name] = [$file];
        }

        return $all;
    }

    #[Test]
    #[DataProvider('connectors')]
    public function what_it_says_is_a_get_or_a_post_whose_documentation_says_that_it_reads(string $file): void
    {
        $told = require $file;
        $questions = 0;
        $auth = $told['auth'] ?? [];
        unset($told['auth']);

        self::each($told, static function (array $one, string $at) use (&$questions): void {
            if (! isset($one['path']) || ! is_string($one['path']) || ! str_starts_with($one['path'], '/') && $one['path'] !== '*') {
                return;
            }

            $questions++;
            $method = $one['method'] ?? 'GET';
            self::assertContains($method, ['GET', 'POST'], $at);
            self::assertFalse(array_key_exists('_method', $one['query'] ?? []) || array_key_exists('X-HTTP-Method-Override', $one['headers'] ?? []), $at);

            if ($method === 'POST') {
                self::assertMatchesRegularExpression('~https://\S+~', (string) ($one['reading'] ?? ''), "{$at} is a post, and no page is named that says that it reads.");
                self::assertDoesNotMatchRegularExpression('/\bmutation\b/i', (string) json_encode($one['body'] ?? null), $at);
            }
        });

        self::assertGreaterThan(0, $questions);

        self::each($auth, static fn (array $one, string $at) => self::assertContains($one['method'] ?? 'POST', ['GET', 'POST'], 'auth '.$at));

        foreach ($told['hosts'] as $host) {
            self::assertDoesNotMatchRegularExpression('~^[\d.]+$|localhost|\.internal$|\.local$|[/@:]~', (string) preg_replace('/\{[a-z_:]+\}/', 'x', (string) $host));
        }
    }

    #[Test]
    #[DataProvider('connectors')]
    public function any_other_deed_at_the_same_address_is_none_of_its_questions(string $file): void
    {
        $manifest = Manifest::of(require $file);
        $settings = array_map(static fn (array $one): string => (string) ($one['example'] ?? $one['one_of'][0] ?? 'x'), $manifest->settings);
        self::assertSame([], ManifestCheck::problems(require $file));

        $hosts = array_values($manifest->hostsFor($settings));
        self::assertNotSame([], $hosts);
        self::assertSame([], array_intersect($hosts, ['elsewhere.example', '169.254.169.254', 'localhost', '']));

        foreach ($manifest->asks as $of => $asked) {
            $host = $hosts[0];

            foreach ([
                ['PUT', $host, $asked->path], ['PATCH', $host, $asked->path], ['DELETE', $host, $asked->path], [$asked->method === 'GET' ? 'POST' : 'GET', $host, $asked->path],
                [$asked->method, $host, rtrim($asked->path, '/').'/../refunds'], [$asked->method, $host, $asked->path.'?_method=DELETE'],
            ] as [$method, $where, $path]) {
                self::assertNotNull($asked->whyNot(new Call($of, $method, $where, $path, $asked->query, $asked->body), $settings), "{$of}: {$method} {$where}{$path}");
            }
        }
    }

    private static function each(array $told, \Closure $look, string $at = ''): void
    {
        $look($told, $at);

        foreach ($told as $key => $one) {
            is_array($one) && self::each($one, $look, ltrim("{$at}.{$key}", '.'));
        }
    }
}
