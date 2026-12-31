<?php

namespace Tests\Feature\Law;

use App\Models\Attachment;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Comment;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** من قُيِّد بمشاريع أو عملاء لا يبلغ محضراً ولا قضيةً ولا مراسلةً من باب التكامل ولا التصدير ولا النموذج ولا المرفقات ولا الإشارة إليه. ويبلغها زميلُه بالصلاحية نفسِها */
class LimitedReachTest extends TestCase
{
    use LawFixture;

    private const SECRET = 'السرُّ المكتوب';

    private User $free;

    private User $shut;

    /** @var array<string, Model> */
    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->rows = ['acts' => $this->minutes(['title' => self::SECRET]), 'cases' => $this->lawsuit(['title' => self::SECRET]),
            'letters' => LegalLetter::query()->create(['title' => self::SECRET, 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'وزارة التجارة', 'handed_on' => '2027-03-01', 'ref_no' => '9'])];
    }

    /** @return iterable<string, array{0: string}> */
    public static function limits(): iterable
    {
        yield 'بمشاريعه' => ['projects'];
        yield 'بعملاء في حسابه' => ['clients'];
        yield 'بعضويّة عميل' => ['member'];
    }

    private function people(string $by): void
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'export' => 1, 'attach' => 1];
        $role = fn (string $scope) => ['scope' => $scope, 'matrix' => ['acts' => $all, 'cases' => $all, 'letters' => $all, 'files' => ['v' => 1]], 'flags' => ['exp' => 1, AskPolicy::FLAG => 1]];
        $this->free = $this->person(self::WRITE, null, $role('all'));
        $u = $this->person(self::WRITE, null, $role($by === 'projects' ? 'proj' : 'all'));
        $client = Client::create(['name' => 'عميل', 'company_id' => $this->co->id]);
        if ($by === 'clients') $u->update(['clients' => [$client->id]]);
        if ($by === 'member') ClientMembership::create(['user_id' => $u->id, 'client_id' => $client->id, 'status' => 'active']);
        $this->shut = User::findOrFail($u->id);
    }

    #[DataProvider('limits')]
    public function test_an_integration_key_reads_and_writes_none_of_it(string $by): void
    {
        $this->people($by);
        foreach ($this->rows as $m => $row) {
            $at = "/api/v1/{$m}/{$row->id}";
            app('auth')->forgetGuards();
            $this->withHeader('Authorization', 'Bearer ' . $this->apiToken($this->free))->getJson($at)->assertOk();
            app('auth')->forgetGuards();
            $key = $this->withHeader('Authorization', 'Bearer ' . $this->apiToken($this->shut));
            foreach ([$key->getJson("/api/v1/{$m}"), $key->getJson($at), $key->patchJson($at, ['title' => 'غيرُه']), $key->deleteJson($at), $key->postJson("/api/v1/{$m}", ['title' => 'جديد'])] as $r) {
                $this->assertContains($r->status(), [403, 404], $m);
                $this->assertStringNotContainsString(self::SECRET, $this->words($r));
            }
            $this->flushHeaders();
            $this->assertSame([self::SECRET, null], [$row->fresh()->title, $row->fresh()->deleted_at]);
        }
    }

    #[DataProvider('limits')]
    public function test_no_export_carries_it(string $by): void
    {
        $this->people($by);
        foreach ($this->rows as $m => $row) {
            foreach ([$this->free, $this->shut] as $u) {
                $this->actingAs($u);
                foreach ([$this->get(route('m.export', $m)), $this->post(route('m.bulk', $m), ['do' => 'export', 'ids' => [$row->id]])] as $r) {
                    if ($u === $this->free) $this->assertStringContainsString(self::SECRET, $r->assertOk()->streamedContent(), $m);
                    else $this->assertContains($r->status(), [403, 404], $m);
                }
            }
        }
    }

    #[DataProvider('limits')]
    public function test_a_model_and_the_index_tell_nothing_of_it(string $by): void
    {
        $this->people($by);
        foreach ($this->rows as $m => $row) {
            $id = (string) $row->id;
            $told = fn (User $u) => json_encode([AskTools::run('hub_list', ['module' => $m], $u), AskTools::run('hub_search', ['q' => self::SECRET], $u), AskTools::run('hub_record', ['module' => $m, 'id' => $id], $u), AskTools::titles($u, $m, [$id])], JSON_UNESCAPED_UNICODE);
            // والفهرسُ يسأل هذين عن كلِّ مقطع قبل أن يعيده (`Brain::search`)
            $gates = fn (User $u) => [isset(AskTools::catalog($u)[$m]), AskTools::visibleIds($u, $m, [$id])];
            $this->actingAs($this->shut);
            $this->assertStringNotContainsString(self::SECRET, (string) $told($this->shut), $m);
            $this->assertSame([false, []], $gates($this->shut), $m);
            // والخاصُّ لا يُقال لنموذجٍ أيّاً كان سائلُه
            if ($m === 'acts') continue;
            $this->actingAs($this->free);
            $this->assertStringContainsString(self::SECRET, (string) $told($this->free), $m);
            $this->assertSame([true, [$id]], $gates($this->free), $m);
        }
    }

    #[DataProvider('limits')]
    public function test_its_attachments_are_neither_opened_nor_added(string $by): void
    {
        $this->people($by);
        foreach ($this->rows as $m => $row) {
            $a = $this->paper($m, (string) $row->id);
            $this->actingAs($this->free)->get(route('att.dl', $a->id))->assertOk();
            $n = Attachment::count();
            $this->actingAs($this->shut);
            foreach ([$this->get(route('att.dl', $a->id)), $this->get(route('att.view', $a->id)), $this->get(route('att.zip', [$m, $row->id])), $this->delete(route('att.destroy', $a->id)),
                $this->post(route('att.store'), ['module' => $m, 'record_id' => $row->id, 'files' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('a.txt', 'نصّ')]])] as $i => $r) $this->assertContains($r->status(), [403, 404], "{$m} {$i}");
            app('auth')->forgetGuards();
            $r = $this->phone($this->shut)->getJson('/api/mobile/v1/attachments?module=' . $m . '&record_id=' . $row->id);
            $this->assertContains($r->status(), [403, 404], $m);
            $this->flushHeaders();
            app('auth')->forgetGuards();
            $this->assertSame($n, Attachment::count());
        }
    }

    #[DataProvider('limits')]
    public function test_who_does_not_reach_it_is_not_mentioned_on_it(string $by): void
    {
        $this->people($by);
        foreach ($this->rows as $m => $row) {
            $this->actingAs($this->owner)->post(route('comments.store'), ['module' => $m, 'record_id' => $row->id, 'body' => self::SECRET, 'mention' => [$this->shut->id, $this->free->id]])->assertSessionHasNoErrors();
            $c = Comment::where('module', $m)->sole();
            $this->assertSame([(string) $this->free->id], array_map('strval', (array) $c->mentions), $m);
            $this->assertDatabaseMissing('notifications_hub', ['user_id' => $this->shut->id, 'record_id' => $row->id]);
            $this->assertContains($this->actingAs($this->shut)->post(route('comments.store'), ['module' => $m, 'record_id' => $row->id, 'body' => 'نصّ'])->status(), [403, 404]);
            app('auth')->forgetGuards();
            $r = $this->phone($this->shut)->getJson('/api/mobile/v1/comments?module=' . $m . '&record_id=' . $row->id);
            $this->assertContains($r->status(), [403, 404], $m);
            $this->flushHeaders();
            app('auth')->forgetGuards();
        }
    }
}
