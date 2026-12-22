{{-- VATSSA: every email CC sent this member. Staff only (users.manage). The theory exams are in vatssa.user.theory-card. --}}
@if(Auth::user()->hasPermission('users.manage'))
@include('vatssa.theory._style')
@php($vatssaEmails = \App\Models\VatssaEmailLog::where('user_id', $user->id)->orderByDesc('sent_at')->limit(100)->get())
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-wrap gap-2 justify-content-between align-items-center">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-envelope me-1"></i> Emails sent to this member</h6>
        @if($vatssaEmails->isNotEmpty())
            <div class="vt-filters" id="vtMailFilters">
                <button type="button" class="btn btn-sm btn-light" data-filter="all">All<span class="count">{{ $vatssaEmails->count() }}</span></button>
                <button type="button" class="btn btn-sm btn-outline-light" data-filter="training">Training<span class="count">{{ $vatssaEmails->where('category', 'training')->count() }}</span></button>
                <button type="button" class="btn btn-sm btn-outline-light" data-filter="other">Other<span class="count">{{ $vatssaEmails->where('category', 'other')->count() }}</span></button>
            </div>
        @endif
    </div>
    <div class="card-body" style="max-height: 26rem; overflow-y: auto">
        @forelse($vatssaEmails as $mail)
            <div class="vt-mail" data-category="{{ $mail->category }}">
                <i class="fas {{ $mail->category === 'training' ? 'fa-envelope' : 'fa-envelope-circle-check' }}"></i>
                <div class="flex-grow-1">
                    @if($mail->body)
                        <details><summary><strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span>@if($mail->training_id) · <a href="{{ route('training.show', $mail->training_id) }}">training</a>@endif</summary><div class="body">{{ $mail->body }}</div></details>
                    @else
                        <strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span> <span class="vt-pill muted ms-1" title="Only training emails to the member keep their text">subject only</span>
                    @endif
                </div>
            </div>
        @empty
            <p class="vt-muted mb-0">No automated outgoing emails logged yet.</p>
        @endforelse
    </div>
</div>
<script>
(function () {
    document.querySelectorAll('#vtMailFilters [data-filter]').forEach(function (button) {
        button.addEventListener('click', function () {
            var f = button.dataset.filter;
            document.querySelectorAll('#vtMailFilters [data-filter]').forEach(function (b) {
                b.classList.toggle('btn-light', b === button);
                b.classList.toggle('btn-outline-light', b !== button);
            });
            document.querySelectorAll('.vt-mail[data-category]').forEach(function (row) {
                row.style.display = f === 'all' || row.dataset.category === f ? '' : 'none';
            });
        });
    });
})();
</script>
@endif
