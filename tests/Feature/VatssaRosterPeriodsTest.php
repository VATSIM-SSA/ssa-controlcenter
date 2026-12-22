<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VatssaRosterSnapshot;
use App\Services\VatssaRosterChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

        $ends = VatssaRosterChanges::periodEnds(VatssaRosterSnapshot::orderBy('taken_at')->get())->pluck('id')->all();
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
}
