<?php

namespace App\Http\Controllers;

use App\Jobs\VatssaTheoryJob;
use App\Services\VatssaTheoryFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * VATSSA: what the local_vatssa Moodle plugin pushes. Both calls are safe to repeat.
 */
class VatssaMoodlePushController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['cid' => 'required|integer|min:1', 'moodle_user_id' => 'required|integer|min:1']);
        VatssaTheoryJob::dispatch('login', (int) $data['cid']);

        return response()->json(['status' => 'queued']);
    }

    public function attempt(Request $request, VatssaTheoryFlow $flow): JsonResponse
    {
        $data = $request->validate([
            'cid' => 'required|integer|min:1',
            'moodle_user_id' => 'required|integer|min:1',
            'quiz_id' => 'required|integer|min:1',
            'attempt_id' => 'required|integer|min:1',
            'attempt_number' => 'required|integer|min:1',
            'score_percent' => 'nullable|numeric|between:0,100',
            'passed' => 'required|boolean',
            'finished_at' => 'required|date',
            // A teacher deleted the attempt in Moodle.
            'deleted' => 'sometimes|boolean',
        ]);

        $result = $flow->recordAttempt((int) $data['cid'], (int) $data['quiz_id'], $data);

        return response()->json(['status' => $result ? 'recorded' : 'ignored']);
    }
}
