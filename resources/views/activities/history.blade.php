{{-- The History tab of a record (user-interface, table schema "history": true): a page of entries, newest first. --}}
@forelse ($entries as $data)
    <div class="pb-3 mb-3 border-bottom">
        @include('foundation::activities.entry', $data)
    </div>
@empty
    @if ($first)
        <p class="small text-body-secondary mb-0">Nothing has been recorded for this yet.</p>
    @endif
@endforelse
@if ($older)
    <button type="button" class="btn btn-sm btn-outline-secondary" data-history-older="{{ $older }}">Show older</button>
@endif
