<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\ProductImport;
use Modules\Catalog\Models\ProductImportError;

/** A product import with its counters and, when loaded, its row errors. */
class AdminProductImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ProductImport $import */
        $import = $this->resource;

        return [
            'id' => $import->public_id,
            'status' => $import->status->value,
            'file_name' => $import->file?->original_name,
            'total_rows' => $import->total_rows,
            'success_rows' => $import->success_rows,
            'failed_rows' => $import->failed_rows,
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
            'created_at' => $import->created_at->toIso8601String(),
            'errors' => $this->whenLoaded('errors', fn () => $import->errors->map(fn (ProductImportError $e) => [
                'row' => $e->source_row,
                'column' => $e->column_name,
                'message' => $e->message,
            ])->values()->all()),
        ];
    }
}
