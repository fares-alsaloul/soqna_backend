<?php

namespace Modules\Catalog\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Catalog\Enums\ProductImportStatus;
use Modules\Catalog\Jobs\ProcessProductImport;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\ProductImport;
use Modules\Catalog\Models\ProductImportError;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Product import from Excel (.xlsx) or CSV (D-38).
 *
 * The file is kept as a private file; a queued job reads the first sheet. Row 1 is the header.
 * Every row is checked on its own: valid rows create a draft product with its prices, invalid
 * rows are recorded in product_import_errors with the row number and the column. Nothing is
 * overwritten: a row whose SKU, barcode or slug exists already fails.
 */
class ProductImportService
{
    public const MAX_ROWS = 5000;

    public const REQUIRED_COLUMNS = ['sku', 'slug', 'category_slug', 'name_ar'];

    public const OPTIONAL_COLUMNS = [
        'barcode', 'short_description_ar', 'description_ar',
        'name_en', 'short_description_en', 'description_en',
        'price_yer', 'price_sar', 'price_usd', 'is_marketable',
    ];

    private const DISK = 'local';

    public function __construct(
        private readonly ProductService $products,
        private readonly PricingService $pricing,
    ) {}

    public function start(UploadedFile $upload): ProductImport
    {
        $extension = strtolower($upload->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $path = 'product-imports/'.Str::lower((string) Str::ulid()).'.'.$extension;
        Storage::disk(self::DISK)->put($path, (string) file_get_contents($upload->getRealPath()));

        $import = DB::transaction(function () use ($upload, $path): ProductImport {
            $file = new PrivateFile;
            $file->forceFill([
                'purpose' => PrivateFilePurpose::ProductImport,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => Str::limit($upload->getClientOriginalName(), 250, ''),
                'mime_type' => (string) $upload->getMimeType(),
                'size_bytes' => (int) $upload->getSize(),
                'sha256' => hash_file('sha256', $upload->getRealPath()),
                'uploaded_by' => Auth::id(),
            ])->save();

            $import = new ProductImport;
            $import->forceFill([
                'file_id' => $file->id,
                'status' => ProductImportStatus::Pending,
                'created_by' => Auth::id(),
            ])->save();

            return $import;
        });

        ProcessProductImport::dispatch($import->id)->afterCommit();

        return $import->refresh();
    }

    /** Runs the import (called by the job, as the admin who started it). */
    public function process(ProductImport $import): void
    {
        $import->forceFill(['status' => ProductImportStatus::Processing, 'started_at' => now()])->save();

        try {
            $rows = $this->readRows($import);
        } catch (Throwable) {
            $this->fail($import, 0, null, __('catalog.import_unreadable'));

            return;
        }

        $header = array_map(fn ($h) => Str::of((string) $h)->trim()->lower()->replace(' ', '_')->toString(), array_shift($rows) ?? []);
        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, $header));
        if ($missing !== []) {
            $this->fail($import, 1, implode(',', $missing), __('catalog.import_missing_columns', ['columns' => implode(', ', $missing)]));

            return;
        }

        $rows = array_filter($rows, fn (array $row) => implode('', array_map(fn ($v) => trim((string) $v), $row)) !== '');
        if (count($rows) > self::MAX_ROWS) {
            $this->fail($import, 0, null, __('catalog.import_too_many_rows', ['max' => self::MAX_ROWS]));

            return;
        }

        $creator = User::query()->find($import->created_by);
        if ($creator !== null) {
            Auth::setUser($creator);
        }

        $success = 0;
        $failed = 0;
        foreach ($rows as $index => $values) {
            // array_shift re-indexes from 0, so data index 0 is sheet row 2 (row 1 is the header).
            $sourceRow = $index + 2;
            $data = [];
            foreach ($header as $i => $column) {
                if ($column !== '') {
                    $data[$column] = $this->cell($values[$i] ?? null);
                }
            }

            $errors = $this->importRow($data);
            if ($errors === []) {
                $success++;

                continue;
            }

            $failed++;
            foreach ($errors as $column => $message) {
                $this->recordError($import, $sourceRow, $column, $message);
            }
        }

        // A queue worker runs many jobs: do not keep acting as this admin.
        Auth::forgetUser();

        $import->forceFill([
            'status' => ProductImportStatus::Completed,
            'total_rows' => $success + $failed,
            'success_rows' => $success,
            'failed_rows' => $failed,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, string|null>  $data
     * @return array<string, string> column => first error
     */
    private function importRow(array $data): array
    {
        $validator = Validator::make($data, [
            'sku' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/', 'unique:products,barcode'],
            'slug' => ['required', 'string', 'max:190', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:products,slug'],
            'category_slug' => ['required', 'string', 'exists:categories,slug'],
            'name_ar' => ['required', 'string', 'max:255'],
            'short_description_ar' => ['nullable', 'string', 'max:500'],
            'description_ar' => ['nullable', 'string', 'max:20000'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'short_description_en' => ['nullable', 'string', 'max:500'],
            'description_en' => ['nullable', 'string', 'max:20000'],
            'is_marketable' => ['nullable', 'in:0,1,yes,no,true,false'],
        ]);

        if ($validator->fails()) {
            return array_map(fn (array $messages) => (string) $messages[0], $validator->errors()->toArray());
        }

        $translations = ['ar' => [
            'name' => (string) $data['name_ar'],
            'short_description' => $data['short_description_ar'] ?? null,
            'description' => $data['description_ar'] ?? null,
        ]];
        if (($data['name_en'] ?? null) !== null) {
            $translations['en'] = [
                'name' => (string) $data['name_en'],
                'short_description' => $data['short_description_en'] ?? null,
                'description' => $data['description_en'] ?? null,
            ];
        }

        try {
            DB::transaction(function () use ($data, $translations): void {
                $product = $this->products->create([
                    'sku' => $data['sku'],
                    'barcode' => $data['barcode'] ?? null,
                    'slug' => $data['slug'],
                    'category_id' => Category::query()->where('slug', $data['category_slug'])->value('id'),
                    'is_marketable' => in_array(strtolower((string) ($data['is_marketable'] ?? '0')), ['1', 'yes', 'true'], true),
                ], $translations);

                // D-164: only the YER price is entered; price_sar and price_usd from older templates are ignored.
                $amount = $data['price_yer'] ?? null;
                if ($amount !== null) {
                    $this->pricing->setPrice($product, PricingService::BASE_CURRENCY, $amount);
                }
            });
        } catch (ApiException $e) {
            $column = (string) (array_key_first($e->errors) ?? 'row');
            $message = $e->errors[$column][0] ?? __($e->translationKey);

            return [$column === 'amount' ? 'price' : $column => (string) $message];
        } catch (QueryException) {
            // For example a duplicate SKU written by someone else between the check and the insert.
            return ['row' => __('catalog.import_row_failed')];
        }

        return [];
    }

    /** @return list<list<mixed>> */
    private function readRows(ProductImport $import): array
    {
        /** @var PrivateFile $file */
        $file = $import->file;
        $path = Storage::disk($file->disk)->path($file->path);
        $reader = str_ends_with($file->path, '.csv') ? new CsvReader : new XlsxReader;
        $reader->open($path);

        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                    if (count($rows) > self::MAX_ROWS + 1) {
                        break 2;
                    }
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    private function cell(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_float($value)) {
            // Excel stores numbers as floats: 15000.0 -> "15000", 100.5 -> "100.5".
            $value = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function fail(ProductImport $import, int $row, ?string $column, string $message): void
    {
        $this->recordError($import, $row, $column, $message);
        $import->forceFill(['status' => ProductImportStatus::Failed, 'finished_at' => now()])->save();
    }

    private function recordError(ProductImport $import, int $row, ?string $column, string $message): void
    {
        $error = new ProductImportError;
        $error->forceFill([
            'import_id' => $import->id,
            'source_row' => $row,
            'column_name' => $column,
            'message' => Str::limit($message, 490),
            'created_at' => now(),
        ])->save();
    }
}
