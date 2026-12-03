<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * VATSSA: which training a member can have (Daniël, 27 Nov). Checked on apply, on staff
 * create and on edit while VATSSA_THEORY_STAGE is on, and used by the forms to offer only
 * what is possible.
 *
 * - Standard / Fast-track: VATSSA members, a rating above the current one, and active on the
 *   roster unless the training is for S1.
 * - Refresh: the current rating only, for a VATSSA member who is not active on the roster.
 * - Familiarisation: the current rating only, for a controller from another division.
 * - Transfer: the current rating only, for a controller whose division is now VATSSA.
 * - FSS endorsement: a C1 or higher who is active on the roster (any division).
 */
class VatssaTrainingRules
{
    public const STANDARD = 1;

    public const REFRESH = 2;

    public const TRANSFER = 3;

    public const FAST_TRACK = 4;

    public const FAMILIARISATION = 5;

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
        return VatssaPipelines::inTraining($training) && $training->mentors->isNotEmpty()
            && ! self::mentorFinishes($training) && VatssaPipelines::of($training) !== 'S1';
    }

    /**
     * Why this training is not possible, or null when it is.
     *
     * @param  Collection<int, Rating>  $ratings
     */
    public static function problem(User $user, int $type, Collection $ratings, ?int $areaId = null): ?string
    {
        $current = self::current($user);
        $trainable = self::trainable($user);
        $vatsim = $ratings->filter(fn ($r) => $r->vatsim_rating !== null);
        $endorsements = $ratings->filter(fn ($r) => $r->vatsim_rating === null);
        $member = $user->isMember();
        $active = (bool) $user->isAtcActive();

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

        $onlyCurrent = fn (string $kind) => $vatsim->count() === 1 && $vatsim->first()->vatsim_rating === $trainable
            ? null
            : $kind . ' training is for ' . $trainable->name . ' only' . ($trainable !== $current ? ' (the member holds ' . $current->name . '; VATSSA trains up to C1)' : ', the member\'s current rating') . '.';

        switch ($type) {
            case self::STANDARD:
            case self::FAST_TRACK:
                if ($vatsim->isEmpty()) {
                    return null; // an endorsement-only training: the endorsement rules above apply
                }
                if (! $member) {
                    return 'Standard training is for VATSSA members. A controller from another division gets a Familiarisation training.';
                }
                if ($vatsim->contains(fn ($r) => $r->vatsim_rating->isGreaterThan(VatsimRating::C1))) {
                    return 'VATSSA trains up to C1.';
                }
                if ($vatsim->contains(fn ($r) => ! $r->vatsim_rating->isGreaterThan($current))) {
                    return 'Standard training is for a rating above the member\'s current ' . $current->name . '. For the current rating use Refresh.';
                }
                if (! $vatsim->every(fn ($r) => $r->vatsim_rating === VatsimRating::S1) && ! $active) {
                    return 'The member is not active on the roster. Above S1, Standard training needs an active controller; an inactive one gets a Refresh training first.';
                }

                return null;

            case self::REFRESH:
                if (! $member) {
                    return 'Refresh training is for VATSSA members. A controller from another division gets a Familiarisation training.';
                }
                if (! $current->isGreaterThanOrEqual(VatsimRating::S1)) {
                    return 'There is nothing to refresh: the member has no controller rating.';
                }
                if ($active) {
                    return 'The member is active on the roster, so a Refresh training is not needed.';
                }

                return $onlyCurrent('Refresh');

            case self::FAMILIARISATION:
                if ($member) {
                    return 'Familiarisation is for controllers from another division. A VATSSA member gets Standard or Refresh training.';
                }
                if (! $current->isGreaterThanOrEqual(VatsimRating::S1)) {
                    return 'Familiarisation needs a controller rating.';
                }
                if ($vatsim->isNotEmpty() && ($covered = self::visitingCovers($user)) && $covered->isGreaterThanOrEqual($vatsim->first()->vatsim_rating)) {
                    return 'The member already has a visiting endorsement up to ' . $covered->name . '. Familiarisation is only for a rating above it.';
                }

                return $onlyCurrent('Familiarisation');

            case self::TRANSFER:
                if (! $member) {
                    return 'Transfer training is for controllers who have transferred to VATSSA; this member\'s division is not VATSSA yet.';
                }
                if (! $current->isGreaterThanOrEqual(VatsimRating::S1)) {
                    return 'Transfer training needs a controller rating.';
                }

                return $onlyCurrent('Transfer');
        }

        return null;
    }

    /**
     * Every type with whether it is possible for this member, the VATSIM rating it would
     * train, and why not. For the forms.
     *
     * @return array<int, array{ok: bool, rating: ?string, why: ?string}>
     */
    public static function options(User $user): array
    {
        $ratingFor = fn (VatsimRating $v) => Rating::where('vatsim_rating', $v->value)->first();
        $current = self::current($user);
        $next = $current->isLessThan(VatsimRating::C1)
            ? collect(VatsimRating::cases())->first(fn ($v) => $v->value > $current->value && $v->value >= VatsimRating::S1->value)
            : null;
        $nextRating = $next ? $ratingFor($next) : null;
        $currentRating = self::trainable($user)->isGreaterThanOrEqual(VatsimRating::S1) ? $ratingFor(self::trainable($user)) : null;

        $out = [];
        foreach ([self::STANDARD => $nextRating, self::FAST_TRACK => $nextRating, self::REFRESH => $currentRating, self::FAMILIARISATION => $currentRating, self::TRANSFER => $currentRating] as $type => $rating) {
            $why = $rating ? self::problem($user, $type, collect([$rating]))
                : (in_array($type, [self::STANDARD, self::FAST_TRACK], true) ? 'The member already holds ' . $current->name . '; VATSSA trains up to C1.' : 'The member has no controller rating.');
            $out[$type] = ['ok' => $why === null, 'rating' => $rating?->name, 'why' => $why];
        }

        return $out;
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
