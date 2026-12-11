<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * VATSSA: Moodle's REST web services, as CC's dedicated service user.
 *
 * Every call throws VatssaMoodleException on any failure (unset, unreachable, or a
 * Moodle exception in a 200), so the callers can record "failed" and retry later.
 */
class VatssaMoodleClient
{
    public function configured(): bool
    {
        return filled(config('vatssa.moodle.url')) && filled(config('vatssa.moodle.token'));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function call(string $function, array $params = []): mixed
    {
        if (! $this->configured()) {
            throw new VatssaMoodleException('Moodle is not configured (VATSSA_MOODLE_URL, VATSSA_MOODLE_TOKEN).');
        }

        try {
            $response = Http::asForm()->timeout(15)->retry(2, 500, throw: false)->post(
                rtrim((string) config('vatssa.moodle.url'), '/') . '/webservice/rest/server.php',
                ['wstoken' => config('vatssa.moodle.token'), 'wsfunction' => $function, 'moodlewsrestformat' => 'json', ...$params],
            );
        } catch (\Throwable $e) {
            throw new VatssaMoodleException('Moodle unreachable: ' . mb_substr($e->getMessage(), 0, 200));
        }

        if (! $response->successful()) {
            throw new VatssaMoodleException('Moodle answered HTTP ' . $response->status() . ' to ' . $function . '.');
        }

        $data = $response->json();
        if (is_array($data) && isset($data['exception'])) {
            throw new VatssaMoodleException('Moodle refused ' . $function . ': ' . mb_substr((string) ($data['message'] ?? $data['errorcode'] ?? 'error'), 0, 200));
        }

        return $data;
    }

    /**
     * The Moodle user id of a CID: a manual link first, then username = CID.
     */
    public function userIdFor(int $cid): ?int
    {
        $linked = DB::table('vatssa_moodle_links')->where('user_id', $cid)->value('moodle_user_id');
        if ($linked) {
            return (int) $linked;
        }

        $users = $this->call('core_user_get_users_by_field', ['field' => 'username', 'values' => [(string) $cid]]);
        $id = is_array($users) && isset($users[0]['id']) ? (int) $users[0]['id'] : null;

        return $id ?: null;
    }

    /**
     * The username of a Moodle user id, or null when there is no such user.
     */
    public function usernameOf(int $moodleUserId): ?string
    {
        $users = $this->call('core_user_get_users_by_field', ['field' => 'id', 'values' => [$moodleUserId]]);

        return is_array($users) && isset($users[0]['username']) ? (string) $users[0]['username'] : null;
    }

    public function enrol(int $moodleUserId, int $courseId): void
    {
        $this->call('enrol_manual_enrol_users', ['enrolments' => [[
            'roleid' => (int) config('vatssa.moodle.student_role_id', 5),
            'userid' => $moodleUserId,
            'courseid' => $courseId,
            'suspend' => 0,
        ]]]);
    }

    public function addToGroup(int $moodleUserId, int $groupId): void
    {
        $this->call('core_group_add_group_members', ['members' => [['groupid' => $groupId, 'userid' => $moodleUserId]]]);
    }

    /**
     * Finished attempts and the student's effective limit, from local_vatssa.
     *
     * @return array{attempts: array<int, array<string, mixed>>, attempts_allowed: int, attempts_used: int}
     */
    public function examAttempts(int $quizId, int $moodleUserId): array
    {
        $data = $this->call('local_vatssa_get_exam_attempts', ['quizid' => $quizId, 'userid' => $moodleUserId]);
        if (! is_array($data) || ! isset($data['attempts'])) {
            throw new VatssaMoodleException('Unexpected answer from local_vatssa_get_exam_attempts.');
        }

        return [
            'attempts' => (array) $data['attempts'],
            'attempts_allowed' => (int) ($data['attempts_allowed'] ?? 0),
            'attempts_used' => (int) ($data['attempts_used'] ?? 0),
        ];
    }

    public function setUserAttempts(int $quizId, int $moodleUserId, int $attempts): void
    {
        $this->call('local_vatssa_set_user_attempts', ['quizid' => $quizId, 'userid' => $moodleUserId, 'attempts' => $attempts]);
    }

    /**
     * The courses a Moodle user is enrolled in (core_enrol_get_users_courses), for the member page.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function userCourses(int $moodleUserId): array
    {
        return collect((array) $this->call('core_enrol_get_users_courses', ['userid' => $moodleUserId]))
            ->map(fn ($c) => ['id' => (int) ($c['id'] ?? 0), 'name' => (string) ($c['fullname'] ?? $c['shortname'] ?? '')])
            ->filter(fn ($c) => $c['id'] > 1)->values()->all();
    }

    /**
     * Courses and their quizzes, for the exam map page.
     *
     * @return array<int, array{id: int, name: string, quizzes: array<int, array{id: int, cmid: int, name: string}>}>
     */
    public function coursesWithQuizzes(): array
    {
        $courses = collect((array) $this->call('core_course_get_courses'))
            ->filter(fn ($c) => (int) ($c['id'] ?? 0) > 1)
            ->mapWithKeys(fn ($c) => [(int) $c['id'] => ['id' => (int) $c['id'], 'name' => (string) ($c['fullname'] ?? $c['shortname'] ?? $c['id']), 'quizzes' => []]])
            ->all();

        if ($courses === []) {
            return [];
        }

        $quizzes = $this->call('mod_quiz_get_quizzes_by_courses', ['courseids' => array_keys($courses)]);
        foreach ((array) ($quizzes['quizzes'] ?? []) as $quiz) {
            $course = (int) ($quiz['course'] ?? 0);
            if (isset($courses[$course])) {
                $courses[$course]['quizzes'][] = ['id' => (int) $quiz['id'], 'cmid' => (int) ($quiz['coursemodule'] ?? 0), 'name' => (string) $quiz['name']];
            }
        }

        return array_values($courses);
    }
}
