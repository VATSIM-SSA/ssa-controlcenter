<?php

namespace App\Services;

use App\Models\VatssaStaffAlert;

/**
 * VATSSA: queue a message for the staff alerts channel. CC never calls the bot;
 * the bot claims alerts (POST /api/vatssa/staff-alerts/claim) and posts them,
 * pinging the staff role.
 */
class VatssaStaffAlerts
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function raise(string $kind, string $message, array $payload = []): VatssaStaffAlert
    {
        return VatssaStaffAlert::create(['kind' => $kind, 'message' => mb_substr($message, 0, 1500), 'payload' => $payload, 'state' => 'pending']);
    }
}
