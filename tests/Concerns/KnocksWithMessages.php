<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Hooks\MessageWork;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Life\ShownOnce;
use App\Support\Connect\Manifest\Manifest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Testing\TestResponse;

/**
 * مزوّدٌ مخترعٌ يطرق أبوابَ مصادرَ تُقرأ: بتوقيعٍ صحيح، أو بأيِّ خطإٍ يريده الاختبار.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/KnocksWithMessages.php
 */
trait KnocksWithMessages
{
    use ConnectWorld;
    use PlaysAProvider;
    use PlaysReadings;

    private function openTheDoors(): void
    {
        $this->openTheReadings();
        $this->openTheWire([base_path('tests/Fixtures/connect/_messages')]);
    }

    /** @return array{0: ConnectSource, 1: ShownOnce, 2: string} مصدرٌ يُقرأ، وعنوانُ رسائله، وسرُّه */
    private function doorOf(Company $company, string $shape = 'shape_shop', string $key = 'store-1'): array
    {
        [$source] = $this->readFrom($company, $shape, key: $key);
        $made = app(HookDesk::class)->make($source, $this->owner);
        $secret = $made->secret;

        if ($secret === null) {
            $secret = 'invented-secret-of-the-till-'.$source->id;
            app(HookDesk::class)->changeSecret($made->hook, $secret, false, 1, $this->owner);
        }

        return [$source, $made, $secret];
    }

    /** @param  array<string, string>  $headers  مكانَ ما تحمله رسالةٌ صحيحة */
    private function knock(ShownOnce|string $door, string $secret, string $body, array $headers = []): TestResponse
    {
        $headers += ['X-Shop-Signature' => base64_encode(hash_hmac('sha256', $body, $secret, true)), 'X-Shop-Message' => 'm-1', 'X-Shop-Topic' => 'orders/updated', 'Content-Type' => 'application/json'];

        return $this->send($door, $body, array_filter($headers, static fn (string $one): bool => $one !== ''));
    }

    /**
     * رسالةٌ من الصندوق وفيها الطلبُ كلُّه.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $as
     */
    private function ring(ShownOnce|string $door, string $secret, array $order, string $id = 'e-1', ?int $at = null, array $as = []): TestResponse
    {
        $body = (string) json_encode($as + ['id' => $id, 'type' => 'order.changed', 'store' => 'store-1', 'data' => ['order' => $order]], JSON_THROW_ON_ERROR);
        $at ??= now()->getTimestamp();

        return $this->send($door, $body, ['Till-Signature' => "t={$at},v1=".hash_hmac('sha256', "{$at}.{$body}", $secret), 'Content-Type' => 'application/json']);
    }

    /** @param  array<string, string>  $headers */
    private function send(ShownOnce|string $door, string $body, array $headers): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->call('POST', '/hook/'.($door instanceof ShownOnce ? basename((string) $door->address) : $door), [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function shape(string $key): Manifest
    {
        return Manifest::of(require base_path('tests/Fixtures/connect/'.($key === 'shape_till' ? '_messages' : '_shape')."/{$key}.php"));
    }

    /** يُعمل بكلِّ ما حان من رسائل شركة */
    private function workOff(Company $company): int
    {
        return app(MessageWork::class)->work([(string) $company->id], 20);
    }

    /** @return Collection<int, ConnectDelivery> */
    private function messagesOf(Company $company): Collection
    {
        return ConnectDelivery::query()->where('company_id', $company->id)->orderBy('id')->get();
    }

    private function hookNow(ShownOnce $made): ConnectHook
    {
        return ConnectHook::query()->findOrFail($made->hook->id);
    }

    /** @return array<string, mixed> طلبٌ كما تكتبه المتاجرُ المخترعة */
    private static function told(string $id, string $changed, string $total = '10.500', string $state = 'open', string $placed = '2026-12-20T09:00:00Z'): array
    {
        return ['id' => $id, 'name' => '#'.$id, 'created_at' => $placed, 'updated_at' => $changed, 'state' => $state, 'paid' => 'paid', 'currency' => 'KWD', 'total' => $total, 'tax' => '0.500', 'test' => false,
            'goods' => ['food' => '4.000', 'other' => '6.000'], 'reduction' => '0.000', 'customer' => ['email' => 'nobody@customers.example'], 'ship_to' => ['country' => 'KW', 'city' => 'Hawalli'], 'refs' => [], 'lines' => []];
    }
}
