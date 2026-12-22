<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaTrainingMeta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * VATSSA: which training a member can have (Daniël, 3 Dec, replacing 27 Nov). Checked on apply,
 * on staff create and on edit while VATSSA_THEORY_STAGE is on, and used by the forms to offer
 * only what is possible. Suspended and inactive VATSIM accounts can have no training at all.
 *
 * Who:
 * - Standard: a VATSSA member. OBS can train S1; from S1 up the member must be active on the
 *   roster, and a training above S1 needs the area's hours on the current rating.
 * - Fast-track: a VATSSA member. Nothing else.
 * - Refresh: a VATSSA member who is not active on the roster and is not OBS. No hours.
 * - Familiarisation: a controller from another division, S3 or higher.
 * - Transfer: anyone not active on the roster, in VATSSA or not.
 * - FSS endorsement: a C1 or higher who is active on the roster (any division).
 *
 * Which rating (VATSSA trains S1 to C1):
 * - Standard: the next one (OBS to S1, S1 to S2, S2 to S3, S3 to C1). Not for C1 or C3.
 *   I1, I3, SUP and ADM may pick any.
 * - Refresh: the current one; C3 refreshes C1; I1, I3, SUP and ADM may pick any.
 * - Familiarisation: S3 or C1 only. An S3 does S3, a C1 or C3 does C1; I1 and above pick either.
 * - Fast-track and Transfer: any.
 */
class VatssaTrainingRules
{
    public const STANDARD = 1;

    public const REFRESH = 2;

    public const TRANSFER = 3;

    public const FAST_TRACK = 4;

    public const FAMILIARISATION = 5;

    public const TYPE_NAMES = [self::STANDARD => 'Standard', self::REFRESH => 'Refresh', self::TRANSFER => 'Transfer', self::FAST_TRACK => 'Fast-track', self::FAMILIARISATION => 'Familiarisation'];

    /**
     * Refresh, Transfer and Familiarisation finish on the mentor's OK; a checkout is optional
     * (Daniël, 30 Nov). They train the rating the member already holds, so there is no solo
     * and no rating upgrade (Handbook v1.3, section 14). FSS endorsement training finishes the
     * same way: its Operational Training Session is optional (Daniël, 2 Dec).
     */
    public static function mentorFinishes(Training $training): bool
    {
        return in_array((int) $training->type, [self::REFRESH, self::TRANSFER, self::FAMILIARISATION], true) || self::isFss($training);
    }

    /** What the optional last session is called: an Operational Training Session for FSS, a checkout otherwise. */
    public static function checkoutName(Training $training): string
    {
        return self::isFss($training) ? 'Operational Training Session' : 'checkout';
    }

    /** An FSS endorsement training: its only rating is the FSS endorsement. */
    public static function isFss(Training $training): bool
    {
        $ratings = $training->ratings;

        return $ratings->isNotEmpty() && $ratings->every(fn ($r) => $r->vatsim_rating === null && strtoupper((string) $r->name) === 'FSS');
    }

    /**
     * Whether this training can have a solo endorsement: with a mentor, in Active training or Awaiting
     * exam (to bridge to the exam date), never for S1 and never for a training the mentor finishes
     * (Daniël, 2 Dec: the policy gives solos to S2, S3 and C1 training only).
     */
    public static function soloAllowed(Training $training): bool
    {
        // Not on leave either: a pause ends the solo (3 Dec).
        return VatssaPipelines::inTraining($training) && $training->mentors->isNotEmpty()
            && ! self::mentorFinishes($training) && VatssaPipelines::of($training) !== 'S1'
            && ! VatssaTrainingMeta::peek($training)->isPaused($training);
    }

    /**
     * Why this training is not possible, or null when it is.
     *
     * @param  Collection<int, Rating>  $ratings
     */
    public static function problem(User $user, int $type, Collection $ratings, ?int $areaId = null): ?string
    {
        $current = self::current($user);
        $vatsim = $ratings->filter(fn ($r) => $r->vatsim_rating !== null);
        $endorsements = $ratings->filter(fn ($r) => $r->vatsim_rating === null);
        $member = $user->isMember();
        $active = (bool) $user->isAtcActive();

        if (in_array($current, [VatsimRating::SUS, VatsimRating::INA], true)) {
            return 'This VATSIM account is ' . ($current === VatsimRating::SUS ? 'suspended' : 'inactive') . '. No training can be created for it.';
        }

        // Endorsements (Daniël, 29 Nov): the area's minimum rating for that endorsement, and an active
        // place on the roster. FSS keeps its own floor of C1. Bundled with a new rating (upstream's
        // bundles, e.g. S2 plus an endorsement), the minimum is judged on the rating being trained and
        // the roster rule does not apply: the student is not a controller of that rating yet.
        $bundled = $vatsim->isNotEmpty();
        $basis = $bundled ? $vatsim->map(fn ($r) => $r->vatsim_rating)->sortByDesc(fn ($v) => $v->value)->first() : $current;
        foreach ($endorsements as $endorsement) {
            $minimum = $areaId ? DB::table('area_rating')->where('area_id', $areaId)->where('rating_id', $endorsement->id)->value('required_vatsim_rating') : null;
            $minimum = VatsimRating::tryFrom((int) $minimum) ?? VatsimRating::S1;
            if (strtoupper($endorsement->name) === 'FSS' && $minimum->isLessThan(VatsimRating::C1)) {
                $minimum = VatsimRating::C1;
            }
            if ($basis->isLessThan($minimum) || (! $bundled && ! $active)) {
                return $endorsement->name . ' needs a ' . $minimum->name . ' rating or higher' . ($bundled ? '.' : ' and an active place on the roster.');
            }
        }

        $name = self::TYPE_NAMES[$type] ?? 'This';
        if ($vatsim->isEmpty()) {
            return null; // an endorsement-only training: the endorsement rules above apply
        }

        $who = self::whoProblem($type, $current, $member, $active);
        if ($who !== null) {
            return $who;
        }

        // Which ratings this type may train for this member.
        $allowed = self::allowedRatings($type, $current);
        if ($allowed === []) {
            return $name . ' training is not possible for a ' . $current->name . '.';
        }
        if ($vatsim->contains(fn ($r) => ! in_array($r->vatsim_rating, $allowed, true))) {
            return $name . ' training for a ' . $current->name . ' is for ' . implode(' or ', array_map(fn ($v) => $v->name, $allowed)) . ' only.';
        }

        if ($type === self::FAMILIARISATION && ($covered = self::visitingCovers($user)) && $vatsim->every(fn ($r) => $covered->isGreaterThanOrEqual($r->vatsim_rating))) {
            return 'The member already has a visiting endorsement up to ' . $covered->name . '. Familiarisation is only for a rating above it.';
        }

        return null;
    }

    /** Whether this member may have this type at all, whatever the rating; the reason when not. */
    public static function whoProblem(int $type, VatsimRating $current, bool $member, bool $active): ?string
    {
        return match ($type) {
            self::STANDARD => ! $member ? 'Standard training is for VATSSA members. A controller from another division gets a Familiarisation training.'
                : ($current->isGreaterThan(VatsimRating::OBS) && ! $active ? 'The member is not active on the roster. Standard training from S1 up needs an active controller; an inactive one gets a Refresh training first.' : null),
            self::FAST_TRACK => ! $member ? 'Fast-track training is for VATSSA members.' : null,
            self::REFRESH => ! $member ? 'Refresh training is for VATSSA members. A controller from another division gets a Familiarisation training.'
                : ($current === VatsimRating::OBS ? 'There is nothing to refresh: the member has no controller rating.'
                : ($active ? 'The member is active on the roster, so a Refresh training is not needed.' : null)),
            self::FAMILIARISATION => $member ? 'Familiarisation is for controllers from another division. A VATSSA member gets Standard or Refresh training.'
                : ($current->isLessThan(VatsimRating::S3) ? 'Familiarisation needs an S3 rating or higher.' : null),
            self::TRANSFER => $active ? 'The member is active on the roster, so a Transfer training is not needed.' : null,
            default => null,
        };
    }

    /**
     * Every type with whether it is possible for this member, the VATSIM rating it would
     * train, and why not. For the forms.
     *
     * @return array<int, array{ok: bool, rating: ?string, why: ?string}>
     */
    public static function options(User $user): array
    {
        $current = self::current($user);
        $out = [];
        foreach ([self::STANDARD, self::FAST_TRACK, self::REFRESH, self::FAMILIARISATION, self::TRANSFER] as $type) {
            $allowed = in_array($current, [VatsimRating::SUS, VatsimRating::INA], true) ? [] : self::allowedRatings($type, $current);
            $ratings = Rating::whereIn('vatsim_rating', array_map(fn ($v) => $v->value, $allowed))->orderBy('id')->get()->unique(fn ($r) => $r->vatsim_rating->value)->sortBy(fn ($r) => $r->vatsim_rating->value)->values();
            $why = in_array($current, [VatsimRating::SUS, VatsimRating::INA], true)
                ? self::problem($user, $type, collect())
                : (self::whoProblem($type, $current, $user->isMember(), (bool) $user->isAtcActive())
                    ?? ($ratings->isEmpty() ? self::TYPE_NAMES[$type] . ' training is not possible for a ' . $current->name . '.' : self::problem($user, $type, $ratings->take(1))));
            $out[$type] = ['ok' => $why === null, 'rating' => $ratings->pluck('name')->implode(' or ') ?: null, 'why' => $why];
        }

        return $out;
    }

    /**
     * The VATSIM ratings a type may train for a member holding $current (Daniël, 3 Dec). VATSSA trains S1 to C1.
     *
     * @return array<int, VatsimRating>
     */
    public static function allowedRatings(int $type, VatsimRating $current): array
    {
        $all = [VatsimRating::S1, VatsimRating::S2, VatsimRating::S3, VatsimRating::C1];
        $staff = $current->isGreaterThanOrEqual(VatsimRating::I1); // I1, I3, SUP, ADM

        return match ($type) {
            self::STANDARD => $staff ? $all : match ($current) {
                VatsimRating::OBS => [VatsimRating::S1], VatsimRating::S1 => [VatsimRating::S2],
                VatsimRating::S2 => [VatsimRating::S3], VatsimRating::S3 => [VatsimRating::C1], default => [],
            },
            self::REFRESH => $staff ? $all : match ($current) {
                VatsimRating::S1, VatsimRating::S2, VatsimRating::S3, VatsimRating::C1 => [$current], VatsimRating::C3 => [VatsimRating::C1], default => [],
            },
            self::FAMILIARISATION => $staff ? [VatsimRating::S3, VatsimRating::C1] : match ($current) {
                VatsimRating::S3 => [VatsimRating::S3], VatsimRating::C1, VatsimRating::C3 => [VatsimRating::C1], default => [],
            },
            self::FAST_TRACK, self::TRANSFER => $all,
            default => [],
        };
    }

    /**
     * The highest rating a valid visiting endorsement of this member covers, or null.
     */
    public static function visitingCovers(User $user): ?VatsimRating
    {
        return $user->endorsements()->where('type', 'VISITING')->where('revoked', false)->where('expired', false)->with('ratings')->get()
            ->flatMap(fn ($e) => $e->ratings)->filter(fn ($r) => $r->vatsim_rating !== null)
            ->map(fn ($r) => $r->vatsim_rating)->sortByDesc(fn ($v) => $v->value)->first();
    }

    /**
     * The hour requirement on the member's current rating for these ratings in this area (the same
     * rule upstream applies to a student's own application). Null when met or not set; the message
     * otherwise. VATSIM is asked once an hour per member.
     *
     * @param  Collection<int, Rating>  $ratings
     */
    public static function hoursProblem(User $user, Collection $ratings, int $areaId): ?string
    {
        $required = (float) DB::table('area_rating')->where('area_id', $areaId)->whereIn('rating_id', $ratings->pluck('id'))->max('hour_requirement');
        if ($required <= 0) {
            return null;
        }

        $hours = Cache::remember('vatssa-vatsim-hours-' . $user->id, 3600, function () use ($user) {
            // VATSIM's limit is shared by the whole server: while it has asked CC to wait, do not call.
            $facts = app(VatssaVatsimFacts::class);
            if ($facts->held()) {
                return null;
            }
            try {
                $response = Http::timeout(8)->get('https://api.vatsim.net/v2/members/' . $user->id . '/stats');
            } catch (\Throwable) {
                return null;
            }
            $facts->noteWait($response);
            if ($response->status() === 404) {
                return [];
            }

            return $response->successful() ? (array) $response->json() : null;
        });
        if ($hours === null) {
            // VATSIM unreachable: never block on an outage. The creation goes through and the timeline says the hours were not checked.
            Cache::forget('vatssa-vatsim-hours-' . $user->id);
            VatssaTheoryStage::$pendingHoursOverride ??= ['by' => Auth::id(), 'text' => 'Created without checking hours: VATSIM could not be reached.'];

            return null;
        }
        $have = (float) ($hours[strtolower(self::current($user)->name)] ?? 0);

        return $have >= $required ? null
            : 'The member has ' . round($have, 1) . ' hours on ' . self::current($user)->name . '; this training needs ' . $required . '. Use the hour override to create it anyway.';
    }

    /** The member's VATSIM rating (OBS when unknown). */
    public static function current(User $user): VatsimRating
    {
        return $user->rating instanceof VatsimRating ? $user->rating : (VatsimRating::tryFrom((int) $user->rating) ?? VatsimRating::OBS);
    }

    /**
     * The rating a Refresh, Familiarisation or Transfer trains: the current one, or C1 for anyone
     * above it (C3, instructors, supervisors, administrators), since VATSSA trains up to C1.
     */
    public static function trainable(User $user): VatsimRating
    {
        $current = self::current($user);

        return $current->isGreaterThan(VatsimRating::C1) ? VatsimRating::C1 : $current;
    }
}
