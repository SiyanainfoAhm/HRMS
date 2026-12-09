<?php

namespace App\Console\Commands;

use App\Models\HrmsUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One-off data fix: set the start date of an employee's OPEN assignment of a named quarter, and remove any overlapping placeholder
 * assignment of the same employee (an assignment of a dummy quarter such as "Quarter 2" / "Q1- 400"). Identified by employee code and
 * quarter name. Dry run unless --apply; --apply asks you to type FIX. Refuses (changes nothing) if:
 *   - the employee does not have exactly one open assignment of that quarter;
 *   - another assignment of the same employee that overlaps the new period is of a real quarter (not a placeholder);
 *   - another employee holds the same quarter in the period that the new start date adds.
 * Also moves the quarter row's own assigned_from when it equals the old start. Rents, payroll master and payroll are not touched.
 * Writes an activity-log entry (action quarter.assignment_start_corrected) and a Laravel log entry (quarter-data-fix).
 *
 *   php artisan payroll:fix-assignment-start 042 B2/7 --from=2026-07-02 --user=admin@cirtindia.com
 */
class FixQuarterAssignmentStart extends Command
{
    protected $signature = 'payroll:fix-assignment-start
        {code : Employee code}
        {quarter : Quarter name, for example B2/7}
        {--from= : New start date (YYYY-MM-DD, required)}
        {--user= : Email or id of the audit user (required)}
        {--apply : Write (default is a dry run)}';

    protected $description = 'Set the start date of an open quarter assignment (employee code + quarter name); remove an overlapping placeholder assignment';

    private const PLACEHOLDERS = ['Quarter 2', 'Q1- 400'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $from = (string) $this->option('from');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $this->error('--from=YYYY-MM-DD is required.');

            return self::FAILURE;
        }
        $emp = DB::table('cirt_users')->where('employee_code', (string) $this->argument('code'))->get(['id', 'name', 'company_id', 'employee_code']);
        if ($emp->count() !== 1) {
            $this->error("Employee code '{$this->argument('code')}' matches {$emp->count()} users.");

            return self::FAILURE;
        }
        $emp = $emp->first();
        $u = (string) $this->option('user');
        $user = $u === '' ? null : HrmsUser::query()->where('company_id', $emp->company_id)->where(str_contains($u, '@') ? 'email' : 'id', $u)->first();
        if (! $user) {
            $this->error('--user (email or id) is required.');

            return self::FAILURE;
        }
        $rows = DB::table('cirt_quarter_assignments as a')->join('cirt_quarters as q', 'q.id', '=', 'a.quarter_id')
            ->where('a.employee_id', $emp->id)->orderBy('a.assigned_from')
            ->get(['a.id', 'a.quarter_id', 'a.assigned_from', 'a.assigned_to', 'a.rent_at_assignment', 'q.quarter_name']);
        $name = (string) $this->argument('quarter');
        $this->line(($apply ? 'APPLY' : 'DRY RUN')." employee {$emp->employee_code} ({$emp->name}), quarter {$name}, new start {$from}, audit user {$user->email}");
        $this->line('Assignments of this employee now:');
        foreach ($rows as $r) {
            $this->line(sprintf('  %-10s %s -> %s  rent_at_assignment %s%s', $r->quarter_name, $r->assigned_from, $r->assigned_to ?? 'open', number_format((float) $r->rent_at_assignment, 2), in_array($r->quarter_name, self::PLACEHOLDERS, true) ? '  [placeholder quarter]' : ''));
        }
        $targets = $rows->filter(fn ($r) => $r->quarter_name === $name && $r->assigned_to === null)->values();
        if ($targets->count() !== 1) {
            $this->error("Expected exactly one open assignment of {$name}, found {$targets->count()}. Nothing changed.");

            return self::FAILURE;
        }
        $t = $targets->first();
        $old = substr((string) $t->assigned_from, 0, 10);
        $problems = [];
        $remove = [];
        foreach ($rows as $r) {
            if ($r->id === $t->id) {
                continue;
            }
            $overlaps = $r->assigned_to === null || substr((string) $r->assigned_to, 0, 10) >= $from;
            if ($overlaps) {   // open-ended or ending on/after the new start: overlaps [from, open)
                if (in_array($r->quarter_name, self::PLACEHOLDERS, true)) {
                    $remove[] = $r;
                } else {
                    $problems[] = "another assignment ({$r->quarter_name} {$r->assigned_from} -> ".($r->assigned_to ?? 'open').') overlaps the new period and is not a placeholder';
                }
            }
        }
        $clash = DB::table('cirt_quarter_assignments')->where('quarter_id', $t->quarter_id)->where('employee_id', '!=', $emp->id)
            ->whereDate('assigned_from', '<', $old)->where(fn ($q) => $q->whereNull('assigned_to')->orWhereDate('assigned_to', '>=', $from))->count();
        if ($clash > 0) {
            $problems[] = "{$clash} assignment(s) of {$name} by other employees overlap the period {$from} .. {$old}";
        }
        if ($problems !== []) {
            $this->error('REFUSING, nothing changed:');
            foreach ($problems as $p) {
                $this->line(' - '.$p);
            }

            return self::FAILURE;
        }
        if ($old === $from && $remove === []) {
            $this->info("Already {$from}: nothing to do.");

            return self::SUCCESS;
        }
        $this->line("Change: {$name} assigned_from {$old} -> {$from}".($remove ? '; remove '.count($remove).' placeholder assignment(s): '.collect($remove)->map(fn ($r) => "{$r->quarter_name} {$r->assigned_from}")->implode(', ') : ''));
        if ($apply && $this->ask('Type FIX (capitals) to write this to the live database, anything else stops') !== 'FIX') {
            $this->warn('Stopped by you. Nothing was changed.');

            return self::FAILURE;
        }
        try {
            DB::beginTransaction();
            DB::table('cirt_quarter_assignments')->where('id', $t->id)->update(['assigned_from' => $from, 'updated_at' => now()]);
            $q = DB::table('cirt_quarters')->where('id', $t->quarter_id)->first(['assigned_from', 'assigned_employee_id']);
            if ($q && (string) $q->assigned_employee_id === (string) $emp->id && substr((string) $q->assigned_from, 0, 10) === $old) {
                DB::table('cirt_quarters')->where('id', $t->quarter_id)->update(['assigned_from' => $from, 'updated_at' => now()]);
            }
            foreach ($remove as $r) {
                DB::table('cirt_quarter_assignments')->where('id', $r->id)->delete();
            }
            $meta = ['employee_code' => $emp->employee_code, 'quarter' => $name, 'previous_assigned_from' => $old, 'new_assigned_from' => $from,
                'removed_placeholder_assignments' => collect($remove)->map(fn ($r) => ['quarter' => $r->quarter_name, 'from' => $r->assigned_from, 'to' => $r->assigned_to, 'rent' => $r->rent_at_assignment])->all()];
            DB::table('cirt_activity_logs')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $emp->company_id, 'actor_user_id' => $user->id, 'actor_role' => (string) ($user->role->value ?? 'admin'),
                'action' => 'quarter.assignment_start_corrected', 'outcome' => 'success', 'target_employee_user_id' => $emp->id,
                'field_changed' => 'assigned_from', 'changed_fields' => json_encode(['assigned_from']), 'previous_value' => json_encode($old), 'new_value' => json_encode($from),
                'metadata' => json_encode($meta), 'created_at' => now(),
            ]);
            Log::info('quarter-data-fix assignment start corrected', $meta);
            if ($apply) {
                DB::commit();
                $this->info("Saved. {$name} now starts {$from} for {$emp->employee_code}.");
            } else {
                DB::rollBack();
                $this->info('Dry run: rolled back, nothing saved.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Failed, rolled back: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
