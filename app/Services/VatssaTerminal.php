<?php

namespace App\Services;

use App\Helpers\VatsimRating;
use App\Mail\VatssaTerminalOutcomeMail;
use App\Models\User;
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
        'rating_update' => 'Rating upgrade',
        'transfer_in' => 'Transfer request',
        'visiting' => 'Visiting request',
        'staff_check' => 'Staff eligibility check',
        'other' => 'Other',
    ];

    public const DECISIONS = [
        'transfer_in' => ['approved' => 'Accepted', 'denied' => 'Denied'],
        'visiting' => ['accepted' => 'Accepted', 'not_accepted' => 'Denied'],
    ];

    /** Why a request was denied, per reason. */
    public const DENY_REASONS = [
        'not_emea' => 'Region transfer (outside EMEA)',
        'email_mismatch' => 'Email does not match the account',
        'disciplinary' => 'Disciplinary history',
        'other' => 'Other',
    ];

    public const VISIT_DENY_REASONS = [
        'disciplinary' => 'Disciplinary history',
        'other' => 'Other',
    ];

    /**
     * What can be recorded as done in the terminal. The reason's own change (the rating, the
     * division) and the comment are recorded from their own fields; the rest are further actions
     * added by hand. `used` false: VATSSA does not normally do it, so it needs a note.
     */
    public const ACTIONS = [
        'comment' => ['label' => 'Comment added', 'used' => true, 'fields' => []],
        'rating_change' => ['label' => 'Rating changed', 'used' => true, 'fields' => ['from', 'to']],
        'division_change' => ['label' => 'Division changed', 'used' => true, 'fields' => ['division']],
        'referred_membership' => ['label' => 'Referred to Membership', 'used' => true, 'fields' => []],
        'other' => ['label' => 'Other', 'used' => true, 'fields' => []],
        'referred_pilot_training' => ['label' => 'Referred to Pilot Training', 'used' => false, 'fields' => []],
        'dupe_check' => ['label' => 'Dupe check', 'used' => false, 'fields' => []],
    ];

    /** Actions that only come from "Add further actions". */
    public const FURTHER_ACTIONS = ['rating_change', 'division_change', 'referred_membership', 'other', 'referred_pilot_training', 'dupe_check'];

    /** How each further action reads in the terminal comment; its "why" follows. */
    private const ACTION_COMMENT = [
        'rating_change' => 'Rating changed from {from} to {to}',
        'division_change' => 'Division changed from {from} to {to}',
        'referred_membership' => 'Referred to VATSIM Membership',
        'referred_pilot_training' => 'Referred to the Pilot Training Department',
        'dupe_check' => 'Dupe check run',
        'other' => '',
    ];

    /** The paragraph each deny reason puts into the unsuccessful email. */
    public const DENY_EMAIL_TEXT = [
        'not_emea' => 'Transfers from outside the EMEA region are handled by VATSIM. Please submit your request through myVATSIM: https://my.vatsim.net',
        'email_mismatch' => 'Your request did not come from the email address on your VATSIM account. Please send it again from that address.',
        'disciplinary' => 'Your request does not meet the requirements of the VATSIM Transfer and Visiting Controller Policy.',
    ];

    public const REGION = 'EMEA';

    /** Every terminal comment starts with this. */
    public const COMMENT_PREFIX = 'SSA - ';

    /** Ratings a member trains for; a move up between two of these is a normal upgrade. */
    private const TRAINED = ['OBS', 'S1', 'S2', 'S3', 'C1'];

    /** Why a request was denied, as the terminal comment says it. Read by VATSIM Membership, who cannot see CC. */
    private const DENY_COMMENT = [
        'not_emea' => 'the request is a region transfer and must be made through myVATSIM',
        'disciplinary' => 'disciplinary history in the last 12 months (TVCP 5.4)',
        'email_mismatch' => 'the request did not come from the email address on the account',
    ];

    /**
     * The comment to add in the terminal, written from what the form says. The operator can
     * change the words before copying it; the log keeps the words added.
     *
     * @param  array<string, mixed>  $input  the form, as posted
     */
    public static function draftComment(array $input): string
    {
        if (filter_var($input['opened_in_error'] ?? false, FILTER_VALIDATE_BOOL)) {
            return self::COMMENT_PREFIX . 'Profile viewed in error.';
        }
        $reason = (string) ($input['reason'] ?? '');
        $rating = is_array($input['rating'] ?? null) ? $input['rating'] : [];
        $division = self::withVacc($input['previous_division'] ?? '', $input['previous_subdivision'] ?? '');
        $to = self::withVacc($input['division_to'] ?? '', $input['subdivision_to'] ?? '') ?: (string) config('app.owner_code');
        $toName = $to === config('app.owner_code') ? 'VATSSA' : $to;
        $denyWhy = function (array $input): string {
            $why = ($input['deny_reason'] ?? '') === 'other'
                ? rtrim(trim((string) ($input['deny_other'] ?? '')), '.')
                : (self::DENY_COMMENT[$input['deny_reason'] ?? ''] ?? '');

            return $why === '' ? '.' : ": {$why}.";
        };
        $informed = filter_var($input['send_email'] ?? false, FILTER_VALIDATE_BOOL) ? ' Member informed by email.' : '';

        $text = match ($reason) {
            '' => '',
            'rating_update' => self::ratingSentence(
                strtoupper(trim((string) ($rating['from'] ?? ''))),
                strtoupper(trim((string) ($rating['to'] ?? ''))),
                filter_var($rating['fast_track'] ?? false, FILTER_VALIDATE_BOOL),
            ),
            'transfer_in' => ($input['decision'] ?? '') === 'approved'
                ? 'User division changed ' . ($division !== '' ? "from {$division} " : '') . "to {$toName} after a written request by email." . $informed
                : 'User requested a transfer to VATSSA but was denied' . $denyWhy($input) . $informed,
            // Daniel's wording, 16 Dec.
            'visiting' => ($input['decision'] ?? '') === 'accepted'
                ? 'User requested to visit VATSSA, and checked CERT for disciplinary history. Accepted.'
                : 'User requested to visit VATSSA but was consequently denied' . $denyWhy($input),
            'staff_check' => 'Profile viewed to determine staff eligibility.',
            'other' => 'Profile viewed to determine ' . lcfirst(rtrim(trim((string) ($input['reason_other'] ?? '')), '.')) . '.',
            default => '',
        };

        // Each further action adds a sentence with its why, so the comment covers everything done.
        $sentences = $text === '' ? [] : [$text];
        $actions = is_array($input['actions'] ?? null) ? $input['actions'] : [];
        foreach (self::FURTHER_ACTIONS as $type) {
            $row = $actions[$type] ?? null;
            if (! is_array($row) || ! filter_var($row['on'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }
            [$from, $to] = $type === 'division_change'
                ? [self::withVacc($row['from'] ?? '', $row['from_sub'] ?? ''), self::withVacc($row['to'] ?? '', $row['to_sub'] ?? '')]
                : [strtoupper(trim((string) ($row['from'] ?? ''))), strtoupper(trim((string) ($row['to'] ?? '')))];
            $what = strtr(self::ACTION_COMMENT[$type], ['{from}' => $from ?: '?', '{to}' => $to ?: '?']);
            $why = rtrim(trim((string) ($row['note'] ?? '')), '.');
            $sentences[] = match (true) {
                $what === '' && $why === '' => null,
                $what === '' => ucfirst($why) . '.',
                $why === '' => "{$what}.",
                default => "{$what}: {$why}.",
            };
        }
        $sentences = array_values(array_filter($sentences));

        return $sentences === [] ? '' : self::COMMENT_PREFIX . implode(' ', $sentences);
    }

    /** A division with its vACC, as "EUD/GER", or the division alone. */
    public static function withVacc(mixed $division, mixed $vacc): string
    {
        $division = strtoupper(trim((string) $division));
        $vacc = strtoupper(trim((string) $vacc));

        return $division === '' ? '' : ($vacc === '' ? $division : "{$division}/{$vacc}");
    }

    private static function ratingSentence(string $from, string $to, bool $fastTrack): string
    {
        if ($from === '' || $to === '') {
            return 'Rating changed.';
        }
        $fromIndex = array_search($from, self::TRAINED, true);
        $toIndex = array_search($to, self::TRAINED, true);

        return "Rating changed from {$from} to {$to}" . match (true) {
            $fastTrack => ' under the Fast Track Path Policy.',
            $fromIndex !== false && $toIndex !== false && $toIndex > $fromIndex => ' after a successful ' . ($to === 'S1' ? 'checkride' : 'CPT') . ', theory exam and mentoring sessions.',
            in_array($to, ['I1', 'I3'], true) && ! in_array($from, ['I1', 'I3'], true) => ': member appointed as an ATC Training Instructor.',
            in_array($from, ['I1', 'I3'], true) && ! in_array($to, ['I1', 'I3'], true) => ': member no longer on the ATC Training Team.',
            ($from === 'C1' && $to === 'C3') || ($from === 'I1' && $to === 'I3') => ' by the Division Director in recognition of contribution to the division.',
            default => '.',
        };
    }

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
        $ratings = self::ratings();
        $data = Validator::make($input, [
            'cid' => 'required|integer|between:800000,99999999',
            'member_name' => 'nullable|string|max:120',
            'reason' => ['required', Rule::in(array_keys(self::REASONS))],
            'reason_other' => 'required_if:reason,other|nullable|string|max:255',
            'opened_in_error' => 'boolean',
            'opened_at' => 'nullable|date|before_or_equal:now',
            'notes' => 'nullable|string|max:5000',
            'rating' => 'nullable|array',
            'previous_region' => 'nullable|string|max:8',
            'previous_division' => 'nullable|string|max:10',
            'previous_subdivision' => 'nullable|string|max:10',
            'division_to' => 'nullable|string|max:10',
            'subdivision_to' => 'nullable|string|max:9',
            'decision' => 'nullable|string',
            'deny_reason' => 'nullable|string',
            'deny_other' => 'nullable|string|max:500',
            'send_email' => 'boolean',
            'email' => 'nullable|email|max:255',
            'comment' => 'nullable|string|max:1000',
            'actions' => 'nullable|array',
        ], [
            'reason_other.required_if' => 'Say why the profile was opened.',
        ])->validate();

        $reason = $data['reason'];
        $errors = [];
        $auto = [];
        $up = fn ($v) => ($v = strtoupper(trim((string) $v))) === '' ? null : $v;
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

        // The reason's own change becomes its action.
        if ($reason === 'rating_update') {
            $rating = $data['rating'] ?? [];
            $from = $up($rating['from'] ?? '');
            $to = $up($rating['to'] ?? '');
            if (! in_array($from, $ratings, true) || ! in_array($to, $ratings, true) || $from === $to) {
                $errors['rating.to'] = 'Pick the current rating and the new one; they must differ.';
            }
            $auto['rating_change'] = ['type' => 'rating_change', 'from_value' => $from, 'to_value' => $to,
                'fast_track' => filter_var($rating['fast_track'] ?? false, FILTER_VALIDATE_BOOL)];
        }

        if ($reason === 'transfer_in') {
            $query['decision'] = $data['decision'] ?? null;
            $query['previous_region'] = $up($data['previous_region'] ?? '');
            $query['previous_division'] = $up($data['previous_division'] ?? '');
            $query['previous_subdivision'] = $up($data['previous_subdivision'] ?? '');
            if (! array_key_exists((string) $query['decision'], self::DECISIONS['transfer_in'])) {
                $errors['decision'] = 'Accept or deny the transfer.';
            } elseif ($query['decision'] === 'approved') {
                if (! $query['previous_region'] || ! $query['previous_division']) {
                    $errors['previous_division'] = 'Give the region and division they came from.';
                } elseif ($query['previous_region'] !== self::REGION) {
                    $errors['previous_region'] = 'Outside EMEA: deny it as a region transfer.';
                }
                $auto['division_change'] = ['type' => 'division_change',
                    'from_value' => self::withVacc($query['previous_division'], $query['previous_subdivision']) ?: null,
                    'to_value' => self::withVacc($up($data['division_to'] ?? '') ?? $owner, $data['subdivision_to'] ?? '')];
            } else {
                $this->denyReason($data, $query, self::DENY_REASONS, $errors);
            }
        } elseif ($reason === 'visiting') {
            $query['decision'] = $data['decision'] ?? null;
            if (! array_key_exists((string) $query['decision'], self::DECISIONS['visiting'])) {
                $errors['decision'] = 'Accept or deny the visiting request.';
            } elseif ($query['decision'] === 'not_accepted') {
                $this->denyReason($data, $query, self::VISIT_DENY_REASONS, $errors);
            }
        }

        $actions = $auto + $this->actions($data['actions'] ?? [], $errors, array_keys($auto));

        $comment = trim((string) ($data['comment'] ?? ''));
        if ($comment !== '') {
            $actions['comment'] = ['type' => 'comment', 'comment_text' => $comment];
        }

        $email = null;
        if ($reason === 'transfer_in' && ($data['send_email'] ?? false)) {
            $email = $data['email'] ?? null;
            if (! $email) {
                $errors['email'] = 'Give the address the request came from, or untick the email.';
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
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $reasons
     * @param  array<string, string>  $errors
     */
    private function denyReason(array $data, array &$query, array $reasons, array &$errors): void
    {
        $query['deny_reason'] = $data['deny_reason'] ?? null;
        if (! array_key_exists((string) $query['deny_reason'], $reasons)) {
            $errors['deny_reason'] = 'Say why it was denied.';
        } elseif ($query['deny_reason'] === 'other') {
            $query['deny_other'] = trim((string) ($data['deny_other'] ?? '')) ?: null;
            if ($query['deny_other'] === null) {
                $errors['deny_other'] = 'Write the reason.';
            }
        }
    }

    /**
     * The further actions added by hand, checked. Ones VATSSA does not normally use need a note.
     * One the reason already records ($taken) cannot be added twice.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @param  array<int, string>  $taken
     * @return array<string, array<string, mixed>>
     */
    private function actions(array $input, array &$errors, array $taken = []): array
    {
        $ratings = self::ratings();
        $out = [];
        foreach (self::FURTHER_ACTIONS as $type) {
            $spec = self::ACTIONS[$type];
            $row = $input[$type] ?? null;
            if (! is_array($row) || ! filter_var($row['on'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }
            if (in_array($type, $taken, true)) {
                $errors["actions.{$type}.on"] = "{$spec['label']} is already recorded from the reason.";

                continue;
            }
            $note = trim((string) ($row['note'] ?? '')) ?: null;
            $action = ['type' => $type, 'note' => $note === null ? null : mb_substr($note, 0, 500)];
            $key = "actions.{$type}";

            // Every further action says why: the why goes into the terminal comment.
            if ($note === null) {
                $errors["{$key}.note"] = $type === 'other' ? 'Say what you did and why.' : 'Say why.';
            }
            if ($type === 'rating_change') {
                $from = strtoupper(trim((string) ($row['from'] ?? '')));
                $to = strtoupper(trim((string) ($row['to'] ?? '')));
                if (! in_array($from, $ratings, true) || ! in_array($to, $ratings, true) || $from === $to) {
                    $errors["{$key}.to"] = 'Pick the rating before and after; they must differ.';
                }
                $action['from_value'] = $from;
                $action['to_value'] = $to;
            }
            if ($type === 'division_change') {
                $from = self::withVacc($row['from'] ?? '', $row['from_sub'] ?? '');
                $to = self::withVacc(trim((string) ($row['to'] ?? '')) ?: config('app.owner_code'), $row['to_sub'] ?? '');
                if ($from === '' || strlen($from) > 20 || strlen($to) > 20 || $from === $to) {
                    $errors["{$key}.to"] = 'Give the division they came from; from and to must differ.';
                }
                $action['from_value'] = $from;
                $action['to_value'] = $to;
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
