<?php

namespace Tests\Feature;

use App\Mail\VatssaTerminalOutcomeMail;
use App\Models\Area;
use App\Models\User;
use App\Models\VatssaRosterSnapshot;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaDiscordState;
use App\Services\VatssaRosterChanges;
use App\Services\VatssaTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

// VATSSA: the Terminal log, Query user and roster statistics (11 Dec 2026).
class VatssaTerminalTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    /** The checks and TVCP requirements an accepted transfer or visit needs. */
    private const TRANSFER_OK = ['check_disciplinary' => 'none', 'check_email' => 'yes', 'requirements' => ['hours' => '1', 'ninety_days' => '1']];

    private const VISIT_OK = ['check_disciplinary' => 'none', 'requirements' => ['rating' => '1', 'current' => '1', 'hours' => '1']];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->withRole('terminal-operator');
        $this->admin = $this->withRole('admin');
        Mail::fake();
    }

    private function withRole(?string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        if ($role) {
            $areaScoped = config("roles.roles.{$role}.scope") === 'area';
            $user->roleAssignments()->create(['role' => $role, 'area_id' => $areaScoped ? Area::factory()->create()->id : null]);
        }

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function log(User $as, array $overrides = [])
    {
        return $this->actingAs($as)->post(route('vatssa.terminal.store'), array_merge([
            'cid' => 1500100,
            'reason' => 'rating_update',
            'rating' => ['from' => 'OBS', 'to' => 'S1'],
        ], $overrides));
    }

    #[Test]
    public function only_terminal_operators_and_admins_see_and_log(): void
    {
        foreach ([null, 'mentor', 'atc-training-manager', 'pipeline-coordinator'] as $role) {
            $user = $this->withRole($role);
            $this->actingAs($user)->get(route('vatssa.terminal.index'))->assertForbidden();
            $this->actingAs($user)->get(route('vatssa.terminal.create'))->assertForbidden();
            $this->actingAs($user)->get(route('vatssa.terminal.stats'))->assertForbidden();
            $this->log($user)->assertForbidden();
        }
        $this->assertSame(0, VatssaTerminalQuery::count());

        foreach ([$this->operator, $this->admin] as $user) {
            $this->actingAs($user)->get(route('vatssa.terminal.index'))->assertOk();
            $this->actingAs($user)->get(route('vatssa.terminal.create'))->assertOk()->assertSee('comment-draft');
            $this->actingAs($user)->get(route('vatssa.terminal.stats'))->assertOk();
            $this->log($user)->assertRedirect();
        }
        $this->assertSame(2, VatssaTerminalQuery::count());
    }

    #[Test]
    public function the_log_finds_part_of_a_cid_or_a_name(): void
    {
        foreach ([[1501234, 'Lucas Zappala'], [1749150, 'Thandi Mokoena'], [1800001, 'Pieter van Wyk']] as [$cid, $name]) {
            VatssaTerminalQuery::create(['cid' => $cid, 'member_name' => $name, 'reason' => 'staff_check', 'opened_by' => $this->operator->id, 'opened_at' => now()]);
        }
        $see = fn (string $term) => $this->actingAs($this->operator)->get(route('vatssa.terminal.index', ['cid' => $term]))->assertOk();

        $see('15')->assertSee('1501234')->assertSee('1749150')->assertDontSee('1800001');
        $see('1800001')->assertSee('1800001')->assertDontSee('1501234');
        $see('zapp')->assertSee('1501234')->assertDontSee('1749150');
        $see('%')->assertDontSee('1501234'); // a wildcard is searched for, not obeyed
    }

    #[Test]
    public function the_log_pages_with_bootstrap_links(): void
    {
        foreach (range(1, 51) as $i) {
            VatssaTerminalQuery::create(['cid' => 1500000 + $i, 'reason' => 'staff_check', 'opened_by' => $this->operator->id, 'opened_at' => now()->subMinutes($i)]);
        }
        // CC has no Tailwind: the default paginator renders a giant unstyled arrow.
        $this->actingAs($this->operator)->get(route('vatssa.terminal.index'))->assertOk()
            ->assertSee('class="pagination"', false)->assertDontSee('relative inline-flex', false);
    }

    #[Test]
    public function the_role_is_not_held_by_admin_but_admin_has_every_right(): void
    {
        $this->assertFalse($this->admin->hasRole('terminal-operator'));
        $this->assertTrue($this->admin->can('vatssa.terminal.log'));
        $this->assertTrue($this->admin->can('vatssa.terminal.view'));
    }

    #[Test]
    public function a_rating_upgrade_records_the_change_and_the_comment(): void
    {
        $member = User::factory()->create(['id' => 1500200]);
        $this->log($this->operator, [
            'cid' => 1500200, 'member_name' => '',
            'rating' => ['from' => 'S1', 'to' => 'S2', 'fast_track' => '0'],
            'comment' => 'SSA - Rating changed from S1 to S2 after a successful CPT, theory exam and mentoring sessions.',
            'actions' => ['dupe_check' => ['on' => '0']],
        ])->assertRedirect()->assertSessionHas('success');

        $query = VatssaTerminalQuery::with('actions')->sole();
        $this->assertSame($member->name, $query->member_name);
        $this->assertSame($this->operator->id, (int) $query->opened_by);
        $this->assertNull($query->decision);
        $this->assertEqualsCanonicalizing(['comment', 'rating_change'], $query->actions->pluck('type')->all());
        $rating = $query->actions->firstWhere('type', 'rating_change');
        $this->assertSame(['S1', 'S2', null, false], [$rating->from_value, $rating->to_value, $rating->requested_by, $rating->fast_track]);
        $this->assertStringStartsWith('SSA - Rating changed', $query->actions->firstWhere('type', 'comment')->comment_text);
        Mail::assertNothingSent();

        $this->actingAs($this->operator)->get(route('vatssa.terminal.show', $query))->assertOk()->assertSee('S1 → S2', false)->assertSee('after a successful CPT');
        $this->actingAs($this->operator)->get(route('vatssa.terminal.index', ['cid' => 1500200]))->assertOk()->assertSee('1500200');
    }

    #[Test]
    public function a_rating_upgrade_needs_two_different_ratings(): void
    {
        $this->log($this->operator, ['rating' => []])->assertSessionHasErrors('rating.to');
        $this->log($this->operator, ['rating' => ['from' => 'S2', 'to' => 'S2']])->assertSessionHasErrors('rating.to');
        $this->assertSame(0, VatssaTerminalQuery::count());
    }

    #[Test]
    public function looking_without_doing_anything_is_allowed(): void
    {
        $this->log($this->operator, ['reason' => 'staff_check'])->assertRedirect();
        $this->assertSame(0, VatssaTerminalQuery::sole()->actions()->count());
    }

    #[Test]
    public function further_actions_need_a_why_and_cannot_repeat_the_reasons_own(): void
    {
        $staff = ['reason' => 'staff_check'];
        $this->log($this->operator, ['reason' => 'other'])->assertSessionHasErrors('reason_other');
        foreach (['dupe_check', 'referred_pilot_training', 'referred_membership', 'other'] as $type) {
            $this->log($this->operator, $staff + ['actions' => [$type => ['on' => '1']]])->assertSessionHasErrors("actions.{$type}.note");
        }
        $this->log($this->operator, $staff + ['actions' => ['rating_change' => ['on' => '1', 'from' => 'S2', 'to' => 'S2', 'note' => 'x']]])->assertSessionHasErrors('actions.rating_change.to');
        $this->log($this->operator, $staff + ['actions' => ['division_change' => ['on' => '1', 'note' => 'x']]])->assertSessionHasErrors('actions.division_change.to');
        // A rating upgrade already records its rating change.
        $this->log($this->operator, ['rating' => ['from' => 'S1', 'to' => 'S2'], 'actions' => ['rating_change' => ['on' => '1', 'from' => 'S1', 'to' => 'S2', 'note' => 'x']]])
            ->assertSessionHasErrors('actions.rating_change.on');
        // Subdivision change is gone: ignored if posted.
        $this->log($this->operator, $staff + ['actions' => ['subdivision_change' => ['on' => '1', 'from' => 'A', 'to' => 'B']]])->assertSessionHasNoErrors();
        $this->assertSame(0, VatssaTerminalQuery::sole()->actions()->count());
        VatssaTerminalQuery::query()->delete();

        $this->log($this->operator, ['reason' => 'other', 'reason_other' => 'Suspected underage', 'actions' => [
            'referred_membership' => ['on' => '1', 'note' => 'member may be under 13'],
            'dupe_check' => ['on' => '1', 'note' => 'Asked by VATSIM Membership'],
            'comment' => ['on' => '1'], // not a further action: ignored
        ]])->assertSessionHasNoErrors();
        $query = VatssaTerminalQuery::with('actions')->sole();
        $this->assertSame('Suspected underage', $query->reason_other);
        $this->assertEqualsCanonicalizing(['referred_membership', 'dupe_check'], $query->actions->pluck('type')->all());
    }

    #[Test]
    public function a_division_change_keeps_division_and_vacc_on_both_sides(): void
    {
        $this->log($this->operator, ['reason' => 'staff_check', 'actions' => ['division_change' => [
            'on' => '1', 'from' => 'eud', 'from_sub' => 'ger', 'to' => '', 'to_sub' => '', 'note' => 'moved back after a mistake',
        ]]])->assertSessionHasNoErrors();
        $action = VatssaTerminalQuery::sole()->actions()->sole();
        $this->assertSame(['EUD/GER', config('app.owner_code')], [$action->from_value, $action->to_value]);

        $this->log($this->operator, ['reason' => 'transfer_in', 'decision' => 'approved', 'previous_region' => 'EMEA', 'previous_division' => 'EUD',
            'previous_subdivision' => 'NETH', 'division_to' => 'SSA', 'subdivision_to' => 'ZA', 'send_email' => '0'] + self::TRANSFER_OK)->assertSessionHasNoErrors();
        $auto = VatssaTerminalQuery::where('reason', 'transfer_in')->sole()->actions()->sole();
        $this->assertSame(['EUD/NETH', 'SSA/ZA'], [$auto->from_value, $auto->to_value]);
    }

    #[Test]
    public function the_comment_is_kept_as_written_and_no_comment_means_no_comment_action(): void
    {
        $this->log($this->operator, ['reason' => 'staff_check', 'comment' => '  SSA - Profile viewed to determine staff eligibility. Asked by the DD.  '])->assertSessionHasNoErrors();
        $this->log($this->operator, ['reason' => 'staff_check', 'comment' => ''])->assertSessionHasNoErrors();
        [$with, $without] = VatssaTerminalQuery::orderBy('id')->with('actions')->get()->all();
        $this->assertSame('SSA - Profile viewed to determine staff eligibility. Asked by the DD.', $with->actions->sole()->comment_text);
        $this->assertCount(0, $without->actions);
    }

    #[Test]
    public function an_accepted_transfer_records_the_division_change_and_emails_without_storing_the_address(): void
    {
        $this->log($this->operator, [
            'reason' => 'transfer_in', 'member_name' => 'ojas lochan', 'previous_region' => 'EMEA', 'previous_division' => 'uk',
            'decision' => 'approved', 'send_email' => '1', 'email' => 'ojas@example.com',
        ] + self::TRANSFER_OK)->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'email was sent'));

        $query = VatssaTerminalQuery::with('actions')->sole();
        $division = $query->actions->firstWhere('type', 'division_change');
        $this->assertSame(['UK', config('app.owner_code')], [$division->from_value, $division->to_value]);
        Mail::assertSent(VatssaTerminalOutcomeMail::class, fn ($mail) => $mail->hasTo('ojas@example.com')
            && $mail->firstName === 'Ojas'
            && str_contains(implode(' ', $mail->textLines), 'was successful'));

        foreach (['vatssa_terminal_queries', 'vatssa_terminal_actions'] as $table) {
            $this->assertStringNotContainsString('ojas@example.com', json_encode(DB::table($table)->get()));
        }
    }

    #[Test]
    public function an_accepted_transfer_needs_where_from_and_cannot_come_from_outside_emea(): void
    {
        $accept = ['reason' => 'transfer_in', 'decision' => 'approved', 'send_email' => '0'] + self::TRANSFER_OK;
        $this->log($this->operator, $accept)->assertSessionHasErrors('previous_division');
        $this->log($this->operator, $accept + ['previous_region' => 'AMAS', 'previous_division' => 'USA'])->assertSessionHasErrors('previous_region');
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->log($this->operator, $accept + ['previous_region' => 'EMEA', 'previous_division' => 'EUD', 'division_to' => 'ssa'])->assertSessionHasNoErrors();
        $this->assertSame('SSA', VatssaTerminalQuery::sole()->actions()->sole()->to_value);
    }

    #[Test]
    public function a_region_transfer_is_denied_and_the_email_refers_to_myvatsim(): void
    {
        $this->log($this->operator, [
            'reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => 'not_emea', 'send_email' => '1', 'email' => 'pilot@example.com',
            'check_disciplinary' => 'none', 'check_email' => 'yes',
        ])->assertSessionHasNoErrors();

        $query = VatssaTerminalQuery::sole();
        $this->assertSame(['denied', 'not_emea', false], [$query->decision, $query->deny_reason, $query->opened_in_error]);
        $this->assertSame(0, $query->actions()->count());
        Mail::assertSent(VatssaTerminalOutcomeMail::class, fn ($mail) => $mail->hasTo('pilot@example.com')
            && $mail->mailSubject === 'Your transfer request to VATSSA'
            && str_contains(implode(' ', $mail->textLines), 'my.vatsim.net'));
        $this->assertNotNull($query->fresh()->email_sent_at);
    }

    #[Test]
    public function a_denied_transfer_needs_its_reason_and_other_reasons_go_into_the_email(): void
    {
        $base = ['reason' => 'transfer_in', 'send_email' => '0', 'check_disciplinary' => 'none', 'check_email' => 'yes'];
        $this->log($this->operator, $base)->assertSessionHasErrors('decision');
        $this->log($this->operator, $base + ['decision' => 'denied'])->assertSessionHasErrors('deny_reason');
        $this->log($this->operator, $base + ['decision' => 'denied', 'deny_reason' => 'other'])->assertSessionHasErrors('deny_other');
        $this->log($this->operator, $base + ['decision' => 'maybe'])->assertSessionHasErrors('decision');
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->log($this->operator, ['send_email' => '1', 'email' => 'a@example.com', 'decision' => 'denied', 'deny_reason' => 'other', 'deny_other' => 'Your account is under 90 days old.'] + $base)
            ->assertSessionHasNoErrors();
        Mail::assertSent(VatssaTerminalOutcomeMail::class, fn ($mail) => str_contains(implode(' ', $mail->textLines), 'under 90 days old')
            && str_contains(implode(' ', $mail->textLines), 'unsuccessful'));
    }

    #[Test]
    public function sending_the_email_needs_an_address(): void
    {
        $this->log($this->operator, ['reason' => 'transfer_in', 'previous_region' => 'EMEA', 'previous_division' => 'EUD', 'decision' => 'approved', 'send_email' => '1'] + self::TRANSFER_OK)
            ->assertSessionHasErrors('email');
        $this->assertSame(0, VatssaTerminalQuery::count());
    }

    #[Test]
    public function a_failed_email_keeps_the_entry_and_says_so(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP down'));
        $this->log($this->operator, ['reason' => 'transfer_in', 'previous_region' => 'EMEA', 'previous_division' => 'EUD', 'decision' => 'approved', 'send_email' => '1', 'email' => 'a@example.com'] + self::TRANSFER_OK)
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'could NOT be sent'));
        $this->assertNull(VatssaTerminalQuery::sole()->email_sent_at);
    }

    #[Test]
    public function a_visiting_request_needs_its_checks_decision_and_reasons(): void
    {
        $none = ['reason' => 'visiting', 'check_disciplinary' => 'none'];
        $this->log($this->operator, ['reason' => 'visiting', 'decision' => 'not_accepted', 'deny_reason' => 'rating'])->assertSessionHasErrors('check_disciplinary');
        $this->log($this->operator, $none)->assertSessionHasErrors('decision');
        $this->log($this->operator, $none + ['decision' => 'approved'])->assertSessionHasErrors('decision');
        $this->log($this->operator, $none + ['decision' => 'not_accepted'])->assertSessionHasErrors('deny_reason');
        $this->log($this->operator, $none + ['decision' => 'not_accepted', 'deny_reason' => 'not_emea'])->assertSessionHasErrors('deny_reason');
        $this->log($this->operator, $none + ['decision' => 'accepted'])->assertSessionHasErrors('requirements');
        $this->log($this->operator, ['reason' => 'visiting', 'decision' => 'accepted', 'check_disciplinary' => 'found'] + ['requirements' => self::VISIT_OK['requirements']])->assertSessionHasErrors('decision');
        $this->log($this->operator, $none + ['decision' => 'not_accepted', 'deny_reason' => 'disciplinary'])->assertSessionHasErrors('deny_reason');
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->log($this->operator, ['reason' => 'visiting', 'check_disciplinary' => 'found', 'decision' => 'not_accepted', 'deny_reason' => 'disciplinary'])->assertSessionHasNoErrors();
        $this->log($this->operator, ['reason' => 'visiting', 'decision' => 'accepted'] + self::VISIT_OK)->assertSessionHasNoErrors();
        [$denied, $accepted] = VatssaTerminalQuery::orderBy('id')->get()->all();
        $this->assertSame(['not_accepted', 'found', null], [$denied->decision, $denied->check_disciplinary, $denied->requirements]);
        $this->assertSame(['accepted', 'none', ['rating', 'current', 'hours']], [$accepted->decision, $accepted->check_disciplinary, $accepted->requirements]);
        $this->actingAs($this->operator)->get(route('vatssa.terminal.show', $denied))->assertSee('Disciplinary history in the last 12 months (TVCP 6.1(d))', false);
        $this->actingAs($this->operator)->get(route('vatssa.terminal.show', $accepted))->assertSee('Holds S3 or higher (TVCP 6.1).');

        $this->log($this->operator, ['reason' => 'staff_check', 'decision' => 'approved', 'deny_reason' => 'other', 'previous_region' => 'EMEA'])->assertSessionHasNoErrors();
        $staff = VatssaTerminalQuery::where('reason', 'staff_check')->sole();
        $this->assertNull($staff->decision);
        $this->assertNull($staff->deny_reason);
        $this->assertNull($staff->previous_region);
        $this->assertNull($staff->check_disciplinary);
    }

    #[Test]
    public function a_transfer_needs_both_checks_and_cannot_be_accepted_against_them(): void
    {
        $from = ['reason' => 'transfer_in', 'previous_region' => 'EMEA', 'previous_division' => 'EUD', 'send_email' => '0'];
        $this->log($this->operator, $from + ['decision' => 'approved', 'requirements' => self::TRANSFER_OK['requirements']])->assertSessionHasErrors(['check_disciplinary', 'check_email']);
        $this->log($this->operator, $from + ['decision' => 'approved', 'check_email' => 'yes', 'check_disciplinary' => 'found', 'requirements' => self::TRANSFER_OK['requirements']])->assertSessionHasErrors('decision');
        $this->log($this->operator, $from + ['decision' => 'approved', 'check_email' => 'no', 'check_disciplinary' => 'none', 'requirements' => self::TRANSFER_OK['requirements']])->assertSessionHasErrors('decision');
        $this->log($this->operator, $from + ['decision' => 'approved', 'check_disciplinary' => 'none', 'check_email' => 'yes', 'requirements' => ['hours' => '1', 'ninety_days' => '0']])->assertSessionHasErrors('requirements');
        $this->log($this->operator, $from + ['decision' => 'denied', 'deny_reason' => 'disciplinary', 'check_disciplinary' => 'none', 'check_email' => 'yes'])->assertSessionHasErrors('deny_reason');
        $this->log($this->operator, $from + ['decision' => 'denied', 'deny_reason' => 'email_mismatch', 'check_disciplinary' => 'none', 'check_email' => 'yes'])->assertSessionHasErrors('deny_reason');
        $this->assertSame(0, VatssaTerminalQuery::count());

        $this->log($this->operator, $from + ['decision' => 'denied', 'deny_reason' => 'ninety_days', 'check_disciplinary' => 'none', 'check_email' => 'yes'])->assertSessionHasNoErrors();
        $this->assertSame(['ninety_days', 'none', 'yes'], [VatssaTerminalQuery::sole()->deny_reason, VatssaTerminalQuery::sole()->check_disciplinary, VatssaTerminalQuery::sole()->check_email]);
    }

    #[Test]
    public function opened_in_error_must_be_explained_and_says_so_in_the_comment(): void
    {
        $this->log($this->operator, ['reason' => 'staff_check', 'opened_in_error' => '1'])->assertSessionHasErrors('opened_in_error_reason');
        $this->assertSame(0, VatssaTerminalQuery::count());
        $this->log($this->operator, ['reason' => 'staff_check', 'opened_in_error' => '1', 'opened_in_error_reason' => 'Typed 1768272 instead of 1768227'])->assertSessionHasNoErrors();
        $query = VatssaTerminalQuery::sole();
        $this->assertTrue($query->opened_in_error);
        $this->assertSame('Typed 1768272 instead of 1768227', $query->opened_in_error_reason);
        $this->actingAs($this->operator)->get(route('vatssa.terminal.show', $query))->assertSee('Typed 1768272 instead of 1768227');
        $this->assertSame('SSA - Profile viewed in error due to typed 1768272 instead of 1768227.',
            VatssaTerminal::draftComment(['opened_in_error' => '1', 'opened_in_error_reason' => 'Typed 1768272 instead of 1768227.']));
    }

    #[Test]
    public function an_unusual_rating_change_needs_a_why(): void
    {
        $this->log($this->operator, ['rating' => ['from' => 'S2', 'to' => 'S1']])->assertSessionHasErrors('rating.why');
        $this->log($this->operator, ['rating' => ['from' => 'S2', 'to' => 'S1', 'why' => 'Rating restored after an appeal']])->assertSessionHasNoErrors();
        $this->log($this->operator, ['rating' => ['from' => 'I3', 'to' => 'C3']])->assertSessionHasNoErrors();
        $this->assertSame(2, VatssaTerminalQuery::count());
    }

    #[Test]
    public function an_open_cannot_be_dated_in_the_future(): void
    {
        $this->log($this->operator, ['opened_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertSessionHasErrors('opened_at');
        $this->log($this->operator, ['opened_at' => now()->subDay()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->assertTrue(VatssaTerminalQuery::sole()->opened_at->isYesterday());
    }

    #[Test]
    public function query_user_is_for_any_staff_member_and_is_cached(): void
    {
        Http::fake([
            'api.vatsim.net/v2/members/1768227/stats' => Http::response(['id' => 1768227, 'atc' => 210.5, 'pilot' => 3.2, 's1' => 60.1, 's2' => 150.4]),
            'api.vatsim.net/v2/members/1768227' => Http::response([
                'id' => 1768227, 'rating' => 3, 'pilotrating' => 0, 'militaryrating' => 0, 'susp_date' => null,
                'reg_date' => '2023-11-29T10:33:33', 'region_id' => 'EMEA', 'division_id' => 'SSA', 'subdivision_id' => null, 'lastratingchange' => '2025-01-16T18:24:15',
            ]),
        ]);

        $this->actingAs($this->withRole(null))->get(route('vatssa.query-user', ['cid' => 1768227]))->assertForbidden();

        // A mentor alone has no Query user (22 Dec); any other staff role has.
        $this->actingAs($this->withRole('mentor'))->get(route('vatssa.query-user', ['cid' => 1768227]))->assertForbidden();
        $mentor = $this->withRole('pipeline-coordinator');
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 1768227]))->assertOk()
            ->assertSee('S2')->assertSee('P0')->assertSee('M0')->assertSee('EMEA')->assertDontSee('Terminal log for')
            ->assertSee('Hours as S2')->assertSee('150.4')->assertSee('class="vq-chip"', false)->assertSee('Since last rating change');
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 1768227]))->assertOk();
        Http::assertSentCount(2); // the record and its hours, then both from the cache

        $this->actingAs($this->operator)->get(route('vatssa.query-user', ['cid' => 1768227]))->assertOk()->assertSee('Terminal log for 1768227');
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 'abc']))->assertSessionHasErrors('cid');
    }

    #[Test]
    public function query_user_says_when_there_is_no_such_member_or_vatssa_must_wait(): void
    {
        Http::fake([
            'api.vatsim.net/v2/members/1000001' => Http::response(['detail' => 'Not Found'], 404),
            'api.vatsim.net/v2/members/1000002' => Http::response([], 429, ['Retry-After' => '60']),
        ]);
        $mentor = $this->withRole('pipeline-coordinator');
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 1000001]))->assertSee('no member with ID 1000001');
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 1000002]))->assertSee('slow down');

        // VATSIM asked to wait: the next lookup asks nothing.
        Cache::flush();
        $this->actingAs($mentor)->get(route('vatssa.query-user', ['cid' => 1000003]))->assertSee('slow down');
        Http::assertSentCount(2);
    }

    /**
     * @param  array<int, int>  $members  cid => rating
     */
    private function snapshot(array $members, string $when): VatssaRosterSnapshot
    {
        $snapshot = VatssaRosterSnapshot::create(['taken_at' => $when, 'member_count' => count($members)]);
        foreach ($members as $cid => $rating) {
            DB::table('vatssa_roster_snapshot_members')->insert(['snapshot_id' => $snapshot->id, 'cid' => $cid, 'rating' => $rating]);
        }

        return $snapshot;
    }

    #[Test]
    public function a_snapshot_needs_a_fresh_pull_and_copies_the_division_list(): void
    {
        $changes = app(VatssaRosterChanges::class);
        try {
            $changes->take();
            $this->fail('A snapshot without a pull must be refused.');
        } catch (RuntimeException) {
        }

        VatssaDiscordState::put('vatsim_pull_at', now()->subDays(2)->toIso8601String());
        $this->expectExceptionMessage('pull has not finished');
        try {
            $changes->take();
        } finally {
            VatssaDiscordState::put('vatsim_pull_at', now()->subHour()->toIso8601String());
            DB::table('vatssa_vatsim_members')->insert([
                ['cid' => 1500001, 'rating' => 2, 'division' => 'SSA', 'in_org' => true, 'needs_lookup' => false],
                ['cid' => 1500002, 'rating' => 3, 'division' => 'EUD', 'in_org' => false, 'needs_lookup' => false],
            ]);
            $snapshot = $changes->take();
            $this->assertSame(1, $snapshot->member_count);
            $this->assertSame([1500001], DB::table('vatssa_roster_snapshot_members')->where('snapshot_id', $snapshot->id)->pluck('cid')->map(fn ($c) => (int) $c)->all());
        }
    }

    #[Test]
    public function changes_between_snapshots_match_the_log_and_flag_unlogged_ratings(): void
    {
        $owner = config('app.owner_code');
        $before = $this->snapshot([1600001 => 2, 1600002 => 3, 1600003 => 3, 1600004 => 2, 1600005 => 4, 1600006 => 2], '2026-11-01 06:15:00');
        $after = $this->snapshot([1600001 => 3, 1600002 => 4, 1600003 => 0, 1600004 => 2, 1600007 => 1, 1600008 => 2], '2026-11-15 06:15:00');

        // 1600001 S1→S2 logged; 1600002 S2→S3 not logged; 1600003 to SUS is VATSIM's own.
        $logged = VatssaTerminalQuery::create(['cid' => 1600001, 'reason' => 'rating_update', 'opened_by' => $this->operator->id, 'opened_at' => '2026-11-05 12:00:00']);
        $logged->actions()->create(['type' => 'rating_change', 'from_value' => 'S1', 'to_value' => 'S2']);
        // 1600002 logged, but for another rating: still flagged.
        $wrong = VatssaTerminalQuery::create(['cid' => 1600002, 'reason' => 'rating_update', 'opened_by' => $this->operator->id, 'opened_at' => '2026-11-05 12:00:00']);
        $wrong->actions()->create(['type' => 'rating_change', 'from_value' => 'S2', 'to_value' => 'C1']);
        // 1600007 joined through an approved transfer.
        VatssaTerminalQuery::create(['cid' => 1600007, 'reason' => 'transfer_in', 'decision' => 'approved', 'previous_division' => 'UK', 'opened_by' => $this->operator->id, 'opened_at' => '2026-11-10 12:00:00']);
        // Leavers: one checked and gone to EUD, one waiting.
        DB::table('vatssa_vatsim_members')->insert([
            ['cid' => 1600005, 'rating' => 4, 'division' => 'EUD', 'in_org' => false, 'needs_lookup' => false],
            ['cid' => 1600006, 'rating' => 2, 'division' => $owner, 'in_org' => false, 'needs_lookup' => true],
        ]);

        $diff = app(VatssaRosterChanges::class)->between($before, $after);

        $this->assertEqualsCanonicalizing([1600007, 1600008], $diff['joined']->pluck('cid')->all());
        $this->assertSame('UK', $diff['joined']->firstWhere('cid', 1600007)['transfer_from']);
        $this->assertNull($diff['joined']->firstWhere('cid', 1600008)['transfer_from']);

        $this->assertSame('EUD', $diff['left']->firstWhere('cid', 1600005)['went_to']);
        $this->assertSame('Waiting for a VATSIM check', $diff['left']->firstWhere('cid', 1600006)['went_to']);

        $ratings = $diff['ratings']->keyBy('cid');
        $this->assertSame([true, false], [$ratings[1600001]['logged'], $ratings[1600001]['flagged']]);
        $this->assertSame([false, true], [$ratings[1600002]['logged'], $ratings[1600002]['flagged']]);
        $this->assertSame([false, false], [$ratings[1600003]['logged'], $ratings[1600003]['flagged']]);
        $this->assertFalse($ratings->has(1600004));

        $this->actingAs($this->operator)->get(route('vatssa.terminal.stats', ['year' => 2026]))->assertOk()->assertSee('15/11/2026', false)
            ->assertViewHas('status', fn ($status) => $status['Suspended'][4] === 1 && $status['Made inactive'][4] === 0)
            ->assertViewHas('members', fn ($m) => $m['ratings'][4] === 2 && $m['flagged'][4] === 1); // 1600003 to SUS is VATSIM's, not VATSSA's
        $this->actingAs($this->operator)->get(route('vatssa.terminal.stats.period', $after))->assertOk()->assertSee('Not in the log')->assertSee('Transfer from UK');
        $this->actingAs($this->operator)->get(route('vatssa.terminal.stats.period', $before))->assertNotFound();
    }

    #[Test]
    public function the_sidebar_shows_terminal_to_operators_and_query_user_to_staff(): void
    {
        $this->actingAs($this->operator)->get(route('vatssa.terminal.index'))->assertSee(route('vatssa.terminal.create'))
            ->assertSee(route('vatssa.query-user'))->assertSee('Membership statistics');
        $this->actingAs($this->operator)->get(route('vatssa.query-user'))->assertDontSee(route('vatssa.terminal.create'));

        $this->actingAs($this->withRole('pipeline-coordinator'))->get(route('vatssa.query-user'))->assertOk()
            ->assertSee(route('vatssa.query-user'))->assertDontSee(route('vatssa.terminal.index') . '"', false);
        $this->actingAs($this->withRole('mentor'))->get('/dashboard')->assertOk()->assertDontSee(route('vatssa.query-user'));

        $this->actingAs($this->withRole(null))->get('/dashboard')->assertOk()
            ->assertDontSee(route('vatssa.query-user'))->assertDontSee(route('vatssa.terminal.index') . '"', false);
    }

    #[Test]
    public function the_comment_is_written_from_the_form_and_always_starts_with_ssa(): void
    {
        $draft = fn (array $input) => VatssaTerminal::draftComment($input);
        $rating = fn (string $from, string $to, bool $ft = false, string $why = '') => $draft(['reason' => 'rating_update', 'rating' => ['from' => $from, 'to' => $to, 'fast_track' => $ft ? '1' : '0', 'why' => $why]]);

        $this->assertSame('SSA - Rating Upgrade from OBS to S1 after successfully passing the Theory Exam, Mentor Sessions and Checkride.', $rating('OBS', 'S1'));
        $this->assertSame('SSA - Rating Upgrade from S1 to S2 after successfully passing the Theory Exam, Mentor Sessions and Controller Practical Test (CPT).', $rating('S1', 'S2'));
        $this->assertSame("SSA - Rating Upgrade from OBS to S1 after successfully passing an Introductory Session and the Theory Exam, as per the Division's Fast Track Path Policy.", $rating('OBS', 'S1', true));
        $this->assertSame("SSA - Rating Upgrade from S1 to S2 as per the Division's Fast Track Path Policy to allow for the Candidate to Solo for an S3 Rating.", $rating('S1', 'S2', true));
        $this->assertSame("SSA - Rating Upgrade from S2 to S3 as per the Division's Fast Track Path Policy, following License Validation, S1 Theory Exam and S3 Checkride.", $rating('S2', 'S3', true));
        $this->assertSame('SSA - Rating Update from C1 to I1 as Member has been designated as an ATC Training Instructor. Member to retain Rating for as long as he maintains his duties within the ATC Training Department.', $rating('C1', 'I1'));
        $this->assertSame('SSA - Instructor Rating (I1) removed as member is no longer an active member of the ATC Training Team. Changed to his previous permanent rating of C1.', $rating('I1', 'C1'));
        $this->assertSame('SSA - Instructor Rating (I3) removed as member is no longer an active member of the ATC Training Team. Changed to his previous permanent rating of C3.', $rating('I3', 'C3'));
        $this->assertSame("SSA - Rating Update from C1 to C3 in recognition for the members' extraordinary contribution to the Division and its community in the last few years as determined by the Divisional Leadership Team.", $rating('C1', 'C3'));
        $this->assertStringEndsWith('after which it will revert to a C3 Rating.', $rating('I1', 'I3'));
        $this->assertSame('SSA - Rating changed from S2 to S1. This is due to rating restored after an appeal.', $rating('S2', 'S1', false, 'Rating restored after an appeal'));

        $this->assertSame('SSA - User division changed from UK to VATSSA after a written request from the member by email. Member informed of the outcome by email.',
            $draft(['reason' => 'transfer_in', 'decision' => 'approved', 'previous_division' => 'uk', 'send_email' => '1']));
        $this->assertSame('SSA - User division changed from UK to VATSSA after a written request from the member by email.',
            $draft(['reason' => 'transfer_in', 'decision' => 'approved', 'previous_division' => 'uk']));
        $this->assertSame('SSA - User requested a transfer to VATSSA via email but was denied: disciplinary history in the last 12 months (TVCP 5.4). Member informed by email.',
            $draft(['reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => 'disciplinary', 'send_email' => '1']));
        $this->assertSame('SSA - User requested a transfer to VATSSA via email but was denied: the request is a region transfer and must be made through myVATSIM. It was not realized until after the Terminal profile was opened.',
            $draft(['reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => 'not_emea']));
        $this->assertSame('SSA - User requested a transfer to VATSSA via email but was denied: account under 90 days old.',
            $draft(['reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => 'other', 'deny_other' => 'account under 90 days old.']));
        $this->assertSame('SSA - User requested to visit VATSSA, and checked CERT for disciplinary history. Accepted.', $draft(['reason' => 'visiting', 'decision' => 'accepted']));
        $this->assertSame('SSA - User requested to visit VATSSA but was consequently denied: disciplinary history in the last 12 months (TVCP 6.1(d)).',
            $draft(['reason' => 'visiting', 'decision' => 'not_accepted', 'deny_reason' => 'disciplinary']));
        $this->assertSame("SSA - Profile viewed to determine staff eligibility, following this member's staff application in SSA.", $draft(['reason' => 'staff_check']));
        $this->assertSame('SSA - Profile viewed to determine whether the member is under 13.', $draft(['reason' => 'other', 'reason_other' => 'Whether the member is under 13.']));
        $this->assertSame('SSA - Profile viewed in error.', $draft(['reason' => 'staff_check', 'opened_in_error' => '1']));
        $this->assertSame('', $draft([]));
        foreach (array_keys(VatssaTerminal::DENY_REASONS) as $reason) {
            $this->assertStringNotContainsString('Terminal log', $draft(['reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => $reason, 'deny_other' => 'x']));
        }

        // Further actions add their own sentence with the why.
        $this->assertSame("SSA - Profile viewed to determine staff eligibility, following this member's staff application in SSA. Division changed from EUD/GER to SSA: moved back after a mistake. Referred to VATSIM Membership: member may be under 13. Asked to reapply in June.",
            $draft(['reason' => 'staff_check', 'actions' => [
                'referred_membership' => ['on' => '1', 'note' => 'member may be under 13.'],
                'division_change' => ['on' => '1', 'from' => 'eud', 'from_sub' => 'ger', 'to' => 'ssa', 'note' => 'moved back after a mistake'],
                'other' => ['on' => '1', 'note' => 'asked to reapply in June'],
                'dupe_check' => ['on' => '0', 'note' => 'not on'],
            ]]));
        $this->assertSame('SSA - Dupe check run.', $draft(['actions' => ['dupe_check' => ['on' => '1']]]));
        foreach (['not_emea', 'disciplinary', 'email_mismatch', 'other', ''] as $reason) {
            $this->assertStringNotContainsString('Terminal log', $draft(['reason' => 'transfer_in', 'decision' => 'denied', 'deny_reason' => $reason, 'deny_other' => 'x']));
        }
    }

    #[Test]
    public function the_form_asks_the_server_for_the_comment(): void
    {
        $body = ['reason' => 'staff_check'];
        $this->actingAs($this->withRole('mentor'))->postJson(route('vatssa.terminal.comment-draft'), $body)->assertForbidden();
        $this->actingAs($this->operator)->postJson(route('vatssa.terminal.comment-draft'), $body)
            ->assertOk()->assertExactJson(['text' => "SSA - Profile viewed to determine staff eligibility, following this member's staff application in SSA."]);
    }

    #[Test]
    public function first_names_for_the_email_are_tidy(): void
    {
        $this->assertSame('Arno', VatssaTerminal::firstName('arno coetzee'));
        $this->assertNull(VatssaTerminal::firstName(null));
        $this->assertNull(VatssaTerminal::firstName('  '));
    }
}
