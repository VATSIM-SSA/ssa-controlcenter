<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VatssaRosterSnapshot;
use App\Services\VatssaDiscordState;
use App\Services\VatssaRosterChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * VATSSA: the division list is saved every night (22 Dec), but statistics compare it per half month,
 * with the latest snapshot as a "so far" period.
 */
class VatssaRosterPeriodsTest extends TestCase
{
    use RefreshDatabase;

    private function snap(string $at): VatssaRosterSnapshot
    {
        return VatssaRosterSnapshot::create(['taken_at' => Carbon::parse($at), 'member_count' => 10]);
    }

    #[Test]
    public function nightly_snapshots_compare_per_half_month(): void
    {
        $jan1 = $this->snap('2027-01-01 06:15');
        $jan3 = $this->snap('2027-01-03 06:15');
        $jan15 = $this->snap('2027-01-15 06:15');
        $jan16 = $this->snap('2027-01-16 06:15');
        $jan20 = $this->snap('2027-01-20 06:15');
        $changes = app(VatssaRosterChanges::class);

        $this->assertSame($jan1->id, $changes->previous($jan3)->id, 'Inside a half month: from its first snapshot.');
        $this->assertSame($jan1->id, $changes->previous($jan15)->id, 'The first of a half: from the first of the half before.');
        $this->assertSame($jan15->id, $changes->previous($jan20)->id);
        $this->assertNull($changes->previous($jan1));

        $ends = VatssaRosterChanges::periodEnds(VatssaRosterSnapshot::orderBy('taken_at')->get(), $jan20)->pluck('id')->all();
        $this->assertSame([$jan1->id, $jan15->id, $jan20->id], $ends, 'Half-month ends plus the latest; the 3rd and 16th are not periods.');
        $this->assertNotContains($jan16->id, $ends);
    }

    #[Test]
    public function a_gap_falls_back_to_the_latest_earlier_snapshot(): void
    {
        $nov1 = $this->snap('2026-11-01 06:15');
        $dec15 = $this->snap('2026-12-15 06:15');

        $this->assertSame($nov1->id, app(VatssaRosterChanges::class)->previous($dec15)->id);
    }

    #[Test]
    public function the_statistics_page_lists_half_months_and_marks_so_far(): void
    {
        $this->travelTo(Carbon::parse('2027-01-20 12:00'));
        $this->snap('2027-01-01 06:15');
        $this->snap('2027-01-03 06:15');
        $this->snap('2027-01-15 06:15');
        $this->snap('2027-01-20 06:15');
        $admin = User::factory()->create();
        $admin->roleAssignments()->create(['role' => 'admin', 'area_id' => null]);

        $html = $this->actingAs($admin)->get(route('vatssa.terminal.stats', ['year' => 2027]))->assertOk()->getContent();
        $this->assertStringContainsString('so far', $html);
        $this->assertStringContainsString('01/01/2027 to 15/01/2027', $html);
        $this->assertStringContainsString('15/01/2027 to 20/01/2027', $html);
        $this->assertStringNotContainsString('03/01/2027 to', $html, 'The 3rd does not start a period.');
        $this->assertStringNotContainsString('to 03/01/2027', $html);
    }

    #[Test]
    public function a_past_year_has_no_so_far_row_and_quarters_end_on_their_latest_snapshot(): void
    {
        $this->travelTo(Carbon::parse('2027-02-10 12:00'));
        $this->snap('2026-12-15 06:15');
        VatssaRosterSnapshot::create(['taken_at' => Carbon::parse('2026-12-28 06:15'), 'member_count' => 42]);
        $this->snap('2027-01-01 06:15');
        $this->snap('2027-02-03 06:15');
        $this->snap('2027-02-10 06:15');
        $admin = User::factory()->create();
        $admin->roleAssignments()->create(['role' => 'admin', 'area_id' => null]);

        $past = $this->actingAs($admin)->get(route('vatssa.terminal.stats', ['year' => 2026]))->assertOk();
        $this->assertStringNotContainsString('so far', $past->getContent(), 'A finished year never has a so-far row.');
        $this->assertSame(42, $past->viewData('members')['members'][4], 'Q4 ends on its latest snapshot, the 28th.');

        $this->assertStringContainsString('so far', $this->get(route('vatssa.terminal.stats', ['year' => 2027]))->getContent());
    }

    #[Test]
    public function a_snapshot_needs_todays_pull_and_is_taken_once_per_pull(): void
    {
        VatssaDiscordState::put('vatsim_pull_at', now()->subDay()->toIso8601String());
        DB::table('vatssa_vatsim_members')->insert(['cid' => 1500001, 'in_org' => true, 'rating' => 3]);
        $this->artisan('vatssa:roster-snapshot')->assertFailed();
        $this->assertSame(0, VatssaRosterSnapshot::count());

        VatssaDiscordState::put('vatsim_pull_at', now()->toIso8601String());
        $this->artisan('vatssa:roster-snapshot')->assertSuccessful();
        $this->artisan('vatssa:roster-snapshot')->assertSuccessful();
        $this->assertSame(1, VatssaRosterSnapshot::count(), 'A second run for the same pull keeps the first snapshot.');
    }

    #[Test]
    public function no_snapshot_while_the_pull_is_running(): void
    {
        VatssaDiscordState::put('vatsim_pull_at', now()->toIso8601String());
        VatssaDiscordState::put('vatsim_pull_running', now()->toIso8601String());
        DB::table('vatssa_vatsim_members')->insert(['cid' => 1500001, 'in_org' => true, 'rating' => 3]);
        $this->artisan('vatssa:roster-snapshot')->assertFailed();

        VatssaDiscordState::put('vatsim_pull_running', null);
        $this->artisan('vatssa:roster-snapshot')->assertSuccessful();
    }
}
