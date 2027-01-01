<?php

namespace Tests\Feature\Review30;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Takes;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** الجولةُ الخامسة: ما يُسترجع معاً يُسمّى قبل أن يذهب */
class WhatGoesTogetherIsNamedTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    /** انقطع الاسترجاعُ بعد الملفّ الأوّل: من يعود إلى الصفحة يُقال له «استرجع الملف» وحدَه، ويذهب معه second.csv وما فيه ولم يُسمَّ له */
    #[Test]
    public function a_broken_off_take_back_still_names_the_files_that_will_go_with_it(): void
    {
        $this->openTheFiles();
        $this->travelTo('2026-04-02 09:00:00');
        $source = $this->fileSource($this->ours);
        $plain = "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n";
        $whole = $this->in($source, 'whole.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n");
        $first = $this->in($source, 'first.csv', $plain);
        $second = $this->in($source, 'second.csv', "{$plain}2026-03-05,Rent,-1.000\n");
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole));

        $this->breaksOffAtItsSecond();
        $this->undoFile($whole->refresh(), null, [(int) $first->id, (int) $second->id]);
        self::assertSame([ConnectImport::STOPPED, ConnectImport::UNDONE, ConnectImport::TAKEN], [$whole->refresh()->state, $first->refresh()->state, $second->refresh()->state]);
        $page = $this->actingAs($this->owner)->get(route('sources.files.show', $whole->id))->assertOk();

        // ما يذهب بضغطةٍ من هذه الصفحة
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($whole->refresh())->state);
        if ($second->refresh()->state === ConnectImport::UNDONE) $page->assertSee('second.csv');
    }

    private function in(ConnectSource $source, string $name, string $said): ConnectImport
    {
        $import = $this->bring($source, $name, $said);
        if (array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) !== []) $import = $this->readAsProposed($import, ['amounts' => 'point']);
        $this->travel(1)->minutes();

        return $this->takeFile($import);
    }

    private function breaksOffAtItsSecond(): void
    {
        $this->app->instance(TakesFactsIn::class, new class(app(TakesFactsIn::class)) implements TakesFactsIn
        {
            private int $at = 0;

            public function __construct(private readonly TakesFactsIn $real) {}

            public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken
            {
                return $this->real->take($source, $dataset, $rows, $how);
            }

            public function missing(SourceScope $source, string $dataset, Span $whole, array $there, Taking $how, ?CarbonImmutable $began = null): Taken
            {
                return $this->real->missing($source, $dataset, $whole, $there, $how, $began);
            }

            public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken
            {
                return ++$this->at === 2 ? new Taken(0) : $this->real->bringBack($source, $dataset, $states, $how);
            }
        });
        $this->app->forgetInstance(Takes::class);
        $this->app->forgetInstance(Imports::class);
    }
}
