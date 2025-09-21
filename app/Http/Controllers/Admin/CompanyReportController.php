<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Gate;
use Symfony\Component\HttpFoundation\Response;
use App\Http\Controllers\Traits\Reports;
use Illuminate\Http\Request;
use App\Models\CurrentAccount;
use App\Models\DriversBalance;
use App\Models\Driver;
use App\Models\Reimbursement;

class CompanyReportController extends Controller
{

    use Reports;

    public function index()
    {
        abort_if(Gate::denies('company_report_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $filter = $this->filter();
        $company_id = $filter['company_id'];
        $tvde_week_id = $filter['tvde_week_id'];
        $tvde_years = $filter['tvde_years'];
        $tvde_year_id = $filter['tvde_year_id'];
        $tvde_months = $filter['tvde_months'];
        $tvde_month_id = $filter['tvde_month_id'];
        $tvde_weeks = $filter['tvde_weeks'];

        $results = $this->getWeekReport($company_id, $tvde_week_id);

        return view('admin.companyReports.index')->with([
            'company_id' => $company_id,
            'tvde_years' => $tvde_years,
            'tvde_year_id' => $tvde_year_id,
            'tvde_months' => $tvde_months,
            'tvde_month_id' => $tvde_month_id,
            'tvde_weeks' => $tvde_weeks,
            'tvde_week_id' => $tvde_week_id,
            'drivers' => $results['drivers'],
            'totals' => $results['totals']
        ]);
    }

    public function validateData(Request $request)
    {
        foreach ($request->data as $data) {

            $normalize = function ($value): float {
                if (is_numeric($value)) return (float) $value;
                $v = str_replace(' ', '', (string) $value);
                $v = str_replace("\xc2\xa0", '', $v);
                $v = str_replace('.', '', $v);
                $v = str_replace(',', '.', $v);
                return (float) $v;
            };

            // ⬇️ Passa a usar o FINAL com tips somadas (fallback para 'total' se ainda não vier 'final_total')
            $final_total = $normalize($data['driver']['final_total'] ?? $data['driver']['total']);

            // Guarda o snapshot completo dos earnings (com tips_total, total_net sem tips, final_total, etc.)
            $current_account = new CurrentAccount;
            $current_account->tvde_week_id = $data['tvde_week_id'];
            $current_account->driver_id    = $data['driver']['id'];
            $current_account->data         = json_encode($data['driver']['earnings']);
            $current_account->save();

            // Último saldo registado
            $last_balance = DriversBalance::where('driver_id', $data['driver']['id'])
                ->orderBy('tvde_week_id', 'desc')
                ->first();

            $last    = $last_balance ? (float) $last_balance->balance : 0.0;
            $balance = $last + $final_total;

            // Novo registo de saldo usando o FINAL com tips
            $driver_balance = new DriversBalance;
            $driver_balance->driver_id       = $data['driver']['id'];
            $driver_balance->tvde_week_id    = $data['tvde_week_id'];
            $driver_balance->value           = $final_total;  // ⬅️ aqui!
            $driver_balance->balance         = $balance;
            $driver_balance->drivers_balance = $balance;
            $driver_balance->save();
        }
    }



    public function revalidateData(Request $request)
    {
        $driver_id    = $request->driver_id;
        $company_id   = Driver::find($driver_id)->company_id; // (não usado abaixo, mas mantive)
        $tvde_week_id = $request->tvde_week_id;
        $data         = $request->data;

        // Atualiza o snapshot dos earnings
        $current_account = CurrentAccount::where([
            'tvde_week_id' => $tvde_week_id,
            'driver_id'    => $driver_id
        ])->first();

        if ($current_account) {
            $current_account->data = json_encode($data);
            $current_account->save();
        }

        // Remove registos de saldo desta semana para este driver, para recalcular
        DriversBalance::where([
            'tvde_week_id' => $tvde_week_id,
            'driver_id'    => $driver_id
        ])->delete();

        // Normalizador reutilizável
        $normalize = function ($value): float {
            if (is_numeric($value)) return (float) $value;
            $v = str_replace(' ', '', (string) $value);
            $v = str_replace("\xc2\xa0", '', $v);
            $v = str_replace('.', '', $v);
            $v = str_replace(',', '.', $v);
            return (float) $v;
        };

        // Usa FINAL com tips (fallback para total)
        $final_total = $normalize($data['driver']['final_total'] ?? $data['driver']['total']);

        // Último saldo ANTES desta semana
        $last_balance = DriversBalance::where([
            'driver_id' => $data['driver']['id'],
        ])->orderBy('tvde_week_id', 'desc')->first();

        $new_balance = $last_balance ? ($last_balance->balance + $final_total) : $final_total;

        // Novo registo já corrigido
        $driver_balance = new DriversBalance;
        $driver_balance->driver_id       = $data['driver']['id'];
        $driver_balance->tvde_week_id    = $data['tvde_week_id'];
        $driver_balance->value           = $final_total;   // ⬅️ aqui!
        $driver_balance->balance         = $new_balance;
        $driver_balance->drivers_balance = $new_balance;
        $driver_balance->save();
    }


    public function deleteData($tvde_week_id, $driver_id)
    {

        $current_account = CurrentAccount::where([
            'tvde_week_id' => $tvde_week_id,
            'driver_id' => $driver_id
        ])->first();

        if ($current_account) {
            $current_account->delete();
        }

        DriversBalance::where([
            'tvde_week_id' => $tvde_week_id,
            'driver_id' => $driver_id
        ])->delete();

        return redirect()->route('admin.company-reports.index')->with('message', 'Data deleted successfully.');
    }

    public function driverReportAllWeeks($driver_id = NULL, $state_id = 1)
    {

        $drivers = Driver::where('state_id', $state_id)->get();
        $driver_id = $driver_id ?? $drivers->first()->id;

        $weeks = \App\Models\TvdeWeek::orderBy('start_date', 'desc')->get();

        $results = [];

        foreach ($weeks as $week) {
            $account = \App\Models\CurrentAccount::where([
                'tvde_week_id' => $week->id,
                'driver_id' => $driver_id
            ])->first();

            $balance = \App\Models\DriversBalance::where([
                'tvde_week_id' => $week->id,
                'driver_id' => $driver_id
            ])->first();

            $receipt = \App\Models\Receipt::where([
                'driver_id'    => $driver_id,
                'tvde_week_id' => $week->id,
            ])->latest()->first();

            // ➜ Devoluções validadas (motorista → empresa) nesta semana
            $reimbursed = Reimbursement::where([
                'driver_id'    => $driver_id,
                'tvde_week_id' => $week->id,
                'verified'     => 1,                 // só as validadas
            ])->sum('value');

            $data = $account ? json_decode($account->data) : null;

            $results[] = [
                'week'                => $week,
                'uber_gross'          => $data->uber->uber_gross ?? 0,
                'bolt_gross'          => $data->bolt->bolt_gross ?? 0,
                'uber_net'            => $data->uber->uber_net ?? 0,
                'bolt_net'            => $data->bolt->bolt_net ?? 0,
                'total_gross'         => $data->total_gross ?? 0,
                'total_net'           => $data->total_net ?? 0,            // net sem tips (se vier do novo cálculo)
                'tips_total'          => $data->tips_total ?? 0,           // ⬅️ novo (se disponível)
                'final_total'         => $data->final_total ?? ($data->total ?? 0), // ⬅️ novo, fallback
                'adjustments'         => $data->adjustments ?? 0,
                'total'               => $data->total ?? 0,
                'vat_value'           => $data->vat_value ?? 0,
                'car_track'           => $data->car_track ?? 0,
                'car_hire'            => $data->car_hire ?? 0,
                'fuel_transactions'   => $data->fuel_transactions ?? 0,
                'driver_balance'      => $balance->balance ?? 0,
                'amount_transferred'  => ($receipt->amount_transferred ?? 0) - $reimbursed,
            ];
        }

        return view('admin.companyReports.driverReportAllWeeks')->with([
            'drivers' => $drivers,
            'driver_id' => $driver_id,
            'results' => $results,
            'state_id' => $state_id
        ]);
    }
}
