@php
    $lotActionPayload = \Illuminate\Support\Arr::only($lot, [
        'id', 'title', 'type', 'service_id', 'service_label', 'status', 'status_label', 'can_archive',
        'sampling_percentage', 'physical_sampling_percentage', 'contact_sampling_percentage',
        'comment', 'delegataire', 'delegataire_id', 'appointments_count', 'placed_count',
        'contact_processed_count', 'linked_dossiers_count', 'has_processed_owned_rows', 'appointment_targets', 'update_url', 'show_url',
        'client_tracking_enabled', 'delete_url', 'expected_delivery_on', 'service_preview_url', 'service_sources',
    ]) + ['received_at' => $lot['received_at_input']];
@endphp
<script type="application/json" data-lot-json="{{ $lot['id'] }}">
    @json($lotActionPayload)
</script>
