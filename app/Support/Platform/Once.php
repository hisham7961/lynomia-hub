<?php

namespace App\Support\Platform;

/** **ما سُئل عنه في دفعةٍ لا يُسأل عنه فيها ثانية.** في يد من يقرأ الدفعةَ وتنتهي بها: لا جوابَ يبقى بعد أن تغيّر حقٌّ أو إيقاف */
final class Once
{
    /** @param array<string, mixed> $known ما قُرئ للدفعة كلِّها قبل أن يُسأل عن واحدٍ منها */
    public function __construct(private array $known = [])
    {
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public function of(string $what, \Closure $read): mixed
    {
        if (! array_key_exists($what, $this->known)) $this->known[$what] = $read();

        return $this->known[$what];
    }
}
