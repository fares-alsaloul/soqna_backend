<?php

namespace Tests\Feature\Catalog;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductPrice;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Feature\Auth\AuthTestCase;

/** P09 batch 5: product import from Excel and CSV with row errors (D-38). */
class ProductImportTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Category::factory()->create(['slug' => 'kitchen']);
        $this->actingAsStaff($this->userWithRoles(['products_manager']));
    }

    /** @param  list<list<string|int|float|null>>  $rows */
    private function csv(array $rows): UploadedFile
    {
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }
        rewind($handle);

        return UploadedFile::fake()->createWithContent('products.csv', (string) stream_get_contents($handle));
    }

    /** @param  list<list<string|int|float|null>>  $rows */
    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return new UploadedFile($path, 'products.xlsx', null, null, true);
    }

    private function upload(UploadedFile $file): string
    {
        return $this->post('/api/v1/admin/product-imports', ['file' => $file], self::ORIGIN)->assertStatus(202)->json('data.id');
    }

    public function test_excel_import_creates_draft_products_with_prices(): void
    {
        $id = $this->upload($this->xlsx([
            ['sku', 'slug', 'category_slug', 'name_ar', 'name_en', 'barcode', 'price_yer', 'price_sar', 'is_marketable'],
            ['KT-1', 'pot-1', 'kitchen', 'قدر', 'Pot', '6281000000011', 15000, 100.5, 1],
            ['KT-2', 'pan-1', 'kitchen', 'مقلاة', null, null, 9000, null, 0],
        ]));

        $this->getJson("/api/v1/admin/product-imports/{$id}", self::ORIGIN)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.success_rows', 2)
            ->assertJsonPath('data.failed_rows', 0)
            ->assertJsonPath('data.errors', []);

        $pot = Product::query()->where('sku', 'KT-1')->firstOrFail();
        $this->assertSame(ProductStatus::Draft, $pot->status);
        $this->assertTrue($pot->is_marketable);
        $this->assertSame('6281000000011', $pot->barcode);
        // D-164: only price_yer is used; a price_sar column from an older template is ignored.
        $this->assertSame(['YER' => '15000.00'], ProductPrice::query()->where('product_id', $pot->id)->orderBy('currency')->pluck('amount', 'currency')->all());
    }

    public function test_csv_rows_with_errors_are_reported_and_valid_rows_saved(): void
    {
        Product::factory()->create(['sku' => 'EXIST']);

        $id = $this->upload($this->csv([
            ['sku', 'slug', 'category_slug', 'name_ar', 'price_yer'],
            ['OK-1', 'ok-1', 'kitchen', 'صالح', '1000'],
            ['EXIST', 'dup-sku', 'kitchen', 'مكرر', '1000'],
            ['NO-CAT', 'no-cat', 'missing', 'بلا قسم', ''],
            ['NO-NAME', 'no-name', 'kitchen', '', ''],
            ['BAD-PRICE', 'bad-price', 'kitchen', 'سعر خاطئ', '10.5'],
        ]));

        $response = $this->getJson("/api/v1/admin/product-imports/{$id}", self::ORIGIN)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_rows', 5)
            ->assertJsonPath('data.success_rows', 1)
            ->assertJsonPath('data.failed_rows', 4);

        $errors = collect($response->json('data.errors'))->map(fn ($e) => $e['row'].':'.$e['column'])->all();
        $this->assertSame(['3:sku', '4:category_slug', '5:name_ar', '6:price'], $errors);

        // A failed price rolls the whole row back: no product without its price.
        $this->assertFalse(Product::query()->where('sku', 'BAD-PRICE')->exists());
        $this->assertTrue(Product::query()->where('sku', 'OK-1')->exists());
    }

    public function test_missing_columns_fail_the_import(): void
    {
        $id = $this->upload($this->csv([['sku', 'name_ar'], ['A', 'أ']]));

        $this->getJson("/api/v1/admin/product-imports/{$id}", self::ORIGIN)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.errors.0.column', 'slug,category_slug');
        $this->assertSame(0, Product::query()->count());
    }

    public function test_file_type_is_checked_and_stored_privately(): void
    {
        $this->post('/api/v1/admin/product-imports', ['file' => UploadedFile::fake()->image('x.png')], self::ORIGIN)->assertUnprocessable();

        $this->upload($this->csv([['sku', 'slug', 'category_slug', 'name_ar'], ['A-1', 'a-1', 'kitchen', 'أ']]));
        $this->assertDatabaseHas('private_files', ['purpose' => 'product_import', 'disk' => 'local']);
        $this->assertCount(1, Storage::disk('local')->allFiles('product-imports'));
    }

    public function test_import_needs_products_manage(): void
    {
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->post('/api/v1/admin/product-imports', ['file' => $this->csv([['sku']])], self::ORIGIN)->assertForbidden();

        $this->bearer($this->userWithRoles(['reseller']))
            ->post('/api/v1/admin/product-imports', ['file' => $this->csv([['sku']])], ['Accept' => 'application/json'])->assertForbidden();
    }
}
