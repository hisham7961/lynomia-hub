<?php

namespace App\Support\Connect\Reading;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\NamesAPerson;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Place;
use JsonException;

/**
 * يصنع صفَّ رسالةٍ تحمله كلَّه، بكلمات البيان نفسِها التي يُصنع بها ما سُئل عنه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/RowOfAMessage.php
 */
final readonly class RowOfAMessage
{
    public function __construct(private Manifests $manifests, private NamesAPerson $persons) {}

    /** @param  string  $at  أين يقف الصفُّ في الرسالة، و'' للرسالة نفسِها */
    public function of(ConnectSource $source, ConnectAccount $account, string $dataset, string $at, string $body): Page
    {
        try {
            $whole = Exact::json($body);
        } catch (JsonException) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'another_shape');
        }

        if (! is_array($whole)) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'another_shape');
        }

        $raw = $at === '' ? $whole : Place::read($at)->in($whole, [], $whole)[1];
        $reads = $this->manifests->of($account)->dataset($dataset);
        $rows = new Rows($reads, $this->persons, (string) $source->company_id, $source->currency, $source->zone, $source->source_key);

        if (! $rows->isWanted($raw, [], $raw)) {
            return new Page([], [], null, true);
        }

        $read = $rows->of([[$raw, []]], $raw);

        return new Page($read['rows'], $read['refused'], null, true, null, $rows->unknownWords(), $rows->missing());
    }
}
