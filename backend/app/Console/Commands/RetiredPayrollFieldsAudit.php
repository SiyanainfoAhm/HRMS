<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only. Reports every non-zero value of the three retired fields, "Special Pay" (SP Pay), "Std Licence Fee" and
 * "Telephone Allowance":
 *   - Special Pay / Std Licence Fee: the columns of generated payroll, Payroll Master and its history, and the keys in drafts,
 *     payroll audits, run revisions and draft audits;
 *   - Telephone Allowance: exactly what migration 2026_11_06_200000 checks, i.e. cirt_payroll_field_values and the telephone_allowance /
 *     telephoneAllowance key in EVERY json / text column of every cirt_* base table (drafts, generated payroll custom bags, payslip
 *     snapshots, run revisions, audits, settings), except the activity log and the field definitions themselves.
 *
 * It also prints an INFORMATION-ONLY line for "Advance" (a system deduction that has no Run Payroll line): every non-zero Advance in
 * Payroll Master (+ history), stored field values and any `advance` key of a json / text column. It never changes the exit code.
 *
 * Run it on a database BEFORE migrations 2026_11_06_100000 (Special Pay / Std Licence Fee) and 2026_11_06_200000 (Telephone Allowance):
 * the exit code is 1 and those migrations refuse to run while anything is listed. Move such amounts to Special Allowance first.
 */
class RetiredPayrollFieldsAudit extends Command
{
    protected $signature = 'payroll:retired-fields-audit';
    protected $description = 'Read-only: list non-zero Special Pay / Std Licence Fee values (must be empty before the removal migration)';

    /** Exact payload keys of the two retired fields. */
    public const KEYS = [
        'stdLicenceFee', 'std_licence_fee', 'std_licence_fee_amount', 'std_licence_fee_default', 'stdLicenceFeeDefault',
        'standard_licence_fee', 'standardLicenceFee',
        'spPay', 'spPayPaid', 'spPayActual', 'sp_pay', 'sp_pay_paid', 'sp_pay_actual',
    ];

    /** Telephone Allowance keys (same as migration 2026_11_06_200000). */
    public const TELEPHONE_KEYS = ['telephone_allowance', 'telephoneAllowance'];

    /** Tables never scanned for Telephone Allowance: activity history and the definition table (same as the migration). */
    private const TELEPHONE_SKIP = ['migrations', 'cirt_payroll_field_definitions', 'cirt_activity_logs', 'cirt_activity_log_details'];

    private const COLUMNS = [
        'cirt_monthly_payroll' => ['sp_pay_actual', 'sp_pay_paid', 'std_licence_fee_amount'],
        'cirt_payroll_master' => ['standard_licence_fee', 'std_licence_fee_default'],
        'cirt_payroll_master_history' => ['standard_licence_fee', 'std_licence_fee_default'],
    ];

    private const JSON_COLUMNS = [
        'cirt_payroll_draft_employees' => ['row_payload'],
        'cirt_monthly_payroll_audits' => ['before_payload', 'after_payload'],
        'cirt_payroll_run_revisions' => ['monthly_rows'],
        'cirt_payroll_draft_audits' => ['employee_snapshot'],
    ];

    /**
     * @param  list<string>|null  $keys  payload keys to look for (default: the Special Pay / Std Licence Fee keys)
     * @return list<string> paths of retired keys that carry a value other than 0 / empty
     */
    public static function nonZeroPaths(mixed $node, string $path = '', ?array $keys = null): array
    {
        $keys ??= self::KEYS;
        $out = [];
        if (is_object($node)) $node = (array) $node;
        if (! is_array($node)) return $out;
        foreach ($node as $key => $value) {
            $p = $path === '' ? (string) $key : $path.'.'.$key;
            if (in_array((string) $key, $keys, true) && self::hasValue($value)) $out[] = $p.' = '.json_encode($value);
            $out = [...$out, ...self::nonZeroPaths($value, $p, $keys)];
        }

        return $out;
    }

    private static function hasValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === false || $value === []) return false;
        if (is_object($value)) return (array) $value !== [];
        if (is_numeric($value)) return (float) $value != 0.0;

        return true;
    }

    /** @return list<string> one line per non-zero Telephone Allowance value, scanning exactly what migration 2026_11_06_200000 scans */
    private function telephoneFindings(): array
    {
        $found = [];
        if (Schema::hasTable('cirt_payroll_field_values')) {
            $n = 0;
            foreach (DB::table('cirt_payroll_field_values')->where('field_key', 'telephone_allowance')->get() as $row) {
                $n++;
                $v = trim((string) ($row->field_value ?? ''));
                if ($v !== '' && (! is_numeric($v) || (float) $v != 0.0)) $found[] = "cirt_payroll_field_values telephone_allowance, master {$row->payroll_master_id}: '{$v}'";
            }
            $this->line("cirt_payroll_field_values telephone_allowance: {$n} row(s)");
        }
        $columns = DB::select("select c.table_name, c.column_name from information_schema.columns c join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE' where c.table_schema = 'public' and c.table_name like 'cirt\\_%' and c.data_type in ('json','jsonb','text','character varying') order by 1, 2");
        $scanned = 0;
        $mentions = 0;
        foreach ($columns as $c) {
            if (in_array($c->table_name, self::TELEPHONE_SKIP, true)) continue;
            $scanned++;
            $rows = DB::table($c->table_name)->selectRaw("ctid::text as rid, \"{$c->column_name}\"::text as payload")->whereRaw("\"{$c->column_name}\"::text ~ ?", ['(telephone_allowance|telephoneAllowance)']);
            foreach ($rows->cursor() as $row) {
                $mentions++;
                $decoded = json_decode((string) $row->payload);
                if ($decoded === null) continue;
                foreach (self::nonZeroPaths($decoded, '', self::TELEPHONE_KEYS) as $path) $found[] = "{$c->table_name}.{$c->column_name} row {$row->rid}: {$path}";
            }
        }
        $this->line("Telephone Allowance: {$scanned} json/text columns scanned, {$mentions} row(s) mention the key");

        return $found;
    }

    /** Information only (never fails): non-zero Advance anywhere. */
    private function advanceInformation(): array
    {
        $lines = [];
        foreach (['cirt_payroll_master', 'cirt_payroll_master_history'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'advance')) continue;
            foreach (DB::table($table)->whereNotNull('advance')->where('advance', '<>', 0)->limit(100)->get() as $row) {
                $code = $row->employee_code ?? '?';
                $lines[] = "{$table}.advance = {$row->advance} (employee {$code})";
            }
        }
        if (Schema::hasTable('cirt_payroll_field_values')) {
            foreach (DB::table('cirt_payroll_field_values')->where('field_key', 'advance')->get() as $row) {
                $v = trim((string) ($row->field_value ?? ''));
                if ($v !== '' && (! is_numeric($v) || (float) $v != 0.0)) $lines[] = "cirt_payroll_field_values advance = '{$v}' (master {$row->payroll_master_id})";
            }
        }
        $columns = DB::select("select c.table_name, c.column_name from information_schema.columns c join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE' where c.table_schema = 'public' and c.table_name like 'cirt\\_%' and c.data_type in ('json','jsonb','text','character varying') order by 1, 2");
        foreach ($columns as $c) {
            if (in_array($c->table_name, self::TELEPHONE_SKIP, true)) continue;
            $rows = DB::table($c->table_name)->selectRaw("ctid::text as rid, \"{$c->column_name}\"::text as payload")->whereRaw("\"{$c->column_name}\"::text ~ ?", ['"advance"']);
            foreach ($rows->cursor() as $row) {
                $decoded = json_decode((string) $row->payload);
                if ($decoded === null) continue;
                foreach (self::nonZeroPaths($decoded, '', ['advance']) as $path) $lines[] = "{$c->table_name}.{$c->column_name} row {$row->rid}: {$path}";
            }
        }
        if ($lines === []) {
            $this->line('Advance (information only): no non-zero Advance anywhere.');
        } else {
            $this->warn('Advance (information only, does not fail the audit): '.count($lines).' non-zero value(s). Advance has no Run Payroll line yet:');
            foreach (array_slice($lines, 0, 50) as $l) $this->line('   ~ '.$l);
        }

        return $lines;
    }

    public function handle(): int
    {
        $found = [];
        $checked = 0;
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) continue;
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) { $this->line("{$table}.{$column}: column already dropped"); continue; }
                $checked++;
                $n = DB::table($table)->whereNotNull($column)->where($column, '<>', 0)->count();
                $total = DB::table($table)->count();
                $this->line("{$table}.{$column}: {$total} rows, {$n} non-zero");
                if ($n > 0) {
                    foreach (DB::table($table)->whereNotNull($column)->where($column, '<>', 0)->limit(100)->get() as $row) {
                        $found[] = "{$table}.{$column} = {$row->{$column}} (row ".($row->id ?? '?').')';
                    }
                }
            }
        }
        if (Schema::hasTable('cirt_payroll_field_values')) {
            foreach (DB::table('cirt_payroll_field_values')->whereIn('field_key', ['sp_pay', 'standard_licence_fee'])->get() as $row) {
                $v = trim((string) ($row->field_value ?? ''));
                if ($v !== '' && (! is_numeric($v) || (float) $v != 0.0)) $found[] = "cirt_payroll_field_values {$row->field_key}, master {$row->payroll_master_id}: '{$v}'";
            }
        }
        $pattern = '(stdLicenceFee|std_licence_fee|standard_licence_fee|standardLicenceFee|spPay|sp_pay)';
        foreach (self::JSON_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) continue;
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) continue;
                $rows = 0;
                foreach (DB::table($table)->selectRaw("id, \"{$column}\"::text as payload")->whereRaw("\"{$column}\"::text ~ ?", [$pattern])->cursor() as $row) {
                    $rows++;
                    $payload = json_decode((string) $row->payload);
                    foreach (self::nonZeroPaths($payload) as $path) $found[] = "{$table}.{$column} row {$row->id}: {$path}";
                }
                $this->line("{$table}.{$column}: {$rows} row(s) mention a retired key");
            }
        }

        // Telephone Allowance: everything migration 2026_11_06_200000 looks at.
        $telephone = $this->telephoneFindings();
        $found = [...$found, ...$telephone];
        // Advance: information only, never part of $found.
        $this->advanceInformation();

        if ($found === []) {
            $this->info('No non-zero Special Pay / Std Licence Fee / Telephone Allowance value anywhere. The removal migrations can run.');

            return self::SUCCESS;
        }
        $this->error(count($found).' non-zero value(s). Do NOT run the removal migrations; move these to Special Allowance first:');
        foreach (array_slice($found, 0, 200) as $line) $this->line(' - '.$line);

        return self::FAILURE;
    }
}
