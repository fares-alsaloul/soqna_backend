<?php

namespace Modules\Catalog\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Catalog\Enums\ProductImportStatus;
use Modules\Catalog\Models\ProductImport;
use Modules\Catalog\Services\ProductImportService;

/** Processes one product import file (D-38). Runs once: a retry could create rows twice. */
class ProcessProductImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $importId) {}

    public function handle(ProductImportService $service): void
    {
        $import = ProductImport::query()->find($this->importId);
        if ($import === null || $import->status !== ProductImportStatus::Pending) {
            return;
        }

        $service->process($import);
    }
}
