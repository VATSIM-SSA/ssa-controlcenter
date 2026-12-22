@extends('layouts.app')

@section('title', 'Theory exams')

@section('title-flex')
    <div><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#vtExam" data-mode="new"><i class="fas fa-link"></i> Link an exam</button></div>
@endsection

@section('content')
@include('vatssa.theory._style')
@php
    $courseNames = collect($courses)->mapWithKeys(fn ($c) => [$c['id'] => $c['name']]);
    // Keyed by quiz id: flatMap would renumber the keys and put names on the wrong rows.
    $quizNames = collect($courses)->pluck('quizzes')->collapse()->mapWithKeys(fn ($q) => [$q['id'] => $q['name']]);
    // Archived courses are never an exam's course (Daniël, 17 Dec); they stay in $courseNames for old links.
    $pickable = collect($courses)->reject(fn ($c) => stripos($c['name'], 'archived') !== false)->values();
    $linked = $exams->pluck('rating_id')->all();
@endphp

<div class="row">
    <div class="col-xl-9 col-lg-12">
        @if($moodleError)
            <div class="vt-callout warn mb-4"><i class="fas fa-plug-circle-xmark"></i><div><strong>Moodle cannot be reached</strong>, so courses and quizzes are entered by id.<br><span class="small">{{ $moodleError }}</span></div></div>
        @else
            <div class="vt-callout mb-4"><i class="fas fa-plug-circle-check"></i><div><strong>Connected to Moodle.</strong> {{ count($courses) }} course(s) and {{ $quizNames->count() }} quiz(zes) to choose from.</div></div>
        @endif

        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-file-signature me-1"></i> Exams per rating and endorsement</h6></div>
            <div class="card-body {{ $exams->isEmpty() ? '' : 'p-0' }}">
                @if($exams->isEmpty())
                    <div class="text-center py-4 vt-muted"><i class="fas fa-link-slash fa-2x mb-2"></i><p class="mb-0">No exam is linked yet. Until one is, trainings for that rating wait in Theory until staff use Pass by override.</p></div>
                @else
                    <div class="table-responsive">
                    <table class="table table-hover vt-table mb-0">
                        <thead class="table-light"><tr><th>Rating</th><th>Course</th><th>Exam quiz</th><th>Skip-the-course group</th><th>Also enrolled in</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        @foreach($exams as $exam)
                            <tr>
                                <td><span class="vt-pill overridden">{{ $exam->rating?->name }}</span></td>
                                <td>{{ $courseNames[$exam->moodle_course_id] ?? 'Course' }}<div class="small vt-muted">id {{ $exam->moodle_course_id }}</div></td>
                                <td>{{ $quizNames[$exam->moodle_quiz_id] ?? 'Quiz' }}<div class="small vt-muted">id {{ $exam->moodle_quiz_id }}</div></td>
                                <td>{{ $exam->override_group_id ? 'Group ' . $exam->override_group_id : '–' }}</td>
                                <td>
                                    @forelse($exam->lower_course_ids ?? [] as $id)<span class="vt-pill muted me-1">{{ $courseNames[$id] ?? 'Course ' . $id }}</span>@empty<span class="vt-muted">–</span>@endforelse
                                </td>
                                <td>{!! $exam->active ? '<span class="vt-pill passed"><i class="fas fa-check"></i>Active</span>' : '<span class="vt-pill muted">Off</span>' !!}</td>
                                <td class="text-end text-nowrap">
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vtExam" data-mode="edit"
                                        data-exam="{{ json_encode($exam->only(['rating_id', 'moodle_course_id', 'moodle_quiz_id', 'moodle_cmid', 'override_group_id', 'active']) + ['lower_course_ids' => $exam->lower_course_ids ?? []]) }}"><i class="fas fa-pen"></i> Edit</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#vtRemove{{ $exam->id }}"><i class="fas fa-trash"></i></button>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-3 col-lg-12">
        <div class="card shadow mb-4 vt-sticky">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-circle-info me-1"></i> How exams work</h6></div>
            <div class="card-body small">
                <p>One exam per rating or endorsement. A pass belongs to the rating, so replacing a quiz keeps every earlier pass.</p>
                <p><strong>Skip-the-course group:</strong> Refresh, Transfer, Fast-track and Familiarisation trainings go into this Moodle group, which opens the exam without the rest of the course.</p>
                <p><strong>Also enrolled in:</strong> the courses below the rating, for reference (an S3 student also gets S1 and S2).</p>
                <p class="mb-0"><strong>In Moodle</strong> the exam quiz needs an idnumber starting with <code>vatssa-exam-</code>, a Grade to pass, "Highest grade", 3 attempts and 24 hours between attempts. <strong>No previews:</strong> under Quiz &rarr; Permissions, <code>mod/quiz:preview</code> is set to Prohibit for every role except the Exam editor.</p>
            </div>
        </div>
    </div>
</div>

<x-vatssa.action-modal id="vtExam" icon="fa-link" title="Link an exam" submit="Save" :action="route('vatssa.admin.theory-exams.save')"
    description="Choose the Moodle quiz students of this rating must pass. Saving a rating that already has an exam replaces its link.">
    <div class="mb-3">
        <label class="form-label fw-semibold" for="vtExamRating">Rating or endorsement</label>
        <select class="form-select" id="vtExamRating" name="rating_id" required>
            @foreach($ratings as $rating)<option value="{{ $rating->id }}">{{ $rating->name }}{{ in_array($rating->id, $linked, true) ? ' (linked)' : '' }}</option>@endforeach
        </select>
    </div>
    @if(! empty($courses))
        <div class="mb-3">
            <label class="form-label fw-semibold" for="vtExamCourse">Course</label>
            <select class="form-select" id="vtExamCourse" name="moodle_course_id" required>
                <option value="">Choose a course</option>
                @foreach($pickable as $course)<option value="{{ $course['id'] }}">{{ $course['name'] }} (id {{ $course['id'] }})</option>@endforeach
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label fw-semibold" for="vtExamQuiz">Exam quiz</label>
            <select class="form-select" id="vtExamQuiz" name="moodle_quiz_id" required><option value="">Choose the course first</option></select>
            <input type="hidden" name="moodle_cmid" id="vtExamCmid">
        </div>
        <div class="mb-3">
            <label class="form-label fw-semibold">Also enrol in</label>
            <div class="border rounded p-2" style="max-height: 9rem; overflow-y: auto">
                @foreach($pickable as $course)
                    <div class="form-check"><input class="form-check-input vt-lower" type="checkbox" value="{{ $course['id'] }}" id="vtLower{{ $course['id'] }}"><label class="form-check-label small" for="vtLower{{ $course['id'] }}">{{ $course['name'] }} <span class="vt-muted">(id {{ $course['id'] }})</span></label></div>
                @endforeach
            </div>
            <input type="hidden" name="lower_course_ids" id="vtExamLower">
        </div>
    @else
        <div class="row g-2 mb-3">
            <div class="col-6"><label class="form-label fw-semibold" for="vtExamCourse">Course id</label><input type="number" class="form-control" id="vtExamCourse" name="moodle_course_id" min="1" required></div>
            <div class="col-6"><label class="form-label fw-semibold" for="vtExamQuiz">Quiz id</label><input type="number" class="form-control" id="vtExamQuiz" name="moodle_quiz_id" min="1" required></div>
        </div>
        <div class="mb-3"><label class="form-label fw-semibold" for="vtExamLower">Also enrol in (course ids)</label><input type="text" class="form-control" id="vtExamLower" name="lower_course_ids" placeholder="e.g. 12, 14"></div>
    @endif
    <div class="mb-3"><label class="form-label fw-semibold" for="vtExamGroup">Skip-the-course group id</label><input type="number" class="form-control" id="vtExamGroup" name="override_group_id" min="1"><div class="form-text">The Moodle group in that course whose members can open the exam straight away.</div></div>
    <input type="hidden" name="active" value="0">
    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="vtExamActive" name="active" value="1" checked><label class="form-check-label" for="vtExamActive">Active</label></div>
</x-vatssa.action-modal>

@foreach($exams as $exam)
    <x-vatssa.action-modal :id="'vtRemove' . $exam->id" icon="fa-trash" tone="#d64545" title="Remove the exam link" submit="Remove" submitClass="btn-danger" :action="route('vatssa.admin.theory-exams.delete', $exam)"
        description="Trainings for this rating stop needing an exam and wait until staff use Pass by override. Earlier results are kept.">
        <div class="current">{{ $exam->rating?->name }}: {{ $quizNames[$exam->moodle_quiz_id] ?? 'quiz ' . $exam->moodle_quiz_id }}</div>
    </x-vatssa.action-modal>
@endforeach
@endsection

@section('js')
<script>
(function () {
    var courses = @json($courses);
    var modal = document.getElementById('vtExam');
    var course = document.getElementById('vtExamCourse'), quiz = document.getElementById('vtExamQuiz');
    var hasCatalogue = course && course.tagName === 'SELECT';

    function fillQuizzes(selected) {
        if (!hasCatalogue) { return; }
        var c = courses.find(function (x) { return String(x.id) === String(course.value); });
        quiz.innerHTML = '<option value="">' + (c ? 'Choose the exam quiz' : 'Choose the course first') + '</option>';
        (c ? c.quizzes : []).forEach(function (q) {
            var o = document.createElement('option');
            o.value = q.id; o.textContent = q.name + ' (quiz id ' + q.id + ', cmid ' + q.cmid + ')'; o.dataset.cmid = q.cmid;
            if (String(q.id) === String(selected)) { o.selected = true; }
            quiz.appendChild(o);
        });
        syncCmid();
    }
    function syncCmid() {
        var o = quiz.options[quiz.selectedIndex];
        document.getElementById('vtExamCmid').value = o && o.dataset.cmid ? o.dataset.cmid : '';
    }
    if (hasCatalogue) {
        course.addEventListener('change', function () { fillQuizzes(null); });
        quiz.addEventListener('change', syncCmid);
        modal.querySelector('form').addEventListener('submit', function () {
            document.getElementById('vtExamLower').value = Array.from(modal.querySelectorAll('.vt-lower:checked')).map(function (b) { return b.value; }).join(',');
        });
    }

    modal.addEventListener('show.bs.modal', function (event) {
        var data = event.relatedTarget && event.relatedTarget.dataset.exam ? JSON.parse(event.relatedTarget.dataset.exam) : null;
        modal.querySelector('.modal-title').lastChild.textContent = data ? 'Change the exam link' : 'Link an exam';
        document.getElementById('vtExamRating').value = data ? data.rating_id : document.getElementById('vtExamRating').options[0].value;
        course.value = data ? data.moodle_course_id : '';
        document.getElementById('vtExamGroup').value = data && data.override_group_id ? data.override_group_id : '';
        document.getElementById('vtExamActive').checked = data ? !!data.active : true;
        if (hasCatalogue) {
            fillQuizzes(data ? data.moodle_quiz_id : null);
            modal.querySelectorAll('.vt-lower').forEach(function (b) { b.checked = !!data && data.lower_course_ids.map(String).indexOf(b.value) !== -1; });
        } else {
            quiz.value = data ? data.moodle_quiz_id : '';
            document.getElementById('vtExamLower').value = data ? data.lower_course_ids.join(', ') : '';
        }
    });
})();
</script>
@endsection
