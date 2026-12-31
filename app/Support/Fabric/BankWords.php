<?php

namespace App\Support\Fabric;

use App\Models\User;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * **ما كتبه البنكُ بجانب الحركة**: مختومٌ في مكانه، ويُفتح هنا وحده لمن يرى رقمَ الحساب. لا يُسلَّم لنموذج.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Datasets/Read.php (`wordsOfTheBank`)
 */
final class BankWords
{
    /** @param list<int> $ids @return array<int, string> برقم الحقيقة، وفارغةٌ لمن لا حقَّ له */
    public static function of(string $dataset, array $ids, ?User $u): array
    {
        $fields = array_keys(array_filter(Datasets::get($dataset)->fields, static fn (Field $field): bool => $field->type === 'private'));
        if ($fields === [] || $ids === [] || ! FactScope::seesBankWords($u)) return [];

        $table = Datasets::get($dataset)->table();
        $words = [];
        foreach (array_chunk($ids, 1_000) as $some) {
            foreach (FactScope::query($dataset, $u)->whereIn("{$table}.id", $some)->whereNotNull("{$table}.{$fields[0]}")->pluck("{$table}.{$fields[0]}", "{$table}.id") as $id => $closed) {
                try {
                    $words[(int) $id] = Crypt::decryptString($closed);
                } catch (DecryptException) {
                    // خُتم بمفتاحٍ لم يعد عندنا: يُقال إنه غيرُ مقروءٍ بغيابه
                }
            }
        }

        return $words;
    }
}
