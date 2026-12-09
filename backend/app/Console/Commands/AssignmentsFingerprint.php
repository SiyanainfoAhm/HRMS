<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Lists every quarter assignment (open and closed) by employee code and quarter name, plus each quarter's own
 * assigned_from and the Payroll Master quarter mirror, and prints a SHA-256 of that list. Run it on two databases: equal hashes
 * mean identical assignments. Row ids and created_at / updated_at are not part of the list.
 *
 *   php artisan payroll:assignments-fingerprint [--out=file.txt]
 */
class AssignmentsFingerprint extends Command
{
    protected $signature = 'payroll:assignments-fingerprint {--out= : Also write the list to this file} {--quiet-list : Print only the summary and the hash} {--without-master : Leave the Payroll Master mirror lines out of the list and the hash}';

    protected $description = 'Read-only: list quarter assignments and print a SHA-256 for comparing two databases';

    public function handle(): int
    {
        $lines = [];
        foreach (DB::table('cirt_quarter_assignments as a')->join('cirt_quarters as q', 'q.id', '=', 'a.quarter_id')->leftJoin('cirt_users as u', 'u.id', '=', 'a.employee_id')
            ->orderBy('u.employee_code')->orderBy('a.assigned_from')->orderBy('q.quarter_name')
            ->get(['u.employee_code', 'q.quarter_name', 'a.assigned_from', 'a.assigned_to', 'a.rent_at_assignment']) as $r) {
            $lines[] = sprintf('assignment|%s|%s|%s|%s|%s', $r->employee_code ?? '?', $r->quarter_name, substr((string) $r->assigned_from, 0, 10), $r->assigned_to === null ? 'open' : substr((string) $r->assigned_to, 0, 10), number_format((float) $r->rent_at_assignment, 2, '.', ''));
        }
        foreach (DB::table('cirt_quarters as q')->leftJoin('cirt_users as u', 'u.id', '=', 'q.assigned_employee_id')->orderBy('q.quarter_name')
            ->get(['q.quarter_name', 'q.status', 'q.monthly_rent', 'q.assigned_from', 'q.assigned_to', 'u.employee_code']) as $q) {
            $lines[] = sprintf('quarter|%s|%s|%s|%s|%s|%s', $q->quarter_name, $q->status, number_format((float) $q->monthly_rent, 2, '.', ''), $q->employee_code ?? '-', $q->assigned_from === null ? '-' : substr((string) $q->assigned_from, 0, 10), $q->assigned_to === null ? '-' : substr((string) $q->assigned_to, 0, 10));
        }
        if (! $this->option('without-master')) foreach (DB::table('cirt_payroll_master as m')->join('cirt_users as u', 'u.id', '=', 'm.employee_user_id')->leftJoin('cirt_quarters as q', 'q.id', '=', 'm.quarter_id')
            ->whereNotNull('m.quarter_id')->orderBy('u.employee_code')->get(['u.employee_code', 'q.quarter_name', 'm.has_quarter', 'm.quarter_rent']) as $m) {
            $lines[] = sprintf('master|%s|%s|%s|%s', $m->employee_code, $m->quarter_name ?? '?', $m->has_quarter ? 'yes' : 'no', number_format((float) $m->quarter_rent, 2, '.', ''));
        }
        $text = implode("\n", $lines)."\n";
        if ((string) $this->option('out') !== '') {
            file_put_contents((string) $this->option('out'), $text);
        }
        if (! $this->option('quiet-list')) {
            foreach ($lines as $l) {
                $this->line($l);
            }
        }
        $open = collect($lines)->filter(fn ($l) => str_starts_with($l, 'assignment|') && str_ends_with(explode('|', $l)[4], 'open'))->count();
        $this->line(sprintf('Assignments %d (open %d), quarters %d, master mirrors %d.', collect($lines)->filter(fn ($l) => str_starts_with($l, 'assignment|'))->count(), $open, collect($lines)->filter(fn ($l) => str_starts_with($l, 'quarter|'))->count(), collect($lines)->filter(fn ($l) => str_starts_with($l, 'master|'))->count()));
        $this->line('Fingerprint SHA-256: '.strtoupper(hash('sha256', $text)));

        return self::SUCCESS;
    }
}
