{{-- VATSSA (22 Dec): how the student and the mentor reach each other, once a mentor is assigned. Both sides, so each
     sees exactly what the other sees: CID, email and Discord username. Shown to the student, the mentor and staff. --}}
@php
    $ccOpen = $training->status->isOpen() && $training->mentors->isNotEmpty();
    $ccMe = Auth::id();
    $ccIsStudent = (int) $training->user_id === (int) $ccMe;
    $ccIsMentor = $training->mentors->contains('id', $ccMe);
    $ccDiscord = $ccOpen ? \Illuminate\Support\Facades\DB::table('vatssa_discord_members')
        ->whereIn('user_id', $training->mentors->pluck('id')->push($training->user_id))->where('in_server', true)->pluck('name', 'user_id') : collect();
    $ccPeople = $ccOpen ? collect([['Student', $training->user]])->concat($training->mentors->map(fn ($m) => ['Mentor', $m])) : collect();
@endphp
@if($ccOpen)
<details class="card shadow mb-4 vt-contact">
    <summary class="card-body d-flex flex-wrap justify-content-between align-items-baseline gap-2">
        <span class="vt-contact-title"><i class="fas fa-chevron-right vt-contact-chev me-2"></i><i class="fas fa-address-card me-1"></i>
            {{ $ccIsStudent ? 'How to contact your mentor' : ($ccIsMentor ? 'How to contact your student' : 'Student and mentor contact details') }}</span>
        <span class="small vt-muted">{{ $ccIsStudent ? 'Your mentor sees the same details about you.' : ($ccIsMentor ? 'Your student sees the same details about you.' : 'Both see each other\'s details here.') }}</span>
    </summary>
    <div class="card-body pt-0">
        <div class="vt-contact-grid">
            @foreach($ccPeople as [$role, $person])
                <div class="vt-contact-person {{ (int) $person->id === (int) $ccMe ? 'me' : '' }}">
                    <div class="vt-contact-role">{{ $role }}{{ (int) $person->id === (int) $ccMe ? ' · you' : '' }}</div>
                    <div class="vt-contact-name">{{ $person->name }}</div>
                    <dl>
                        <div><dt>CID</dt><dd class="font-monospace">{{ $person->id }}</dd></div>
                        <div><dt>Email</dt><dd class="text-break">@if($person->email)<a href="mailto:{{ $person->email }}">{{ $person->email }}</a>@else<span class="vt-muted">–</span>@endif</dd></div>
                        <div><dt>Discord</dt><dd>@if($ccDiscord->has($person->id))<i class="fab fa-discord me-1"></i>{{ $ccDiscord[$person->id] }}@else<span class="vt-muted">Not on the VATSSA Discord</span>@endif</dd></div>
                    </dl>
                </div>
            @endforeach
        </div>
    </div>
</details>
<style>
    .vt-contact > summary { list-style: none; cursor: pointer; }
    .vt-contact > summary::-webkit-details-marker { display: none; }
    .vt-contact-chev { font-size: .75rem; transition: transform .15s; color: var(--bs-secondary-color); }
    .vt-contact[open] .vt-contact-chev { transform: rotate(90deg); }
    .vt-contact-title { font-weight: 700; color: var(--bs-emphasis-color); }
    .vt-contact-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: .75rem; }
    .vt-contact-person { border: 1px solid var(--bs-border-color); border-radius: .5rem; padding: .75rem 1rem; }
    .vt-contact-person.me { opacity: .8; }
    .vt-contact-role { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-contact-name { font-size: 1.05rem; font-weight: 600; color: var(--bs-emphasis-color); margin: .1rem 0 .4rem; }
    .vt-contact-person dl { margin: 0; display: grid; grid-template-columns: 4.5rem 1fr; gap: .2rem .75rem; font-size: .88rem; }
    .vt-contact-person dl > div { display: contents; }
    .vt-contact-person dt { color: var(--bs-secondary-color); font-weight: 600; }
    .vt-contact-person dd { margin: 0; }
</style>
@endif
