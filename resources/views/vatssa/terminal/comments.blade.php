@extends('layouts.app')

@section('title', 'Preset terminal comments')

@section('content')
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Preset terminal comments</h6></div>
    <div class="card-body">
        <p>The divisional comments added in the VATSIM terminal. A code never changes once made, so old log entries keep their meaning. Retire a comment instead of deleting it.</p>
        <div class="table-responsive">
        <table class="table table-sm align-top">
            <thead class="table-light"><tr><th style="width: 9rem">Code</th><th style="width: 14rem">Label</th><th>Comment</th><th>Active</th><th>Used</th><th></th></tr></thead>
            <tbody>
            @foreach($comments as $comment)
                @php($f = 'c-' . $comment->code)
                <tr class="{{ $comment->active ? '' : 'text-muted' }}">
                    <td class="fw-bold">{{ $comment->code }}<input type="hidden" name="code" value="{{ $comment->code }}" form="{{ $f }}"></td>
                    <td><input name="label" class="form-control form-control-sm" value="{{ $comment->label }}" maxlength="60" required aria-label="Label" form="{{ $f }}"></td>
                    <td><textarea name="text" rows="2" class="form-control form-control-sm" maxlength="1000" required aria-label="Comment" form="{{ $f }}">{{ $comment->text }}</textarea></td>
                    <td><input type="hidden" name="active" value="0" form="{{ $f }}"><input type="checkbox" class="form-check-input" name="active" value="1" @checked($comment->active) aria-label="Active" form="{{ $f }}"></td>
                    <td>{{ $uses->get($comment->code, 0) }}</td>
                    <td><button class="btn btn-sm btn-outline-primary" form="{{ $f }}">Save</button></td>
                </tr>
            @endforeach
            <tr>
                    <td><input form="c-new" name="code" class="form-control form-control-sm @error('code') is-invalid @enderror" placeholder="SSA-VT-017" maxlength="20" required aria-label="New code">@error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror</td>
                    <td><input form="c-new" name="label" class="form-control form-control-sm" placeholder="Label" maxlength="60" required aria-label="New label"></td>
                    <td><textarea form="c-new" name="text" rows="2" class="form-control form-control-sm" placeholder="SSA | MM - ..." maxlength="1000" required aria-label="New comment"></textarea></td>
                    <td><input form="c-new" type="hidden" name="active" value="1"></td>
                    <td></td>
                    <td><button form="c-new" class="btn btn-sm btn-success">Add</button></td>
            </tr>
            </tbody>
        </table>
        </div>
        @foreach($comments as $comment)
            <form method="post" action="{{ route('vatssa.terminal.comments.save') }}" id="c-{{ $comment->code }}">@csrf</form>
        @endforeach
        <form method="post" action="{{ route('vatssa.terminal.comments.save') }}" id="c-new">@csrf</form>
    </div>
</div>
@endsection
