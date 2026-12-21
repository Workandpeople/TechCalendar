<?php

namespace App\Services;

use App\Models\Service;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

final class LotServiceVariants
{
    /** @var Collection<int, Service>|null */
    private ?Collection $periods = null;

    public function __construct(private readonly ?Service $selected, private readonly bool $lock = false) {}

    public function forRow(array $row): ?Service
    {
        $date = $row['engagement_date'] ?? null;
        if (! $date || ! $this->selected) {
            return $this->selected;
        }

        $matches = $this->matches($date);
        if ($matches->count() !== 1) {
            throw new RuntimeException(sprintf('Ligne %s : %s pour la date d’engagement du %s. Vérifiez les périodes des prestations.',
                $row['row_number'] ?? '?', $matches->isEmpty() ? 'aucune fiche valable' : 'plusieurs variantes possibles', $date));
        }

        return $matches->first();
    }

    /** @return Collection<int, Service> */
    public function matches(?string $date): Collection
    {
        if (! $date || ! $this->selected) {
            return collect([$this->selected])->filter();
        }

        $this->periods ??= $this->datedVariants();

        return $this->periods->isEmpty()
            ? collect([$this->selected])
            : $this->periods->filter(fn (Service $service) => $service->coversEngagement($date));
    }

    private function datedVariants(): Collection
    {
        $code = self::family($this->selected->name);
        if (! $code) {
            return collect([$this->selected])->filter(fn (Service $service) => $service->valid_from || $service->valid_until);
        }

        return Service::query()->catalog()->where('type', $this->selected->type)
            ->where(fn ($query) => $query->whereNotNull('valid_from')->orWhereNotNull('valid_until'))
            ->when($this->lock, fn ($query) => $query->sharedLock())
            ->get()->filter(fn (Service $service) => self::family($service->name) === $code);
    }

    public static function family(string $name): ?string
    {
        $label = preg_replace('/[^A-Z0-9]+/', ' ', Str::upper(Str::ascii($name)));
        if (! preg_match('/\b(BAR|BAT|IND|AGRI?|RES|TRA) *([A-Z]{2,4}) *(\d{3})(?!\d)/', $label, $match)) {
            return null;
        }

        // A date changes a version, not the inspection phase or an after-sales visit.
        $phase = match (true) {
            (bool) preg_match('/(?:\b|(?<=\d))P(?:HASE)? *(\d+)\b/', $label, $number) => 'P'.$number[1],
            str_contains($label, 'AVANT TRAVAUX') => 'AVANT',
            str_contains($label, 'APRES TRAVAUX') => 'APRES',
            (bool) preg_match('/\bAUDIT\b/', $label) => 'AUDIT',
            default => '',
        };

        return implode('-', [$match[1], $match[2], $match[3], $phase, preg_match('/\bSAV\b/', $label) ? 'SAV' : '']);
    }
}
