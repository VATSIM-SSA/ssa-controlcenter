<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use App\Mail\VatssaTerminalOutcomeMail;
use App\Models\User;
use App\Models\VatssaTerminalComment;
use App\Models\VatssaTerminalQuery;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * VATSSA: the Terminal log (decided 11 Dec 2026, decisions/log.md).
 *
 * Every VATSIM terminal profile opened is one query. Actions done while it was open hang off
 * it. A transfer in is a query with one decision: approve means the email and disciplinary
 * checks passed and the transfer was done. A request from outside EMEA is denied, referred to
 * myVATSIM and marked opened in error. Only verdicts are stored, never terminal data, and the
 * member's email address is used to send the outcome and then dropped.
 */
class VatssaTerminal
{
    public const REASONS = [
        'rating_update' => 'Rating update',
        'transfer_in' => 'Transfer in',
        'visiting' => 'Visiting check',
        'staff_check' => 'Staff check',
        'other' => 'Other',
    ];

    public const DECISIONS = [
        'transfer_in' => ['approved' => 'Approved', 'denied' => 'Denied'],
        'visiting' => ['accepted' => 'Accepted', 'not_accepted' => 'Not accepted'],
    ];

    public const DENY_REASONS = [
        'not_emea' => 'Not from EMEA / region transfer',
        'email_mismatch' => 'Email does not match',
        'disciplinary' => 'Disciplinary history',
        'other' => 'Other',
    ];

    /**
     * What a profile open can do. `used` false: VATSSA does not normally do it, so it is shown
     * greyed out and needs a note. `fields`: what the form asks for besides the note.
     */
    public const ACTIONS = [
        'comment' => ['label' => 'Comment added', 'used' => true, 'fields' => ['comment_code']],
        'rating_change' => ['label' => 'Rating changed', 'used' => true, 'fields' => ['from', 'to', 'fast_track', 'requested_by']],
        'division_change' => ['label' => 'Division changed', 'used' => true, 'fields' => ['from', 'to']],
        'referred_membership' => ['label' => 'Referred to Membership', 'used' => true, 'fields' => []],
        'other' => ['label' => 'Other', 'used' => true, 'fields' => []],
        'subdivision_change' => ['label' => 'Subdivision changed', 'used' => false, 'fields' => ['from', 'to']],
        'referred_pilot_training' => ['label' => 'Referred to Pilot Training', 'used' => false, 'fields' => []],
        'dupe_check' => ['label' => 'Dupe check', 'used' => false, 'fields' => []],
    ];

    /** The paragraph each deny reason puts into the unsuccessful email. */
    public const DENY_EMAIL_TEXT = [
        'not_emea' => 'Transfers from outside the EMEA region are handled by VATSIM. Please submit your request through myVATSIM: https://my.vatsim.net',
        'email_mismatch' => 'Your request did not come from the email address on your VATSIM account. Please send it again from that address.',
        'disciplinary' => 'Your request does not meet the requirements of the VATSIM Transfer and Visiting Controller Policy.',
    ];

    public const REGION = 'EMEA';

    /**
     * The preset comment the form suggests. Rating changes are keyed "FROM>TO", fast track
     * "FT:FROM>TO". A suggestion is only made while that preset is active.
     */
    public const SUGGESTED_COMMENTS = [
        'rating' => [
            'OBS>S1' => 'SSA-VT-001', 'S1>S2' => 'SSA-VT-003', 'S2>S3' => 'SSA-VT-004', 'S3>C1' => 'SSA-VT-005',
            'FT:OBS>S1' => 'SSA-VT-006', 'FT:S1>S2' => 'SSA-VT-007', 'FT:S2>S3' => 'SSA-VT-008',
            'C1>I1' => 'SSA-VT-010', 'C1>C3' => 'SSA-VT-011', 'I1>I3' => 'SSA-VT-012', 'I1>C1' => 'SSA-VT-002', 'I3>C3' => 'SSA-VT-015',
        ],
        'visiting' => 'SSA-VT-013',
        'staff_check' => 'SSA-VT-014',
        'transfer_denied_disciplinary' => 'SSA-VT-009',
        'transfer_denied' => 'SSA-VT-016',
    ];

    /**
     * @return array<int, string>
     */
    public static function ratings(): array
    {
        return array_map(fn (VatsimRating $rating) => $rating->name, VatsimRating::cases());
    }

    /**
     * Check the form, apply the rules, and save the query with its actions.
     *
     * @param  array<string, mixed>  $input
     * @return array{query: VatssaTerminalQuery, email: string|null}
     */
    public function store(array $input, User $opener): array
    {
        $owner = (string) config('app.owner_code');
        $data = Validator::make($input, [
            'cid' => 'required|integer|between:800000,99999999',
            'member_name' => 'nullable|string|max:120',
            'reason' => ['required', Rule::in(array_keys(self::REASONS))],
            'reason_other' => 'required_if:reason,other|nullable|string|max:255',
            'opened_in_error' => 'boolean',
            'opened_at' => 'nullable|date|before_or_equal:now',
            'notes' => 'nullable|string|max:5000',
            'previous_region' => 'required_if:reason,transfer_in|nullable|string|max:8',
            'previous_division' => 'required_if:reason,transfer_in|nullable|string|max:10',
            'previous_subdivision' => 'nullable|string|max:10',
            'decision' => 'nullable|string',
            'deny_reason' => 'nullable|string',
            'deny_other' => 'nullable|string|max:500',
            'send_email' => 'boolean',
            'email' => 'nullable|email|max:255',
            'actions' => 'nullable|array',
        ], [
            'reason_other.required_if' => 'Say why the profile was opened.',
        ])->validate();

        $reason = $data['reason'];
        $errors = [];
        $query = [
            'cid' => (int) $data['cid'],
            'member_name' => trim((string) ($data['member_name'] ?? '')) ?: User::find((int) $data['cid'])?->name,
            'reason' => $reason,
            'reason_other' => $reason === 'other' ? trim((string) $data['reason_other']) : null,
            'opened_in_error' => (bool) ($data['opened_in_error'] ?? false),
            'notes' => $data['notes'] ?? null,
            'opened_by' => $opener->id,
            'opened_at' => isset($data['opened_at']) ? Carbon::parse($data['opened_at']) : now(),
            'source' => 'cc',
            'decision' => null, 'deny_reason' => null, 'deny_other' => null,
            'previous_region' => null, 'previous_division' => null, 'previous_subdivision' => null,
        ];

        if ($reason === 'transfer_in') {
            $query['previous_region'] = strtoupper(trim((string) $data['previous_region']));
            $query['previous_division'] = strtoupper(trim((string) $data['previous_division']));
            $query['previous_subdivision'] = isset($data['previous_subdivision']) && trim($data['previous_subdivision']) !== '' ? strtoupper(trim($data['previous_subdivision'])) : null;

            if ($query['previous_region'] !== self::REGION) {
                // Not ours to decide: denied, referred to myVATSIM, and the open was a mistake.
                $query['decision'] = 'denied';
                $query['deny_reason'] = 'not_emea';
                $query['opened_in_error'] = true;
            } else {
                $query['decision'] = $data['decision'] ?? null;
                if (! array_key_exists((string) $query['decision'], self::DECISIONS['transfer_in'])) {
                    $errors['decision'] = 'Approve or deny the transfer.';
                } elseif ($query['decision'] === 'denied') {
                    $query['deny_reason'] = $data['deny_reason'] ?? null;
                    if (! array_key_exists((string) $query['deny_reason'], self::DENY_REASONS)) {
                        $errors['deny_reason'] = 'Say why the transfer was denied.';
                    } elseif ($query['deny_reason'] === 'other') {
                        $query['deny_other'] = trim((string) ($data['deny_other'] ?? '')) ?: null;
                        if ($query['deny_other'] === null) {
                            $errors['deny_other'] = 'Write the reason. It goes into the email to the member.';
                        }
                    }
                }
            }
        } elseif ($reason === 'visiting') {
            $query['decision'] = $data['decision'] ?? null;
            if (! array_key_exists((string) $query['decision'], self::DECISIONS['visiting'])) {
                $errors['decision'] = 'Say whether the visiting request is accepted.';
            }
        }

        $actions = $this->actions($data['actions'] ?? [], $errors);

        // An approved transfer is done in the terminal: the division change is part of it.
        if ($reason === 'transfer_in' && $query['decision'] === 'approved' && ! isset($actions['division_change'])) {
            $actions['division_change'] = ['type' => 'division_change', 'from_value' => $query['previous_division'], 'to_value' => $owner];
        }

        $email = null;
        if ($reason === 'transfer_in' && ($data['send_email'] ?? false)) {
            $email = $data['email'] ?? null;
            if (! $email) {
                $errors['email'] = 'Give the address the request came from, or untick Send the outcome email.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $saved = DB::transaction(function () use ($query, $actions) {
            $row = VatssaTerminalQuery::create($query);
            foreach ($actions as $action) {
                $row->actions()->create($action);
            }

            return $row;
        });

        return ['query' => $saved, 'email' => $email];
    }

    /**
     * The ticked actions, checked. Ones VATSSA does not normally use need a note.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @return array<string, array<string, mixed>>
     */
    private function actions(array $input, array &$errors): array
    {
        $ratings = self::ratings();
        $out = [];
        foreach (self::ACTIONS as $type => $spec) {
            $row = $input[$type] ?? null;
            if (! is_array($row) || ! filter_var($row['on'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }
            $note = trim((string) ($row['note'] ?? '')) ?: null;
            $action = ['type' => $type, 'note' => $note === null ? null : mb_substr($note, 0, 500)];
            $key = "actions.{$type}";

            if (! $spec['used'] && $note === null) {
                $errors["{$key}.note"] = "{$spec['label']} is not normally used: add a note saying why.";
            }
            if ($type === 'other' && $note === null) {
                $errors["{$key}.note"] = 'Say what was done.';
            }
            if (in_array('comment_code', $spec['fields'], true)) {
                // A preset is kept by its code. Words that are not exactly a preset's are kept as
                // written, so the log shows what really went into the terminal.
                $code = (string) ($row['comment_code'] ?? '');
                $text = trim((string) ($row['comment_text'] ?? ''));
                $preset = $code === '' || $code === 'other' ? null : VatssaTerminalComment::whereKey($code)->where('active', true)->first();
                $action['comment_code'] = null;
                $action['comment_text'] = null;
                if ($preset && ($text === '' || $text === trim($preset->text))) {
                    $action['comment_code'] = $preset->code;
                } elseif ($text !== '') {
                    $action['comment_text'] = mb_substr($text, 0, 1000);
                } elseif ($code !== '' && $code !== 'other') {
                    $errors["{$key}.comment_code"] = 'Pick the comment that was added.';
                } else {
                    $errors["{$key}.comment_text"] = 'Pick a preset or write the comment you added.';
                }
            }
            if (in_array('from', $spec['fields'], true)) {
                $from = strtoupper(trim((string) ($row['from'] ?? '')));
                $to = strtoupper(trim((string) ($row['to'] ?? '')));
                if ($type === 'rating_change') {
                    if (! in_array($from, $ratings, true) || ! in_array($to, $ratings, true) || $from === $to) {
                        $errors["{$key}.to"] = 'Pick the rating before and after; they must differ.';
                    }
                } elseif ($from === '' || $to === '' || strlen($from) > 20 || strlen($to) > 20 || $from === $to) {
                    $errors["{$key}.to"] = 'Give the value before and after; they must differ.';
                }
                $action['from_value'] = $from;
                $action['to_value'] = $to;
            }
            if (in_array('fast_track', $spec['fields'], true)) {
                $action['fast_track'] = filter_var($row['fast_track'] ?? false, FILTER_VALIDATE_BOOL);
                $requested = trim((string) ($row['requested_by'] ?? ''));
                if ($requested !== '' && (! ctype_digit($requested) || (int) $requested < 800000 || (int) $requested > 99999999)) {
                    $errors["{$key}.requested_by"] = 'Requested by is a VATSIM ID.';
                }
                $action['requested_by'] = $requested === '' ? null : (int) $requested;
            }
            $out[$type] = $action;
        }

        return $out;
    }

    /**
     * Email the member the outcome of a transfer in. Returns false if it could not be sent;
     * the query is kept either way.
     */
    public function sendOutcome(VatssaTerminalQuery $query, string $email, VatssaMessageTemplates $templates): bool
    {
        if ($query->reason !== 'transfer_in' || $query->decision === null) {
            return false;
        }
        $successful = $query->decision === 'approved';
        $reasonText = $successful ? '' : ($query->deny_reason === 'other' ? (string) $query->deny_other : self::DENY_EMAIL_TEXT[$query->deny_reason] ?? '');
        $rendered = $templates->render($successful ? 'terminal_transfer_successful' : 'terminal_transfer_unsuccessful', [
            'first_name' => self::firstName($query->member_name) ?? '',
            'reason' => $reasonText,
            'website_link' => (string) config('vatssa.terminal.website_url'),
            'training_link' => route('training.apply'),
            'discord_link' => (string) (config('vatssa.terminal.discord_url') ?: config('vatssa.terminal.website_url')),
        ]);

        try {
            $mail = new VatssaTerminalOutcomeMail($rendered['subject'], self::firstName($query->member_name), $rendered['lines']);
            $replyTo = config('vatssa.terminal.reply_to');
            if ($replyTo) {
                $mail->replyTo($replyTo);
            }
            Mail::to($email)->send($mail);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        $query->forceFill(['email_sent_at' => now()])->save();

        return true;
    }

    /**
     * The member's first name, when CC knows them. Null: the email says "Hello,".
     */
    public static function firstName(?string $name): ?string
    {
        $first = Arr::first(preg_split('/\s+/', trim((string) $name)) ?: []);

        return $first ? mb_convert_case($first, MB_CASE_TITLE) : null;
    }

    /**
     * A short label for a query's decision, for lists.
     */
    public static function decisionLabel(VatssaTerminalQuery $query): ?string
    {
        return $query->decision ? (self::DECISIONS[$query->reason][$query->decision] ?? $query->decision) : null;
    }
}
