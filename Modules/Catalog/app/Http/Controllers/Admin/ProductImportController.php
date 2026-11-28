<?php

namespace Modules\Catalog\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Catalog\Http\Resources\Admin\AdminProductImportResource;
use Modules\Catalog\Models\ProductImport;
use Modules\Catalog\Services\ProductImportService;

/** Product import from Excel or CSV in the admin panel (products.manage, D-38). */
class ProductImportController extends Controller
{
    public function __construct(private readonly ProductImportService $imports) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(AdminProductImportResource::collection(
            ProductImport::query()->with('file')->orderByDesc('id')->paginate(20),
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            // xlsx is a zip; csv is plain text. Both are checked by content (finfo), then parsed by the job.
            'file' => ['required', 'file', 'max:10240', 'mimes:xlsx,csv,txt'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $import = $this->imports->start($file);

        return ApiResponse::success(new AdminProductImportResource($import->load('file')), status: 202);
    }

    public function show(ProductImport $productImport): JsonResponse
    {
        $productImport->load(['file', 'errors' => fn ($q) => $q->orderBy('source_row')->orderBy('id')]);

        return ApiResponse::success(new AdminProductImportResource($productImport));
    }
}
