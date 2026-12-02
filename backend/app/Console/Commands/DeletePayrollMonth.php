<?php

namespace App\Console\Commands;

use App\Console\Concerns\TakesVerifiedPgDump;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Deletes one payroll month completely so it can be run again from scratch: the generated run (payroll period,
 * payslips, monthly salary rows, their amendment audits, run revisions, edit locks, per-period field values) and every
 * draft of that month (any status, with its employee rows).
 *
 * Arrears: batches created for this month's run are deleted (Generate builds them again). Arrear lines of EARLIER
 * batches that this run paid go back to UNPAID (paid / included columns cleared, back on their own batch's period), so
 * the next run pays them again instead of losing them.
 *
 * Kept: the Activity Log (its links to the deleted rows become empty, as the foreign keys say) and the draft
 * reset / save history. One "Payroll Reset" activity entry records what was deleted.
 *
 * Refuses when a LATER month has generated payroll (delete that first) or when the month is locked.
 * Dry run (default) does the real deletes inside a transaction, checks the month is empty, and rolls back.
 * --apply asks you to type DELETE <MONTH> <YEAR>, takes a verified pg_dump, then deletes in one transaction.
 */
class DeletePayrollMonth extends Command
{
    use TakesVerifiedPgDump;

    protected $signature = 'payroll:delete-month
        {--year= : Payroll year (required)}
        {--month= : Payroll month 1-12 (required)}
        {--company= : Company id (only if several companies have data for that month)}
        {--user= : Email or id of the admin recorded in the activity log (required)}
        {--note= : Reason stored in the activity log}
        {--backup-dir= : Where the pre-delete dump goes (default storage/app/payroll-delete-backups)}
        {--pg-dump= : Path to pg_dump.exe}
        {--apply : Delete (default is a dry run)}';

    protected $description = 'Delete a payroll month: generated run, payslips, monthly salary rows, drafts; unpay its arrears (dry run; typed confirmation; own backup)';

    public function handle(): int
    {
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return $this->refuse('Pass --year and --month (1-12).');
        }
        $start = sprintf('%04d-%02d-01', $year, $month);
        $label = date('F Y', strtotime($start));

        $companyId = $this->resolveCompany($year, $month, $start);
        if ($companyId === null) {
            return self::FAILURE;
        }
        $user = $this->resolveUser($companyId);
        if ($user === null) {
            return self::FAILURE;
        }

        $periods = DB::table('cirt_payroll_periods')->where('company_id', $companyId)->whereDate('period_start', $start)->get();
        $periodIds = $periods->pluck('id')->map(fn ($id) => (string) $id)->all();

        // Guards: a later generated month was calculated on top of this one; a locked month was closed on purpose.
        $later = DB::table('cirt_payroll_periods as p')
            ->where('p.company_id', $companyId)->whereDate('p.period_start', '>', $start)
            ->whereExists(fn ($q) => $q->from('cirt_payslips as s')->whereColumn('s.payroll_period_id', 'p.id'))
            ->orderBy('p.period_start')->value('p.period_name');
        if ($later !== null) {
            return $this->refuse("Payroll for a later month ({$later}) is generated. Delete that month first; nothing was changed.");
        }
        if ($periods->contains(fn ($p) => (bool) $p->is_locked)) {
            return $this->refuse("{$label} is locked. Unlock the period first; nothing was changed.");
        }

        $plan = $this->plan($companyId, $year, $month, $start, $periodIds);
        $this->printPlan($label, $periods, $plan, $user);

        if ($plan['empty']) {
            $this->info("Nothing to delete for {$label}.");

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $backup = null;
        if ($apply) {
            $phrase = 'DELETE '.strtoupper(date('F Y', strtotime($start)));
            if ($this->ask("Type {$phrase} (capitals) to take the backup and delete {$label} from this database, anything else stops") !== $phrase) {
                return $this->refuse('Not confirmed. Nothing was changed.');
            }
            $backup = $this->takeVerifiedPgDump('delete-'.$year.'-'.sprintf('%02d', $month), storage_path('app/payroll-delete-backups'));
            if ($backup === null) {
                return self::FAILURE;
            }
        }

        DB::beginTransaction();
        try {
            $done = $this->delete($companyId, $year, $month, $start, $periodIds, $plan);
            $left = $this->remaining($companyId, $year, $month, $start, $periodIds, $plan);
            if ($left !== []) {
                DB::rollBack();

                return $this->refuse('REFUSING, rolled back (nothing deleted): still present after the delete: '.json_encode($left));
            }

            if (! $apply) {
                DB::rollBack();
                $this->info("Dry run: the delete ran and left {$label} empty, then was rolled back. Nothing was changed (no backup taken).");
                $this->line('Run again with --apply to delete for real.');

                return self::SUCCESS;
            }

            $meta = [
                'deleted' => $done, 'periods' => $periods->map(fn ($p) => ['id' => $p->id, 'name' => $p->period_name])->all(),
                'monthlyTotals' => $plan['totals'], 'backup' => $backup, 'reason' => $this->note($label),
            ];
            DB::table('cirt_activity_logs')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'actor_user_id' => $user->id, 'actor_role' => (string) ($user->role ?? 'admin'),
                'action' => 'payroll.reset', 'outcome' => 'success', 'payroll_year' => $year, 'payroll_month' => $month,
                'field_changed' => 'payroll', 'changed_fields' => json_encode(['payslips', 'monthlyPayroll', 'drafts', 'arrears']),
                'previous_value' => json_encode($plan['totals']), 'new_value' => json_encode(['employees' => 0]),
                'metadata' => json_encode($meta), 'created_at' => now(),
            ]);
            DB::commit();
            Log::warning('payroll month deleted', $meta);
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->refuse('Failed, rolled back (nothing deleted): '.$e->getMessage());
        }

        $left = $this->remaining($companyId, $year, $month, $start, $periodIds, $plan);
        if ($left !== []) {
            $this->error('Post-check: still present: '.json_encode($left));

            return self::FAILURE;
        }
        $this->info("Deleted {$label}. Post-check: no period, payslip, monthly salary row, draft or arrear batch of {$label} remains.");
        $this->line("Backup: {$backup['path']} (SHA-256 {$backup['hash']}).");

        return self::SUCCESS;
    }

    /** @param list<string> $periodIds */
    private function plan(string $companyId, int $year, int $month, string $start, array $periodIds): array
    {
        $monthlyIds = DB::table('cirt_monthly_payroll')->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereIn('payroll_period_id', $periodIds)->orWhereDate('month_year', $start))
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $payslipIds = DB::table('cirt_payslips')->whereIn('payroll_period_id', $periodIds)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $drafts = DB::table('cirt_payroll_drafts')->where('company_id', $companyId)->where('payroll_year', $year)->where('payroll_month', $month)
            ->orderBy('created_at')->get(['id', 'status', 'version']);
        $draftIds = $drafts->pluck('id')->map(fn ($id) => (string) $id)->all();
        $batchIds = DB::table('cirt_payroll_arrear_batches')->where('company_id', $companyId)
            ->where(fn ($q) => $q->where(fn ($q2) => $q2->where('run_year', $year)->where('run_month', $month))->orWhereIn('payroll_period_id', $periodIds))
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $unpay = DB::table('cirt_payroll_arrear_lines as l')
            ->leftJoin('cirt_users as u', 'u.id', '=', 'l.employee_user_id')
            ->whereNotIn('l.arrear_batch_id', $batchIds)
            ->where(fn ($q) => $q->whereIn('l.paid_in_period_id', $periodIds)->orWhereIn('l.included_in_payroll_period_id', $periodIds)
                ->orWhereIn('l.payroll_period_id', $periodIds)->orWhereIn('l.paid_in_payroll_id', $monthlyIds)->orWhereIn('l.included_in_payroll_id', $monthlyIds))
            ->orderBy('u.employee_code')->orderBy('l.arrear_year')->orderBy('l.arrear_month')
            ->get(['l.id', 'u.employee_code', 'u.name', 'l.arrear_month', 'l.arrear_year', 'l.gross_arrear', 'l.status']);

        $count = fn (string $table, string $col, array $ids) => $ids === [] ? 0 : DB::table($table)->whereIn($col, $ids)->count();
        $counts = [
            'payroll periods' => count($periodIds),
            'payslips' => count($payslipIds),
            'monthly salary rows' => count($monthlyIds),
            'amendment audits' => DB::table('cirt_monthly_payroll_audits')->where(fn ($q) => $q->whereIn('monthly_payroll_id', $monthlyIds)->orWhereIn('payroll_period_id', $periodIds))->count(),
            'run revisions' => $count('cirt_payroll_run_revisions', 'payroll_period_id', $periodIds),
            'edit locks' => DB::table('cirt_payroll_edit_locks')->where('company_id', $companyId)->where(fn ($q) => $q->whereIn('payroll_period_id', $periodIds)->orWhere(fn ($q2) => $q2->where('payroll_year', $year)->where('payroll_month', $month)))->count(),
            'per-period field values' => $count('cirt_payroll_field_values', 'payroll_period_id', $periodIds),
            'drafts' => count($draftIds),
            'draft employee rows' => $count('cirt_payroll_draft_employees', 'payroll_draft_id', $draftIds),
            'arrear batches of this run' => count($batchIds),
            'arrear lines of those batches' => $count('cirt_payroll_arrear_lines', 'arrear_batch_id', $batchIds),
            'earlier arrear lines set back to UNPAID' => $unpay->count(),
            'arrear lines losing their source row link' => $count('cirt_payroll_arrear_lines', 'source_monthly_payroll_id', $monthlyIds),
        ];
        $totals = $monthlyIds === [] ? ['employees' => 0] : (array) DB::table('cirt_monthly_payroll')->whereIn('id', $monthlyIds)
            ->selectRaw('count(*) as employees, coalesce(sum(total_earnings),0) as gross, coalesce(sum(total_deductions),0) as deductions, coalesce(sum(net_salary),0) as net')->first();

        return [
            'monthlyIds' => $monthlyIds, 'payslipIds' => $payslipIds, 'draftIds' => $draftIds, 'drafts' => $drafts,
            'batchIds' => $batchIds, 'unpay' => $unpay, 'counts' => $counts, 'totals' => $totals,
            'empty' => array_sum($counts) === 0,
        ];
    }

    private function printPlan(string $label, $periods, array $plan, object $user): void
    {
        $this->line(($this->option('apply') ? 'APPLY' : 'DRY RUN')." delete {$label} | audit user {$user->email} | database ".DB::getDatabaseName());
        foreach ($periods as $p) {
            $this->line("  period {$p->id} \"{$p->period_name}\"".($p->is_locked ? ' (locked)' : ''));
        }
        $t = $plan['totals'];
        if (($t['employees'] ?? 0) > 0) {
            $this->line(sprintf('  generated salary: %d employees, gross %s, deductions %s, net %s', $t['employees'], $t['gross'], $t['deductions'], $t['net']));
        }
        foreach ($plan['drafts'] as $d) {
            $this->line("  draft {$d->id} status {$d->status} v{$d->version}");
        }
        $this->table(['Will delete / change', 'Rows'], collect($plan['counts'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($plan['unpay']->isNotEmpty()) {
            $this->line('Arrear lines this run paid that go back to UNPAID:');
            foreach ($plan['unpay'] as $l) {
                $this->line(sprintf('  %s %s  %02d/%d  gross %s  (now %s)', $l->employee_code ?? '?', $l->name ?? '', $l->arrear_month, $l->arrear_year, $l->gross_arrear, $l->status));
            }
        }
    }

    /** @param list<string> $periodIds */
    private function delete(string $companyId, int $year, int $month, string $start, array $periodIds, array $plan): array
    {
        $m = $plan['monthlyIds'];
        $done = [];

        // Arrears paid by this run from earlier batches: back to unpaid, on their own batch's period.
        $unpayIds = $plan['unpay']->pluck('id')->all();
        $done['arrearLinesUnpaid'] = $unpayIds === [] ? 0 : DB::table('cirt_payroll_arrear_lines')->whereIn('id', $unpayIds)->update([
            'status' => 'UNPAID', 'is_locked' => false,
            'payroll_period_id' => DB::raw('(select b.payroll_period_id from cirt_payroll_arrear_batches b where b.id = cirt_payroll_arrear_lines.arrear_batch_id)'),
            'paid_in_period_id' => null, 'paid_in_payroll_id' => null, 'paid_in_month' => null, 'paid_at' => null, 'paid_by' => null,
            'included_in_payroll_period_id' => null, 'included_in_month' => null, 'included_in_year' => null, 'included_in_payroll_id' => null,
            'updated_at' => now(),
        ]);
        // Batches built for this run: Generate builds them again.
        $done['arrearLinesDeleted'] = $plan['batchIds'] === [] ? 0 : DB::table('cirt_payroll_arrear_lines')->whereIn('arrear_batch_id', $plan['batchIds'])->delete();
        $done['arrearBatchesDeleted'] = $plan['batchIds'] === [] ? 0 : DB::table('cirt_payroll_arrear_batches')->whereIn('id', $plan['batchIds'])->delete();
        $done['arrearSourceLinksCleared'] = $m === [] ? 0 : DB::table('cirt_payroll_arrear_lines')->whereIn('source_monthly_payroll_id', $m)->update(['source_monthly_payroll_id' => null]);

        $done['runRevisions'] = $periodIds === [] ? 0 : DB::table('cirt_payroll_run_revisions')->whereIn('payroll_period_id', $periodIds)->delete();
        $done['finalisedSnapshots'] = $periodIds === [] || ! \Illuminate\Support\Facades\Schema::hasTable('cirt_payroll_finalised_snapshots') ? 0
            : DB::table('cirt_payroll_finalised_snapshots')->whereIn('payroll_period_id', $periodIds)->delete();
        $done['editLocks'] = DB::table('cirt_payroll_edit_locks')->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereIn('payroll_period_id', $periodIds)->orWhere(fn ($q2) => $q2->where('payroll_year', $year)->where('payroll_month', $month)))->delete();
        $done['fieldValues'] = $periodIds === [] ? 0 : DB::table('cirt_payroll_field_values')->whereIn('payroll_period_id', $periodIds)->delete();

        $done['amendmentAudits'] = DB::table('cirt_monthly_payroll_audits')->where(fn ($q) => $q->whereIn('monthly_payroll_id', $m)->orWhereIn('payroll_period_id', $periodIds))->delete();
        $done['monthlyRows'] = $m === [] ? 0 : DB::table('cirt_monthly_payroll')->whereIn('id', $m)->delete();
        $done['payslips'] = $plan['payslipIds'] === [] ? 0 : DB::table('cirt_payslips')->whereIn('id', $plan['payslipIds'])->delete();
        $done['periods'] = $periodIds === [] ? 0 : DB::table('cirt_payroll_periods')->whereIn('id', $periodIds)->delete();

        $done['draftEmployeeRows'] = $plan['draftIds'] === [] ? 0 : DB::table('cirt_payroll_draft_employees')->whereIn('payroll_draft_id', $plan['draftIds'])->delete();
        $done['drafts'] = $plan['draftIds'] === [] ? 0 : DB::table('cirt_payroll_drafts')->whereIn('id', $plan['draftIds'])->delete();

        return $done;
    }

    /** @param list<string> $periodIds @return array<string, int> what is still there (empty when the month is clean) */
    private function remaining(string $companyId, int $year, int $month, string $start, array $periodIds, array $plan): array
    {
        $left = [
            'periods' => DB::table('cirt_payroll_periods')->where('company_id', $companyId)->whereDate('period_start', $start)->count(),
            'payslips' => DB::table('cirt_payslips')->whereIn('payroll_period_id', $periodIds)->count(),
            'monthlyRows' => DB::table('cirt_monthly_payroll')->where('company_id', $companyId)->where(fn ($q) => $q->whereIn('payroll_period_id', $periodIds)->orWhereDate('month_year', $start))->count(),
            'drafts' => DB::table('cirt_payroll_drafts')->where('company_id', $companyId)->where('payroll_year', $year)->where('payroll_month', $month)->count(),
            'arrearBatches' => DB::table('cirt_payroll_arrear_batches')->where('company_id', $companyId)->where('run_year', $year)->where('run_month', $month)->count(),
            'arrearLinesPointingHere' => DB::table('cirt_payroll_arrear_lines')->where(fn ($q) => $q->whereIn('paid_in_period_id', $periodIds)->orWhereIn('included_in_payroll_period_id', $periodIds)
                ->orWhereIn('payroll_period_id', $periodIds)->orWhereIn('paid_in_payroll_id', $plan['monthlyIds'])->orWhereIn('included_in_payroll_id', $plan['monthlyIds']))->count(),
            'runRevisions' => DB::table('cirt_payroll_run_revisions')->whereIn('payroll_period_id', $periodIds)->count(),
        ];

        return array_filter($left);
    }

    private function resolveCompany(int $year, int $month, string $start): ?string
    {
        if ($this->option('company')) {
            return (string) $this->option('company');
        }
        $ids = DB::table('cirt_payroll_periods')->whereDate('period_start', $start)->pluck('company_id')
            ->merge(DB::table('cirt_payroll_drafts')->where('payroll_year', $year)->where('payroll_month', $month)->pluck('company_id'))
            ->map(fn ($id) => (string) $id)->unique()->values();
        if ($ids->count() > 1) {
            $this->error('Several companies have data for that month: pass --company='.$ids->implode(' or --company='));

            return null;
        }
        if ($ids->isEmpty()) {
            $this->info('No payroll period or draft exists for that month. Nothing to delete.');

            return null;
        }

        return $ids->first();
    }

    private function resolveUser(string $companyId): ?object
    {
        $key = trim((string) $this->option('user'));
        if ($key === '') {
            $this->error('Pass --user=<admin email> (recorded in the activity log). Nothing was changed.');

            return null;
        }
        $user = DB::table('cirt_users')->where('company_id', $companyId)
            ->where(fn ($q) => Str::isUuid($key) ? $q->where('id', $key) : $q->whereRaw('lower(email) = ?', [strtolower($key)]))
            ->first(['id', 'email', 'role']);
        if (! $user) {
            $this->error("No user '{$key}' in this company. Nothing was changed.");

            return null;
        }

        return $user;
    }

    private function note(string $label): string
    {
        return trim((string) $this->option('note')) ?: "{$label} payroll deleted (run, payslips, monthly salary, drafts) to run the month again";
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
