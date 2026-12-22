{{-- VATSSA: the training emails sent to the student, on their own training page. Pass $emails. --}}
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-envelope me-1"></i> Emails we sent you</h6></div>
            <div class="card-body">
                @forelse($emails as $mail)
                    <div class="vt-mail"><i class="fas fa-envelope"></i><div class="flex-grow-1"><details><summary><strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span></summary><div class="body">{{ $mail->body }}</div></details></div></div>
                @empty
                    <p class="vt-muted mb-0">No automated outgoing emails logged yet.</p>
                @endforelse
            </div>
        </div>
