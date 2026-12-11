<?php

namespace App\Http\Controllers;

use App\Models\VatssaStaffAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: the Discord bot claims staff alerts, posts them, and reports back.
 * A claimed alert is leased for two minutes; one not reported comes back.
 */
class VatssaStaffAlertController extends Controller
{
    public function claim(Request $request): JsonResponse
    {
        $limit = min(10, max(1, (int) $request->input('limit', 10)));

        $alerts = DB::transaction(function () use ($limit) {
            $rows = VatssaStaffAlert::where(fn ($q) => $q->where('state', 'pending')
                ->orWhere(fn ($q) => $q->where('state', 'leased')->where('lease_until', '<', now())))
                ->where('attempts', '<', 5)
                ->orderBy('id')->limit($limit)->lockForUpdate()->get();

            foreach ($rows as $row) {
                $row->forceFill(['state' => 'leased', 'lease_until' => now()->addMinutes(2), 'attempts' => $row->attempts + 1])->save();
            }

            return $rows;
        });

        return response()->json(['alerts' => $alerts->map(fn (VatssaStaffAlert $a) => [
            'id' => $a->id, 'kind' => $a->kind, 'message' => $a->message, 'created_at' => $a->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function result(Request $request, VatssaStaffAlert $alert): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:sent,failed', 'detail' => 'nullable|string|max:255']);
        $alert->forceFill([
            'state' => $data['status'] === 'sent' ? 'sent' : ($alert->attempts >= 5 ? 'failed' : 'pending'),
            'detail' => $data['detail'] ?? null,
            'sent_at' => $data['status'] === 'sent' ? now() : null,
            'lease_until' => null,
        ])->save();

        return response()->json(['status' => 'ok']);
    }
}
