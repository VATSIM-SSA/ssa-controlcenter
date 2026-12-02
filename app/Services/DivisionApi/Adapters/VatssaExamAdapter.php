<?php

namespace App\Services\DivisionApi\Adapters;

use App\Contracts\DivisionApiContract;
use App\Helpers\TrainingStatus;
use App\Models\Rating;
use App\Models\Training;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

/**
 * VATSSA: answers the Division API's exam questions from VATSSA's own theory results,
 * and passes every other call to the adapter it wraps (the no-op one in production).
 *
 * Bound in VatssaServiceProvider with extend(), so it applies whatever
 * divisionApiEnabled says: nothing reaches VATEUD or VATSIM, and upstream's solo
 * check ("has passed the theory exam") becomes real.
 */
class VatssaExamAdapter extends NoOpAdapter implements DivisionApiContract
{
    public function __construct(private DivisionApiContract $inner) {}

    /**
     * Anything the contract does not name (getName, ...) goes to the wrapped adapter.
     */
    public function __call($method, $arguments)
    {
        return $this->inner->{$method}(...$arguments);
    }

    public function userHasPassedTheoryExam($user, $rating)
    {
        if (! VatssaTheoryStage::on()) {
            return $this->inner->userHasPassedTheoryExam($user, $rating);
        }

        $training = Training::where('user_id', $user->id)->where('status', '>=', TrainingStatus::IN_QUEUE->value)->latest('id')->first();
        if ($training && VatssaTrainingMeta::peek($training)->theoryDone()) {
            return true;
        }

        return $rating instanceof Rating && app(VatssaTheory::class)->hasPassed((int) $user->id, (int) $rating->id);
    }

    /**
     * In the shape upstream's "Division exams" profile card reads.
     */
    public function getUserExams($user)
    {
        $results = VatssaTheoryResult::where('user_id', $user->id)->orderByDesc('finished_at')->get()->map(fn (VatssaTheoryResult $r) => [
            'flag_exam_type' => $r->rating_id,
            'passed' => $r->passed,
            'score' => $r->source === 'override' ? 'n/a (override)' : rtrim(rtrim(number_format((float) $r->score_percent, 2), '0'), '.'),
            'created_at' => ($r->finished_at ?? $r->created_at)->toIso8601String(),
        ])->values()->all();

        return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['data' => ['results' => $results]])));
    }

    public function getUserExamRating($type)
    {
        return Rating::find((int) $type)?->name ?? 'Unknown';
    }

    public function assignTheoryExam($user, $rating, $requesterId)
    {
        return null;
    }

    public function getExamLink()
    {
        return false;
    }

    public function assignMentor($user, $requesterId)
    {
        return $this->inner->assignMentor($user, $requesterId);
    }

    public function removeMentor($user, $requesterId)
    {
        return $this->inner->removeMentor($user, $requesterId);
    }

    public function assignExaminer($user, $rating, $requesterId)
    {
        return $this->inner->assignExaminer($user, $rating, $requesterId);
    }

    public function removeExaminer($user, $endorsement, $requesterId)
    {
        return $this->inner->removeExaminer($user, $endorsement, $requesterId);
    }

    public function getTierEndorsements($tier)
    {
        return $this->inner->getTierEndorsements($tier);
    }

    public function assignTierEndorsement($user, $rating, $requesterId)
    {
        return $this->inner->assignTierEndorsement($user, $rating, $requesterId);
    }

    public function revokeTierEndorsement($tier, $userId, $endorsementName)
    {
        return $this->inner->revokeTierEndorsement($tier, $userId, $endorsementName);
    }

    public function assignSoloEndorsement($user, $position, $requesterId, $expireAt = null)
    {
        return $this->inner->assignSoloEndorsement($user, $position, $requesterId, $expireAt);
    }

    public function revokeSoloEndorsement($endorsement)
    {
        return $this->inner->revokeSoloEndorsement($endorsement);
    }

    public function uploadExamResults($studentId, $examinerId, $pass, $positionName, $filePath)
    {
        return $this->inner->uploadExamResults($studentId, $examinerId, $pass, $positionName, $filePath);
    }

    public function requestRatingUpgrade($user, $rating, $requesterId)
    {
        return $this->inner->requestRatingUpgrade($user, $rating, $requesterId);
    }

    public function getRoster()
    {
        return $this->inner->getRoster();
    }

    public function assignRosterUser($userId)
    {
        return $this->inner->assignRosterUser($userId);
    }

    public function removeRosterUser($userId)
    {
        return $this->inner->removeRosterUser($userId);
    }
}
