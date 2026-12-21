const renderReportOutcome = (outcome) => {
    switch (outcome) {
        @foreach (array_keys(\App\Services\Crm\PostVisitWorkflow::OUTCOMES) as $outcomeKey)
            case @js($outcomeKey): return `<x-report-outcome :outcome="$outcomeKey" />`;
        @endforeach
        default: return '';
    }
};
