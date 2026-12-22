{{-- One entry of the activity log: beside the activity report, and in a record's History tab ($inHistory: the record is already open). --}}
<div class="d-flex flex-column gap-3">
    <div>
        <h2 class="h6 mb-1">{{ $entry['text'] }}</h2>
        <div class="small text-body-secondary">
            {{ \Iquesters\Foundation\Support\Author::name((int) $activity->user_id, $activity->user?->name) }}{{ $activity->user ? " ({$role})" : '' }} · {{ \Iquesters\Foundation\Support\LocalTime::show($activity->created_at) }}
        </div>
    </div>

    @if ($entry['changes'])
        <table class="table table-sm mb-0">
            <thead><tr><th scope="col">Field</th><th scope="col">Before</th><th scope="col">After</th></tr></thead>
            <tbody>
                @foreach ($entry['changes'] as $change)
                    <tr>
                        <th scope="row" class="fw-normal">{{ $change['field'] }}</th>
                        <td class="text-break">{{ $change['old'] ?? '–' }}</td>
                        <td class="text-break">{{ $change['new'] ?? '–' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <dl class="row small mb-0">
        @foreach (array_filter((($inHistory ?? false) ? [] : [
            'Record' => $entry['record'],
            'Record id' => $activity->record_uid,
        ]) + $entry['details'] + [
            'From' => $source,
        ] + ($seesAll ? [
            'IP address' => $entry['ip'],
            'Device' => $entry['device'],
            'Request id' => $activity->request_id,
        ] : []), fn ($value) => filled($value)) as $label => $value)
            <dt class="col-4 fw-normal text-body-secondary">{{ $label }}</dt>
            <dd class="col-8 text-break">{{ $value }}</dd>
        @endforeach
    </dl>
</div>
