<?php

namespace App\Support\Security;

use Illuminate\Http\Client\Response;

/**
 * متنُ جوابٍ يؤخذ إلى سقفٍ ولا بايتَ بعده.
 *
 * يُعطى لعميل HTTP مكاناً يكتب إليه. وما إن يصل أكثرُ من المسموح لا يأخذ شيئاً، فيغلق العميلُ الاتصال. ويُعدّ ما يُحفظ
 * لا ما يصل: جوابٌ صغيرٌ مضغوطٌ يُفكّ إلى كبيرٍ يقف عند الموضع نفسِه.
 *
 * وهو مجرىً لا خيارُ `stream` في العميل: ذاك يبدّل العميلَ بمجاري PHP، ولا تعرف العنوانَ الذي ثُبّت عليه الطلب. واحدٌ
 * لكلِّ طلب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/CappedBody.php
 */
final class CappedBody
{
    private const SCHEME = 'hub-capped-body';

    private bool $overflowed = false;

    private int $taken = 0;

    public function __construct(public readonly int $ceiling) {}

    /**
     * لـ`Http::withOptions()`
     *
     * @return array{sink: resource}
     */
    public function options(): array
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, CappedBodyStream::class);
        }

        $context = stream_context_create([self::SCHEME => ['takes' => $this->takes(...)]]);
        $sink = fopen(self::SCHEME.'://answer', 'w+b', false, $context);
        assert(is_resource($sink));

        return ['sink' => $sink];
    }

    /** هل قُطع الجواب. والعميلُ لا يقوله إلا كتابةً فشلت. */
    public function overflowed(): bool
    {
        return $this->overflowed;
    }

    /** المتنُ كلُّه، أو null حيث هو أكبرُ من السقف. */
    public function of(Response $response): ?string
    {
        $stream = $response->toPsrResponse()->getBody();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';

        while (! $this->overflowed && ! $stream->eof() && strlen($body) <= $this->ceiling) {
            $body .= $stream->read(65_536);
        }

        return $this->overflowed || strlen($body) > $this->ceiling ? null : $body;
    }

    private function takes(int $bytes): bool
    {
        $this->taken += $bytes;
        $this->overflowed = $this->overflowed || $this->taken > $this->ceiling;

        return ! $this->overflowed;
    }
}
