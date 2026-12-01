<?php

namespace App\Jobs;

use App\Services\GlobalPlus\DossierGlobalPlus;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class ExportDossierToGlobalPlus implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $operationId, public readonly string $token, public readonly array $choices, public readonly bool $documentsOnly) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('global-plus-dossier:'.$this->operationId))->releaseAfter(15)->expireAfter(330)];
    }

    public function handle(DossierGlobalPlus $service): void
    {
        $service->execute($this->operationId, $this->token, $this->choices, $this->documentsOnly);
    }

    public function failed(): void
    {
        app(DossierGlobalPlus::class)->fail($this->operationId, $this->token);
    }
}
