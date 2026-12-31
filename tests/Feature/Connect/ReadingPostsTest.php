<?php

namespace Tests\Feature\Connect;

use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\ShippedManifests;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * بعضُ المزوّدين يُسأل بـPOST ولا يتغيّر به شيء. كلُّ سؤالٍ كهذا يقول ذلك مع عنوان صفحة الوثائق، وينتهي مسارُه بكلمةٍ للقراءة
 * أو يقف باسمه في `ManifestCheck::READING_POSTS`.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Architecture/ReadingPostsTest.php
 */
class ReadingPostsTest extends TestCase
{
    #[Test]
    public function every_question_by_post_is_proven_to_read(): void
    {
        $named = [];

        foreach ([...(new ShippedManifests(resource_path('connect')))->all(), ...(new ShippedManifests(base_path('tests/Fixtures/connect/_shape')))->all()] as $told) {
            $manifest = Manifest::of($told);

            foreach ($manifest->asks as $of => $asked) {
                self::assertContains($asked->method, ['GET', 'POST'], "{$manifest->key} {$of}");

                if ($asked->method === 'POST') {
                    self::assertMatchesRegularExpression('~https://[a-z0-9.-]+/~', self::reasonOf($told, (string) $of), "{$manifest->key} {$of}");
                    $named[] = "{$manifest->key} {$asked->path}";
                }

                if ($asked->isGraph()) {
                    self::assertTrue(ManifestCheck::onlyReads((string) $asked->body['query']), "{$manifest->key} {$of}");
                }
            }
        }

        foreach (ManifestCheck::EXCHANGES as $provider => $paths) {
            foreach ($paths as $path => $why) {
                self::assertSame($path, (require resource_path("connect/{$provider}.php"))['auth']['ask']['path']);
                self::assertMatchesRegularExpression('~https://[a-z0-9.-]+/~', $why, $path);
            }
        }

        self::assertNotSame([], $named, 'the invented ones ask by POST too');

        foreach (ManifestCheck::READING_POSTS as $provider => $paths) {
            foreach ($paths as $path => $why) {
                self::assertContains("{$provider} {$path}", $named);
                self::assertGreaterThan(30, mb_strlen($why), $path);
            }
        }
    }

    private static function reasonOf(array $told, string $of): string
    {
        [$dataset, $part] = explode('.', $of, 2) + [1 => null];
        $set = $told['datasets'][$dataset] ?? null;
        $ask = match (true) {
            $of === 'probe' => $told['probe'],
            $of === 'granted' => $told['auth']['granted'],
            $of === 'source' => $told['sources']['one']['ask'],
            $of === 'sources' => $told['sources']['list']['ask'],
            $part === null => $set['ask'],
            $part === 'one' => $set['one'],
            default => $set['then'][$part] ?? $set['beside'][$part] ?? $set['parts'][$part] ?? $set['report']['asks'][$part] ?? $set['made'][$part],
        };

        return (string) ($ask['reading'] ?? $ask['ask']['reading'] ?? '');
    }
}
