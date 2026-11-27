<?php

namespace App\Services\Mobile;

use App\Models\User;

/** A dedicated review identity can see synthetic examples only, never native or MYMAR records. */
class MobileReviewWorkspace
{
    public function allows(User $actor): bool
    {
        return config('crm.v2_enabled') && (int) config('crm.mobile_review_user_id') > 0
            && $actor->id === (int) config('crm.mobile_review_user_id')
            && ! $actor->trashed() && ! $actor->isExternal() && $actor->role === 2 && ! $actor->admin;
    }

    public function planning(): array
    {
        $day = now('Europe/Paris')->startOfDay();
        $appointments = collect([['09:00', 'Exemple de visite Cofrac', 'BAR-TH-171'], ['14:00', 'Exemple de visite MAR', 'MAR apres travaux']])
            ->map(function (array $example, int $index) use ($day): array {
                $id = 900000001 + $index;
                $start = $day->copy()->setTimeFromTimeString($example[0]);

                return ['id' => $id, 'external_source' => 'demo', 'external_reference' => null, 'service_label' => $example[2],
                    'service_type' => $index ? 'MAR' : 'COFRAC', 'service_name' => $example[2], 'customer_name' => $example[1],
                    'customer_phone' => null, 'address' => 'Adresse fictive de demonstration', 'postal_code' => '75012', 'city' => 'Paris',
                    'latitude' => null, 'longitude' => null, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHour()->toIso8601String(),
                    'duration_minutes' => 60, 'comment' => 'Donnees fictives pour la verification de l’application. Aucun dossier client reel.',
                    'documents' => [], 'status_label' => 'Demonstration', 'can_upload_document' => false, 'can_report' => true,
                    'details_path' => '/mobile/review/appointments/'.$id.'/details', 'report_path' => '/mobile/review/appointments/'.$id];
            });

        return ['demo' => true, 'generated_at' => now()->toIso8601String(), 'period' => ['start' => $day->toDateString(), 'end' => $day->toDateString()],
            'mar_state' => 'disabled', 'appointments' => $appointments,
            'widgets' => ['today_count' => 2, 'week_count' => 2, 'week_planned_hours' => 2, 'week_drive_km' => 0,
                'week_drive_hours' => 0, 'week_overtime_hours' => 0, 'next_appointment' => $appointments->first()]];
    }

    public function document(int $id): array
    {
        abort_unless(in_array($id, [900000001, 900000002], true), 404);

        return ['id' => 'review:'.$id, 'name' => 'Document de demonstration.pdf', 'scope' => 'Exemple sans donnees clients',
            'comment' => null, 'is_private' => true, 'is_delegataire' => false, 'url' => route('api.mobile.review.document', $id)];
    }

    public function pdf(): string
    {
        $stream = 'BT /F1 18 Tf 50 740 Td (Tech Calendar - Document de demonstration) Tj 0 -40 Td (No real customer data. No business action.) Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream"];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
