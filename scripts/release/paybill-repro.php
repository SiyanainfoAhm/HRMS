<?php
// Read-only check: builds the Paybill for one month exactly like the download does and prints the real error.
// Run from the backend folder:  php ..\paybill-repro.php 2026 11
require __DIR__.'/backend/vendor/autoload.php';
$app = require __DIR__.'/backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\PostPayrollDownloadService;
use Illuminate\Support\Facades\DB;

$year = (int) ($argv[1] ?? 2026);
$month = (int) ($argv[2] ?? 11);
$ym = $year * 100 + $month;
$svc = app(PostPayrollDownloadService::class);

echo 'temp dir: ', sys_get_temp_dir(), ' writable=', is_writable(sys_get_temp_dir()) ? 'yes' : 'NO', PHP_EOL;
echo 'memory_limit=', ini_get('memory_limit'), ' max_execution_time=', ini_get('max_execution_time'), PHP_EOL;

$companies = DB::table('cirt_monthly_payroll')->whereDate('month_year', sprintf('%04d-%02d-01', $year, $month))
    ->distinct()->pluck('company_id');
foreach ($companies as $companyId) {
    $t = microtime(true);
    try {
        $rows = $svc->rows((string) $companyId, $ym, $ym);
        echo "company $companyId: ", count($rows), ' rows', PHP_EOL;
        $book = $svc->buildPaybill($rows, $ym, $svc->hiddenExcelFieldKeys((string) $companyId));
        $path = $svc->save($book);
        echo 'OK  ', $path, '  ', filesize($path), ' bytes  ', round(microtime(true) - $t, 1), 's', PHP_EOL;
        @unlink($path);
    } catch (Throwable $e) {
        echo 'FAILED: ', get_class($e), ': ', $e->getMessage(), PHP_EOL;
        echo '  at ', $e->getFile(), ':', $e->getLine(), PHP_EOL;
        foreach (array_slice($e->getTrace(), 0, 6) as $f) {
            echo '    ', $f['file'] ?? '?', ':', $f['line'] ?? '?', ' ', $f['function'] ?? '', PHP_EOL;
        }
    }
}
echo 'peak memory: ', round(memory_get_peak_usage(true) / 1048576), ' MB', PHP_EOL;
