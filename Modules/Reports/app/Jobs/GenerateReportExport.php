<?php

namespace Modules\Reports\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Reports\Services\ReportService;
use Throwable;

/**
 * Builds a report as CSV on the queue (D-154): UTF-8 with a BOM (Arabic in spreadsheet programs), one row per
 * report row, nested values flattened as "key.sub". Stored as a private file; the status is kept in the cache
 * under the export id for the requester.
 */
class GenerateReportExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** @param  array<string, mixed>  $filters  ISO dates for from/to */
    public function __construct(
        public readonly string $exportId,
        public readonly string $report,
        public readonly array $filters,
        public readonly int $userId,
    ) {}

    public static function cacheKey(string $exportId): string
    {
        return 'report-export:'.$exportId;
    }

    public function handle(ReportService $reports): void
    {
        $ttl = now()->addHours((int) config('souqna.reports.export_ttl_hours', 24));
        $state = ['status' => 'processing', 'report' => $this->report, 'user_id' => $this->userId, 'file_id' => null, 'error' => null];
        Cache::put(self::cacheKey($this->exportId), $state, $ttl);

        $path = 'report-exports/'.Str::lower((string) Str::ulid()).'.csv';
        $tmp = tmpfile();
        try {
            $filters = $this->filters;
            $filters['from'] = CarbonImmutable::parse($filters['from']);
            $filters['to'] = CarbonImmutable::parse($filters['to']);
            $rows = $reports->run($this->report, $filters)['rows'];

            fwrite($tmp, "\xEF\xBB\xBF");
            $flat = array_map(fn (array $row): array => self::flatten($row), $rows);
            $headers = [];
            foreach ($flat as $row) {
                foreach (array_keys($row) as $key) {
                    $headers[$key] = true;
                }
            }
            $headers = array_keys($headers);
            fputcsv($tmp, $headers, ',', '"', '');
            foreach ($flat as $row) {
                fputcsv($tmp, array_map(fn (string $h) => self::cell($row[$h] ?? null), $headers), ',', '"', '');
            }
            rewind($tmp);
            Storage::disk('local')->put($path, $tmp);
            $size = (int) Storage::disk('local')->size($path);

            $file = new PrivateFile;
            $file->forceFill([
                'purpose' => PrivateFilePurpose::ReportExport,
                'disk' => 'local',
                'path' => $path,
                'original_name' => $this->report.'-'.now()->format('Ymd-His').'.csv',
                'mime_type' => 'text/csv',
                'size_bytes' => max($size, 1),
                'sha256' => hash('sha256', (string) Storage::disk('local')->get($path)),
                'uploaded_by' => $this->userId,
                'delete_after' => $ttl,
            ])->save();

            Cache::put(self::cacheKey($this->exportId), array_merge($state, ['status' => 'ready', 'file_id' => $file->id]), $ttl);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            Cache::put(self::cacheKey($this->exportId), array_merge($state, ['status' => 'failed', 'error' => 'export_failed']), $ttl);
            report($e);
        } finally {
            fclose($tmp);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function flatten(array $row, string $prefix = ''): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $out += self::flatten($value, $name);
            } else {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    private static function cell(mixed $value): string
    {
        $text = match (true) {
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };

        // Spreadsheet formula injection: a cell starting with = + - @ is read as text.
        return preg_match('/^[=+\-@]/', $text) === 1 && ! is_numeric($text) ? "'".$text : $text;
    }
}
