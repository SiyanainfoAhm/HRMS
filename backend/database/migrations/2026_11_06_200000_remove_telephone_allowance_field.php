<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * CIRT: the "Telephone Allowance" payroll field is removed (it had no line on Run Payroll, so activating it changed nothing on
 * screen; special amounts go in Special Allowance).
 *
 * BACK UP THE DATABASE BEFORE RUNNING THIS.
 *
 * The migration refuses to run, changing nothing, when Telephone Allowance still carries a non-zero value in ANY json / text column
 * of a cirt_* table (drafts, generated payroll, payslip snapshots, run revisions, audits, settings) or in cirt_payroll_field_values.
 * Move such amounts to Special Allowance first, then run it again.
 *
 * It then deletes the field definition and its (zero / empty) stored values, and strips the key from OPEN, editable data only:
 * draft rows, draft / payroll audits' payloads, run revisions' working copies and CPF basis lists. Generated and finalized payroll rows
 * are history and are never rewritten (a zero key left there is harmless: exports show unknown keys after the fixed columns).
 */
return new class extends Migration
{
    private const KEYS = ['telephone_allowance', 'telephoneAllowance'];
    private const FIELD_KEY = 'telephone_allowance';

    /** table => json columns that are stripped (open / editable data only). */
    private const STRIP_COLUMNS = [
        'cirt_payroll_draft_employees' => ['row_payload'],
        'cirt_payroll_calculation_settings' => ['cpf_basis_field_keys'],
        'cirt_payroll_master' => ['cpf_basis_field_keys_override'],
        'cirt_payroll_master_history' => ['cpf_basis_field_keys_override'],
    ];

    /** Tables never scanned: history of what was once saved, and the definition table itself. */
    private const SKIP_SCAN = ['migrations', 'cirt_payroll_field_definitions', 'cirt_activity_logs', 'cirt_activity_log_details'];

    public function up(): void
    {
        $problems = $this->nonZeroValues();
        if ($problems !== []) {
            throw new RuntimeException(
                "Telephone Allowance still carries values; nothing was changed. Move them to Special Allowance first:\n - "
                .implode("\n - ", array_slice($problems, 0, 50)).(count($problems) > 50 ? "\n - ... and ".(count($problems) - 50).' more' : '')
            );
        }

        DB::transaction(function (): void {
            if (Schema::hasTable('cirt_payroll_field_values')) {
                DB::table('cirt_payroll_field_values')->where('field_key', self::FIELD_KEY)->delete();
            }
            if (Schema::hasTable('cirt_payroll_field_definitions')) {
                DB::table('cirt_payroll_field_definitions')->where('field_key', self::FIELD_KEY)->delete();
            }
            foreach (self::STRIP_COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    $this->stripColumn($table, $column);
                }
            }
        });
    }

    /** Structure only: puts the system field definition back (no stored values existed). */
    public function down(): void
    {
        if (! Schema::hasTable('cirt_payroll_field_definitions') || ! Schema::hasTable('cirt_institute')) {
            return;
        }
        foreach (DB::table('cirt_institute')->pluck('id') as $companyId) {
            if (DB::table('cirt_payroll_field_definitions')->where('company_id', $companyId)->where('field_key', self::FIELD_KEY)->exists()) {
                continue;
            }
            DB::table('cirt_payroll_field_definitions')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'field_label' => 'Telephone Allowance', 'field_key' => self::FIELD_KEY,
                'field_group' => 'earnings', 'field_type' => 'number', 'calculation_type' => 'manual_entry', 'default_value' => null,
                'is_required' => false, 'show_in_payroll_master' => true, 'show_in_run_payroll' => true, 'show_in_salary_slip' => true,
                'include_in_total_earnings' => true, 'include_in_total_deductions' => false,
                'is_system' => true, 'is_active' => true, 'display_order' => 82, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @return list<string> */
    private function nonZeroValues(): array
    {
        $found = [];
        if (Schema::hasTable('cirt_payroll_field_values')) {
            foreach (DB::table('cirt_payroll_field_values')->where('field_key', self::FIELD_KEY)->get() as $row) {
                $v = trim((string) ($row->field_value ?? ''));
                if ($v !== '' && (! is_numeric($v) || (float) $v != 0.0)) $found[] = "cirt_payroll_field_values master {$row->payroll_master_id}: '{$v}'";
            }
        }
        // Base tables only (views have no row id and only repeat what their tables hold).
        $columns = DB::select("select c.table_name, c.column_name from information_schema.columns c join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE' where c.table_schema = 'public' and c.table_name like 'cirt\\_%' and c.data_type in ('json','jsonb','text','character varying') order by 1, 2");
        foreach ($columns as $c) {
            if (in_array($c->table_name, self::SKIP_SCAN, true)) continue;
            $rows = DB::table($c->table_name)->selectRaw("ctid::text as rid, \"{$c->column_name}\"::text as payload")->whereRaw("\"{$c->column_name}\"::text ~ ?", ['(telephone_allowance|telephoneAllowance)']);
            foreach ($rows->cursor() as $row) {
                $decoded = json_decode((string) $row->payload);
                if ($decoded === null) continue;
                foreach ($this->nonZeroPaths($decoded, '') as $path) $found[] = "{$c->table_name}.{$c->column_name} row {$row->rid}: {$path}";
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function nonZeroPaths(mixed $node, string $path): array
    {
        $out = [];
        if (is_object($node)) $node = (array) $node;
        if (! is_array($node)) return $out;
        foreach ($node as $key => $value) {
            $p = $path === '' ? (string) $key : $path.'.'.$key;
            if (in_array((string) $key, self::KEYS, true) && $this->hasValue($value)) $out[] = $p.' = '.json_encode($value);
            $out = [...$out, ...$this->nonZeroPaths($value, $p)];
        }

        return $out;
    }

    private function hasValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === false || $value === []) return false;
        if (is_object($value)) return (array) $value !== [];
        if (is_numeric($value)) return (float) $value != 0.0;

        return true;
    }

    private function stripColumn(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) return;
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        $rows = DB::table($table)->selectRaw("id, \"{$column}\"::text as payload")->whereRaw("\"{$column}\"::text ~ ?", ['(telephone_allowance|telephoneAllowance)'])->get();
        foreach ($rows as $row) {
            $original = json_decode((string) $row->payload); // objects stay objects: an empty {} is not turned into []
            if ($original === null) continue;
            $before = json_encode($original, $flags);
            $new = json_encode($this->strip(json_decode((string) $row->payload)), $flags); // strip() edits in place: work on a second copy
            if ($new !== false && $new !== $before) {
                DB::table($table)->where('id', $row->id)->update([$column => $new]);
            }
        }
    }

    private function strip(mixed $node): mixed
    {
        if (is_object($node)) {
            foreach (array_keys(get_object_vars($node)) as $key) {
                if (in_array((string) $key, self::KEYS, true)) {
                    unset($node->{$key});
                } else {
                    $node->{$key} = $this->strip($node->{$key});
                }
            }

            return $node;
        }
        if (is_array($node)) {
            $isList = array_is_list($node);
            $node = array_map(fn ($v) => $this->strip($v), $node);
            if ($isList) {
                $node = array_values(array_filter($node, fn ($v) => ! (is_string($v) && $v === self::FIELD_KEY)));
            }

            return $node;
        }

        return $node;
    }
};
