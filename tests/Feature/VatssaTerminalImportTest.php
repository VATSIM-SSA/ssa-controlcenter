<?php

namespace Tests\Feature;

use App\Models\Training;
use App\Models\User;
use App\Models\VatssaTerminalQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

// VATSSA: vatssa:terminal-import, the old sheets into the Terminal log (16 Dec 2026).
class VatssaTerminalImportTest extends TestCase
{
    use RefreshDatabase;

    private function file(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tl') . '.json';
        file_put_contents($path, json_encode(['entries' => $entries]));

        return $path;
    }

    private function entries(): array
    {
        return [
            ['key' => 'QL:2', 'cid' => 1123672, 'member_name' => 'Bahaeddine El-Zarif', 'reason' => 'rating_update', 'opened_at' => '2022-11-15', 'opened_by' => 810471,
                'actions' => [['type' => 'comment', 'comment_code' => 'SSA-VT-002'], ['type' => 'rating_change', 'from_value' => 'I1', 'to_value' => 'C1', 'fast_track' => false, 'requested_by' => 810471]]],
            ['key' => 'TI:3', 'cid' => 1746386, 'reason' => 'transfer_in', 'opened_at' => '2024-06-30', 'opened_by' => 810471, 'decision' => 'approved',
                'previous_region' => 'AMAS', 'previous_division' => 'USA', 'check_disciplinary' => 'none', 'check_email' => 'yes',
                'actions' => [['type' => 'division_change', 'from_value' => 'USA', 'to_value' => 'SSA']]],
            ['key' => 'TI:55', 'cid' => 1629226, 'reason' => 'transfer_in', 'opened_at' => '2025-01-10', 'opened_by' => 1574467, 'decision' => 'denied',
                'deny_reason' => 'other', 'deny_other' => 'Not recorded in the old sheets.', 'actions' => [['type' => 'comment', 'comment_code' => 'SSA-VT-099']]],
        ];
    }

    #[Test]
    public function a_dry_run_changes_nothing_and_a_real_run_imports_once(): void
    {
        $file = $this->file($this->entries());

        $this->artisan('vatssa:terminal-import', ['file' => $file, '--dry-run' => true])->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->artisan('vatssa:terminal-import', ['file' => $file])->expectsOutputToContain('3 entries imported, 0 already there')->assertSuccessful();
        $this->artisan('vatssa:terminal-import', ['file' => $file])->expectsOutputToContain('0 entries imported, 3 already there')->assertSuccessful();
        $this->assertSame(3, VatssaTerminalQuery::count());

        $rating = VatssaTerminalQuery::where('import_key', 'QL:2')->with('actions')->sole();
        $this->assertSame(['import', 810471, '2022-11-15'], [$rating->source, (int) $rating->opened_by, $rating->opened_at->toDateString()]);
        $this->assertSame(['I1', 'C1'], [$rating->actions->firstWhere('type', 'rating_change')->from_value, $rating->actions->firstWhere('type', 'rating_change')->to_value]);
        $this->assertSame('SSA-VT-002', $rating->actions->firstWhere('type', 'comment')->comment_code);

        // A code CC does not have is kept as text.
        $comment = VatssaTerminalQuery::where('import_key', 'TI:55')->sole()->actions()->sole();
        $this->assertSame([null, 'SSA-VT-099'], [$comment->comment_code, $comment->comment_text]);
        $this->assertSame('AMAS', VatssaTerminalQuery::where('import_key', 'TI:3')->sole()->previous_region);
    }

    #[Test]
    public function a_bad_entry_stops_the_whole_import(): void
    {
        $entries = $this->entries();
        $entries[] = ['key' => 'QL:9', 'cid' => 1500000, 'reason' => 'nonsense', 'opened_at' => '2024-01-01', 'opened_by' => 810471];
        $this->artisan('vatssa:terminal-import', ['file' => $this->file($entries)])->expectsOutputToContain('unknown reason')->assertFailed();
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->artisan('vatssa:terminal-import', ['file' => $this->file([['key' => 'QL:9', 'cid' => 1500000, 'reason' => 'staff_check', 'opened_at' => '2024-01-01']])])
            ->expectsOutputToContain('opened_by is missing')->assertFailed();
        $this->artisan('vatssa:terminal-import', ['file' => 'missing.json'])->assertFailed();
    }

    #[Test]
    public function a_date_from_cc_uses_the_nearest_passed_exam(): void
    {
        $member = User::factory()->create(['id' => 1881530]);
        $training = Training::factory()->create(['user_id' => $member->id]);
        foreach ([['2026-11-07', 'PASSED'], ['2026-10-30', 'FAILED'], ['2025-01-01', 'PASSED']] as [$date, $result]) {
            DB::table('training_examinations')->insert(['training_id' => $training->id, 'result' => $result, 'examination_date' => $date, 'created_at' => now(), 'updated_at' => now()]);
        }
        $entries = [
            ['key' => 'QL:276', 'cid' => 1881530, 'reason' => 'rating_update', 'opened_at' => '2026-10-19', 'opened_by' => 1768227, 'date_from_cc' => ['rating' => 'S2'],
                'actions' => [['type' => 'rating_change', 'from_value' => 'S1', 'to_value' => 'S2', 'fast_track' => false]]],
            ['key' => 'QL:277', 'cid' => 1895178, 'reason' => 'rating_update', 'opened_at' => '2026-10-21', 'opened_by' => 1768227, 'date_from_cc' => ['rating' => 'S2'],
                'actions' => [['type' => 'rating_change', 'from_value' => 'S1', 'to_value' => 'S2', 'fast_track' => false]]],
        ];
        $this->artisan('vatssa:terminal-import', ['file' => $this->file($entries)])
            ->expectsOutputToContain('2026-11-07 (exam in CC)')
            ->expectsOutputToContain('2026-10-21 (no passed exam in CC; sheet date kept)')
            ->assertSuccessful();
        $this->assertSame('2026-11-07', VatssaTerminalQuery::where('import_key', 'QL:276')->sole()->opened_at->toDateString());
        $this->assertSame('2026-10-21', VatssaTerminalQuery::where('import_key', 'QL:277')->sole()->opened_at->toDateString());
    }
}
