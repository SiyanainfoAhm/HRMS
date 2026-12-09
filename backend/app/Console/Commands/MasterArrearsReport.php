<?php

namespace App\Console\Commands;

use App\Models\HrmsDaRevisionEvent;
use App\Services\PayrollArrearService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Lists the arrears / encashment values stored in Payroll Master (cirt_payroll_field_values) and the master's
 * DA-CPF default, so stale ones can be cleared before the next month's draft is built. Changes nothing.
 *
 * A value is flagged "WOULD REPEAT" when it is recurring with no end date or an end date on/after the first day of --before-month
 * (default: the month after the October rollout, 2026-11), i.e. the next draft could pick it up again.
 */
class MasterArrearsReport extends Command
{
    protected $signature = 'payroll:master-arrears-report {--before=2026-11-01 : First day of the month that must start clean}';

    protected $description = 'Read-only: non-zero arrears / encashment values in Payroll Master and whether they would repeat next month';

    private const KEYS = ['da_arrears', 'transport_arrears', 'cpf_arrears', 'gross_arrears', 'net_arrears', 'arrears', 'past_arrears', 'encashment'];

    public function handle(): int
    {
        $before = (string) $this->option('before');
        $rows = DB::table('cirt_payroll_field_values as v')
            ->leftJoin('cirt_users as u', 'u.id', '=', 'v.employee_id')
            ->whereIn('v.field_key', self::KEYS)
            ->orderBy('v.field_key')->orderBy('u.employee_code')
            ->get(['v.id', 'v.field_key', 'v.field_value', 'v.recurrence', 'v.effective_from', 'v.effective_to', 'v.payroll_period_id', 'v.source_reference', 'v.updated_at', 'u.employee_code', 'u.name']);
        $nonZero = $rows->filter(fn ($r) => is_numeric($r->field_value) && (float) $r->field_value != 0.0)->values();
        $this->line('Payroll Master field values for '.implode(', ', self::KEYS).': '.$rows->count().' rows, '.$nonZero->count().' non-zero.');
        $repeat = 0;
        foreach ($nonZero as $r) {
            $open = $r->recurrence === 'recurring' && ($r->effective_to === null || (string) $r->effective_to >= $before);
            $repeat += $open ? 1 : 0;
            $this->line(sprintf('  %-17s %-5s %-24s %12s | %-9s from %s to %s%s%s%s', $r->field_key, $r->employee_code ?? '?', mb_substr((string) $r->name, 0, 24), number_format((float) $r->field_value, 2, '.', ','),
                (string) $r->recurrence, $r->effective_from ?? '-', $r->effective_to ?? 'open', $r->payroll_period_id ? ' | period '.$r->payroll_period_id : '', $r->source_reference ? ' | ref '.$r->source_reference : '', $open ? '  <-- WOULD REPEAT' : ''));
        }
        foreach ($nonZero->groupBy('field_key') as $key => $g) {
            $this->line(sprintf('  total %-17s %d employee(s), sum %s', $key, $g->pluck('employee_code')->unique()->count(), number_format((float) $g->sum(fn ($r) => (float) $r->field_value), 2, '.', ',')));
        }
        $m = DB::table('cirt_payroll_master')->selectRaw('count(*) as n, sum(case when da_cpf <> 0 then 1 else 0 end) as nz, coalesce(sum(da_cpf), 0) as s')->first();
        $this->line(sprintf('Payroll Master "DA CPF" default column (da_cpf): %d of %d master rows non-zero, sum %s (informational: a default, not an entered arrear).', $m->nz, $m->n, number_format((float) $m->s, 2, '.', ',')));
        // DA revision events drive the DA / TR / CPF arrears the Run Payroll screen offers: an event whose arrear months are not all settled
        // would put arrears into the next draft again. Read-only (the same preview the screen uses; nothing is inserted).
        $beforeMonth = \Carbon\Carbon::parse($before);
        $ry = (int) $beforeMonth->format('Y');
        $rm = (int) $beforeMonth->format('n');
        $events = HrmsDaRevisionEvent::query()->orderBy('effective_from')->get();
        $this->line(sprintf('DA revision events: %d. Arrears the %04d-%02d run would still generate from them:', $events->count(), $ry, $rm));
        foreach ($events as $e) {
            $this->line(sprintf('  event %s: DA %s%% -> %s%% from %s%s', substr((string) $e->id, 0, 8), (float) $e->old_da_percent, (float) $e->new_da_percent, $e->effective_from->format('Y-m-d'), $e->revision_reason ? ' ('.$e->revision_reason.')' : ''));
        }
        $svc = app(PayrollArrearService::class);
        $pendingTotal = 0;
        foreach ($events->pluck('company_id')->unique() as $companyId) {
            try {
                foreach ($svc->detectPendingDaArrearsForRun((string) $companyId, $ry, $rm) as $e) {
                    $calc = $svc->calculateDaArrearsForRevision($e, (string) $companyId, $ry, $rm);
                    $lines = (array) ($calc['lines'] ?? []);
                    $pendingTotal += count($lines);
                    $t = (array) ($calc['totals'] ?? []);
                    $this->line(sprintf('  PENDING event %s (DA %s%% -> %s%%): %d line(s) for %d employee(s) | DA %s | TR %s | CPF %s | gross %s | net %s  <-- WOULD APPEAR AGAIN',
                        substr((string) $e->id, 0, 8), (float) $e->old_da_percent, (float) $e->new_da_percent, count($lines),
                        count(array_unique(array_map(fn ($l) => (string) (is_array($l) ? ($l['employee_user_id'] ?? '') : ($l->employee_user_id ?? '')), $lines))),
                        number_format((float) ($t['total_da_arrear'] ?? 0), 2, '.', ','), number_format((float) ($t['total_transport_arrear'] ?? 0), 2, '.', ','),
                        number_format((float) ($t['total_cpf_arrear'] ?? 0), 2, '.', ','), number_format((float) ($t['total_gross_arrear'] ?? 0), 2, '.', ','), number_format((float) ($t['total_net_arrear'] ?? 0), 2, '.', ',')));
                }
            } catch (\Throwable $ex) {
                $this->warn('  could not evaluate pending DA arrears: '.$ex->getMessage());
            }
        }
        $batches = DB::table('cirt_payroll_arrear_batches')->selectRaw("coalesce(status, 'null') as status, count(*) as n, coalesce(sum(total_da_arrear),0) as da, coalesce(sum(total_transport_arrear),0) as tr, coalesce(sum(total_cpf_arrear),0) as cpf")->groupBy('status')->get();
        $this->line('Arrear batches stored: '.($batches->isEmpty() ? 'none' : $batches->map(fn ($b) => sprintf('%s x%d (DA %s, TR %s, CPF %s)', $b->status, $b->n, number_format((float) $b->da), number_format((float) $b->tr), number_format((float) $b->cpf)))->implode('; ')));
        $this->line($repeat === 0 && $pendingTotal === 0 ? 'Nothing stale found.' : sprintf('Stale: %d Payroll Master value(s) and %d pending DA-arrear line(s) would appear again.', $repeat, $pendingTotal));
        $this->line($repeat === 0 ? 'Nothing in Payroll Master would repeat in the month of '.$before.'.' : "{$repeat} value(s) would repeat from {$before}: clear them before that month's draft is built.");

        return self::SUCCESS;
    }
}
