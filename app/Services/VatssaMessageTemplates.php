<?php

namespace App\Services;

use App\Models\VatssaMessageTemplate;

/**
 * VATSSA: the editable emails. These defaults were approved by Daniël on 2 Dec; a template
 * saved on the Email templates page replaces its default.
 *
 * Placeholders: {first_name} {student} {rating} {area} {course_link} {platform_link} {wait}
 * {mentor} {reason} {pause_until} {attempts} {exam} {moodle_step} {deadline}. Paragraphs are
 * separated by a blank line. Who gets one is decided by the caller: mentor_released,
 * student_paused and student_resumed go to the mentor, every other one to the student.
 */
class VatssaMessageTemplates
{
    public const DEFAULTS = [
        'request_received' => [
            'label' => 'Request received (always first)',
            'subject' => 'Training request received',
            'body' => "Thank you for your training request for {rating} in {area}.\n\n{moodle_step}\n\nHow it works: first you complete the theory course and exam, at your own pace. You are not on the waiting list for a mentor yet: you join it only once your theory is complete (it can take up to an hour after your pass before Control Center shows it). The current average wait for a mentor for {rating}, counted from then, is {wait}.\n\nEvery 30 days we email you to ask whether you are still interested. Please answer each one, or your request is closed.",
        ],
        'request_received_waived' => [
            'label' => 'Request received, Moodle waived',
            'subject' => 'Training request received',
            'body' => "Thank you for your training request for {rating} in {area}. Training staff will contact you about your theory.\n\nEvery 30 days we email you to ask whether you are still interested. Please answer each one, or your request is closed.",
        ],
        'enrolled_direct' => [
            'label' => 'Enrolled, straight to the exam (Refresh, Transfer, Fast-track, Familiarisation)',
            'subject' => 'You can go straight to the theory exam',
            'body' => "You can go straight to the {rating} theory exam: {course_link}\n\nThe course is there for reference. You have 3 attempts, at least 24 hours apart.\n\nYou join the waiting list for a mentor only once you pass (it can take up to an hour after your pass before Control Center shows it). The current average wait for a mentor for {rating}, counted from then, is {wait}.",
        ],
        'reopened' => [
            'label' => 'Training request reopened',
            'subject' => 'Your training request has been reopened',
            'body' => 'Your {rating} training request has been reopened.',
        ],
        'mentor_assigned' => [
            'label' => 'Mentor assigned (replaces upstream\'s email)',
            'subject' => 'Your mentor is {mentor}',
            'body' => 'Your {rating} training has started. Your mentor is {mentor}. Contact them on the VATSSA Discord to arrange your first session.',
        ],
        'activity_check' => [
            'label' => 'Check activity (training with a mentor)',
            'subject' => 'Do you want to continue your training?',
            'body' => 'We have not seen recent activity on your {rating} training. Please confirm you want to continue by {deadline}. If you do not confirm by then, your training is closed and your mentor is freed for another student.',
        ],
        'enrolled' => [
            'label' => 'Enrolled in the theory course',
            'subject' => 'You are enrolled in the theory course',
            'body' => "You are now enrolled in the {rating} theory course on our training platform: {course_link}\n\nWork through the course at your own pace. The exam opens at the end. You have 3 attempts, with at least 24 hours between attempts. Once you pass, you cannot sit the exam again, but you can still review it.\n\nYou join the waiting list for a mentor only once you pass (it can take up to an hour after your pass before Control Center shows it). The current average wait for a mentor for {rating}, counted from then, is {wait}.",
        ],
        'theory_already_passed' => [
            'label' => 'Theory already passed at application',
            'subject' => 'Theory already passed: you are on the waiting list',
            'body' => "You have already passed the {rating} theory exam, so you skip that step. You are now on the waiting list for a mentor.\n\nThe current average wait for a mentor for {rating} is {wait}. We will email you when a mentor is assigned.\n\nThe theory course stays open to you for reference: {course_link}",
        ],
        'theory_passed' => [
            'label' => 'Theory complete (passed or overridden)',
            'subject' => 'Theory complete: you are on the waiting list',
            'body' => "Your theory for {rating} is complete. You are now on the waiting list for a mentor.\n\nThe current average wait for a mentor for {rating} is {wait}. We will email you when a mentor is assigned.",
        ],
        'mentor_changed' => [
            'label' => 'Mentor no longer available',
            'subject' => 'Your mentor has changed',
            'body' => "Your mentor is no longer available. Your progress is kept: your reports and status stay as they are.\n\nYou are on the priority list: you get the next free {rating} mentor before anyone on the waiting list. We will email you when one is assigned.",
        ],
        'paused' => [
            'label' => 'Training paused',
            'subject' => 'Your training is paused',
            'body' => "Your {rating} training is paused until {pause_until}.\n\nReason: {reason}\n\nIt resumes by itself on that date. Any solo endorsement you held has ended.",
        ],
        'mentor_changed_paused' => [
            'label' => 'Mentor no longer available, while paused',
            'subject' => 'Your mentor has changed',
            'body' => "Your mentor is no longer available. Your progress is kept: your reports and status stay as they are.\n\nYour training is paused until {pause_until}. When it ends, you go on the priority list for the next free mentor.",
        ],
        'resumed' => [
            'label' => 'Training resumed',
            'subject' => 'Your training has resumed',
            'body' => 'Your {rating} training has resumed.',
        ],
        'mentor_released' => [
            'label' => 'To the mentor: no longer mentoring this student',
            'subject' => 'You are no longer mentoring {student}',
            'body' => "You are no longer the mentor for {student}'s {rating} training.\n\nReason: {reason}\n\nThank you for your work with them. Nothing else is needed from you.",
        ],
        'student_paused' => [
            'label' => 'To the mentor: student paused',
            'subject' => '{student} has paused their training',
            'body' => "{student}'s {rating} training is paused until {pause_until}.\n\nReason: {reason}\n\nYou stay their mentor. The training resumes by itself on that date.",
        ],
        'student_resumed' => [
            'label' => 'To the mentor: student resumed',
            'subject' => '{student} has resumed their training',
            'body' => "{student}'s {rating} training has resumed. Please get in touch with them to plan the next session.",
        ],
        'attempts_granted' => [
            'label' => 'Extra exam attempts granted',
            'subject' => 'Extra exam attempts',
            'body' => "You have been given {attempts} more attempt(s) at the {exam} theory exam: {course_link}\n\nThere must still be at least 24 hours between attempts.",
        ],
    ];

    /**
     * Text dropped into {moodle_step} of the first email.
     */
    public const MOODLE_STEP_ACCOUNT = 'We are enrolling you in the theory course now. You will get a second email as soon as you are enrolled.';

    public const MOODLE_STEP_WAIVED = 'You do not need an account on our training platform for this training. Training staff will contact you about your theory.';

    public const MOODLE_STEP_NO_ACCOUNT = 'First, log in once to our training platform, {platform_link}, with your VATSIM account. The moment you do, we enrol you in the theory course and email you.';

    /**
     * @return array{subject: string, body: string}
     */
    public function get(string $key): array
    {
        $row = VatssaMessageTemplate::find($key);
        $default = self::DEFAULTS[$key] ?? ['subject' => $key, 'body' => ''];

        return ['subject' => $row?->subject ?? $default['subject'], 'body' => $row?->body ?? $default['body']];
    }

    /**
     * @param  array<string, string>  $vars
     * @return array{subject: string, lines: array<int, string>}
     */
    public function render(string $key, array $vars): array
    {
        $template = $this->get($key);
        $replace = [];
        foreach ($vars as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }

        // Twice, so a placeholder inside {moodle_step} is filled too.
        $body = strtr(strtr($template['body'], $replace), $replace);
        $lines = array_values(array_filter(array_map('trim', preg_split("/\R\s*\R/", $body)), fn ($l) => $l !== ''));

        return ['subject' => strtr($template['subject'], $replace), 'lines' => $lines];
    }
}
