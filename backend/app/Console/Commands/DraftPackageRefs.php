<?php

namespace App\Console\Commands;

use Illuminate\Support\Facades\DB;

/**
 * Shared by payroll:export-draft-package and payroll:import-draft-package (not a command itself).
 *
 * A draft row payload carries database ids (employee, payroll master, division, department, quarter, quarter type, electricity tariff and
 * slabs, DA revision event, institute). Ids differ between databases, so the package never contains them: every id is replaced by a token
 * "@ref:N" and `refs` describes N by a natural key (employee code + account number, division name, quarter name, tariff effective date, ...).
 * The import resolves every token on the target database by that natural key and refuses unless each resolves to exactly one row.
 */
final class DraftPackageRefs
{
    public const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Describe one id by its natural key (export side). Returns null if the id belongs to no known table. */
    public static function describe(string $id, string $ownMasterId, string $ownCode): ?array
    {
        if ($u = DB::table('cirt_users')->where('id', $id)->first(['employee_code'])) {
            return ['type' => 'employee', 'code' => (string) $u->employee_code];
        }
        if ($m = DB::table('cirt_payroll_master')->where('id', $id)->first(['employee_user_id'])) {
            if ($id !== $ownMasterId) {
                throw new \RuntimeException("A row of employee {$ownCode} references a payroll master that is not its own draft master ({$id}).");
            }

            return ['type' => 'master', 'code' => $ownCode];
        }
        if ($d = DB::table('cirt_divisions')->where('id', $id)->first(['name'])) {
            return ['type' => 'division', 'name' => (string) $d->name];
        }
        if ($d = DB::table('cirt_departments')->where('id', $id)->first(['name', 'division_id'])) {
            $div = DB::table('cirt_divisions')->where('id', $d->division_id)->value('name');

            return ['type' => 'department', 'name' => (string) $d->name, 'division' => $div === null ? null : (string) $div];
        }
        if ($q = DB::table('cirt_quarters')->where('id', $id)->first(['quarter_name'])) {
            return ['type' => 'quarter', 'name' => (string) $q->quarter_name];
        }
        if ($t = DB::table('cirt_quarter_types')->where('id', $id)->first(['name'])) {
            return ['type' => 'quarter_type', 'name' => (string) $t->name];
        }
        if ($t = DB::table('cirt_electricity_tariffs')->where('id', $id)->first()) {
            return ['type' => 'tariff', 'effective_from' => (string) $t->effective_from, 'fingerprint' => self::tariffFingerprint($id)];
        }
        if ($s = DB::table('cirt_electricity_tariff_slabs')->where('id', $id)->first(['tariff_id', 'sort_order'])) {
            $eff = DB::table('cirt_electricity_tariffs')->where('id', $s->tariff_id)->value('effective_from');

            return ['type' => 'tariff_slab', 'effective_from' => (string) $eff, 'sort_order' => (int) $s->sort_order];
        }
        if ($e = DB::table('cirt_da_revision_events')->where('id', $id)->first()) {
            return ['type' => 'da_event', 'old' => (string) $e->old_da_percent, 'new' => (string) $e->new_da_percent, 'effective_from' => (string) $e->effective_from, 'reason' => $e->revision_reason];
        }
        if (DB::table('cirt_institute')->where('id', $id)->exists()) {
            return ['type' => 'institute'];
        }

        return null;
    }

    /** The values of a tariff that the payload snapshot depends on: compared between the source and the target. */
    public static function tariffFingerprint(string $tariffId): string
    {
        $t = DB::table('cirt_electricity_tariffs')->where('id', $tariffId)->first();
        $slabs = DB::table('cirt_electricity_tariff_slabs')->where('tariff_id', $tariffId)->orderBy('sort_order')->get();
        $f = fn ($v) => number_format((float) $v, 4, '.', '');

        return hash('sha256', implode('|', array_merge(
            [$f($t->sthir_aakar), $f($t->vahan_aakar_per_unit), $f($t->fuel_charge), $f($t->duty_percentage)],
            $slabs->map(fn ($s) => implode(',', [$f($s->from_unit), $s->to_unit === null ? 'null' : $f($s->to_unit), $f($s->rate_per_unit), $f($s->fuel_charge_per_unit ?? 0)]))->all(),
        )));
    }

    /**
     * Resolve one ref on this database. Returns [id|null, problem|null].
     *
     * @param  array<string,string>  $employeeIds  code => live user id (already verified)
     * @param  array<string,string>  $masterIds  code => live master id (from the live draft rows)
     */
    public static function resolve(array $ref, array $employeeIds, array $masterIds): array
    {
        $one = function ($rows, string $what): array {
            return count($rows) === 1 ? [(string) $rows[0], null] : [null, count($rows).' matches for '.$what.' (expected exactly 1)'];
        };
        switch ($ref['type']) {
            case 'employee':
                return isset($employeeIds[$ref['code']]) ? [$employeeIds[$ref['code']], null] : [null, 'employee '.$ref['code'].' not in the live draft'];
            case 'master':
                return isset($masterIds[$ref['code']]) ? [$masterIds[$ref['code']], null] : [null, 'no live draft master for '.$ref['code']];
            case 'division':
                return $one(DB::table('cirt_divisions')->where('name', $ref['name'])->pluck('id')->all(), "division '{$ref['name']}'");
            case 'department':
                $q = DB::table('cirt_departments as d')->leftJoin('cirt_divisions as v', 'v.id', '=', 'd.division_id')->where('d.name', $ref['name']);
                $ref['division'] === null ? $q->whereNull('v.name') : $q->where('v.name', $ref['division']);

                return $one($q->pluck('d.id')->all(), "department '{$ref['name']}' of division '{$ref['division']}'");
            case 'quarter':
                return $one(DB::table('cirt_quarters')->where('quarter_name', $ref['name'])->pluck('id')->all(), "quarter '{$ref['name']}'");
            case 'quarter_type':
                return $one(DB::table('cirt_quarter_types')->where('name', $ref['name'])->pluck('id')->all(), "quarter type '{$ref['name']}'");
            case 'tariff':
                [$id, $p] = $one(DB::table('cirt_electricity_tariffs')->whereDate('effective_from', $ref['effective_from'])->pluck('id')->all(), 'electricity tariff effective '.$ref['effective_from']);
                if ($id !== null && self::tariffFingerprint($id) !== $ref['fingerprint']) {
                    return [null, 'electricity tariff effective '.$ref['effective_from'].' exists on the target but its rates / slabs differ from the source'];
                }

                return [$id, $p];
            case 'tariff_slab':
                $tid = DB::table('cirt_electricity_tariffs')->whereDate('effective_from', $ref['effective_from'])->pluck('id')->all();
                if (count($tid) !== 1) {
                    return [null, 'electricity tariff effective '.$ref['effective_from'].': '.count($tid).' matches'];
                }

                return $one(DB::table('cirt_electricity_tariff_slabs')->where('tariff_id', $tid[0])->where('sort_order', $ref['sort_order'])->pluck('id')->all(), 'tariff slab #'.$ref['sort_order']);
            case 'da_event':
                $q = DB::table('cirt_da_revision_events')->whereDate('effective_from', $ref['effective_from'])->whereRaw('old_da_percent::numeric = ?', [(float) $ref['old']])->whereRaw('new_da_percent::numeric = ?', [(float) $ref['new']]);
                // the screen de-duplicates events with the same transition (latest wins), and the payload only records which event produced a line
                $rows = $q->orderByDesc('created_at')->pluck('id')->all();

                return $rows === [] ? [null, "no DA revision event {$ref['old']}% -> {$ref['new']}% from {$ref['effective_from']}"] : [(string) $rows[0], null];
            case 'institute':
                return $one(DB::table('cirt_institute')->pluck('id')->all(), 'institute');
        }

        return [null, 'unknown ref type '.$ref['type']];
    }
}
