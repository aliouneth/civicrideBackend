<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ExportReportJob;
use App\Models\ReportExport;
use App\Models\Ride;
use App\Services\SecurityAuditLogger;
use App\Support\UserTimezone;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /** Tenant-level metrics: counts by status + per-driver performance. */
    public function metrics(Request $request)
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        // Date inputs arrive as YYYY-MM-DD: cover the full days in the
        // requester's zone, otherwise a same-day query (the picker's default)
        // only matches exact midnight.
        $timezone = UserTimezone::fromRequest($request);
        $from = Carbon::parse($data['from'], $timezone)->startOfDay()->utc();
        $to = Carbon::parse($data['to'], $timezone)->endOfDay()->utc();
        $tenantId = app('tenant')->id;

        // Ride carries the tenant global scope, so this stays inside the agency.
        $byStatus = Ride::query()
            ->notSubmitted()
            ->join('ride_statuses', 'rides.status_id', '=', 'ride_statuses.id')
            ->whereBetween('rides.scheduled_pickup_at', [$from, $to])
            ->groupBy('ride_statuses.code')
            ->select('ride_statuses.code', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'code')
            ->map(fn ($total) => (int) $total);

        // Joined tables ignore the tenant scope, so scope rides explicitly.
        // Counts mirror DriverController::report: active assignments only.
        $perDriver = DB::table('ride_assignments')
            ->join('rides', 'ride_assignments.ride_id', '=', 'rides.id')
            ->join('ride_statuses', 'rides.status_id', '=', 'ride_statuses.id')
            ->where('ride_assignments.tenant_id', $tenantId)
            ->where('rides.tenant_id', $tenantId)
            ->where('ride_statuses.code', '!=', 'submitted_by_support_team')
            ->whereNull('ride_assignments.unassigned_at')
            ->whereBetween('rides.scheduled_pickup_at', [$from, $to])
            ->groupBy('ride_assignments.driver_profile_id')
            ->orderBy('ride_assignments.driver_profile_id')
            ->selectRaw("ride_assignments.driver_profile_id as driver_profile_id,
                COUNT(*) as assigned,
                COALESCE(SUM(ride_statuses.code = ?), 0) as completed,
                {$this->averagePickupDelayExpression()} as avg_pickup_delay_min",
                ['completed'])
            ->get()
            ->map(fn ($row) => [
                'driver_profile_id' => (int) $row->driver_profile_id,
                'assigned' => (int) $row->assigned,
                'completed' => (int) $row->completed,
                'avg_pickup_delay_min' => $row->avg_pickup_delay_min === null ? null : (float) $row->avg_pickup_delay_min,
            ])
            ->values();

        return response()->json(['by_status' => $byStatus, 'per_driver' => $perDriver]);
    }

    /** Minute-level delay between scheduled and actual pickup, per SQL driver. */
    private function averagePickupDelayExpression(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return 'AVG((julianday(rides.actual_pickup_at) - julianday(rides.scheduled_pickup_at)) * 1440)';
        }

        return 'AVG(TIMESTAMPDIFF(MINUTE, rides.scheduled_pickup_at, rides.actual_pickup_at))';
    }

    /** Queue an async CSV/JSON export; poll show() until ready. */
    public function export(Request $request)
    {
        // Exports move PHI/PII out of the app: supervisor/admin only.
        abort_if(! $request->user()->canDo('reports.export'), 403);

        $data = $request->validate([
            'type' => ['required', 'string', 'in:rides.daily,rides.range,driver.performance,tenant.metrics'],
            'format' => ['required', 'string', 'in:csv,json'],
            'from' => ['required_if:type,rides.range', 'date'],
            'to' => ['required_if:type,rides.range', 'date', 'after_or_equal:from'],
            'driver_profile_id' => ['nullable', 'integer'],
        ]);

        $export = ReportExport::create([
            'requested_by' => $request->user()->id,
            'type' => $data['type'],
            // Pin the requester's zone: the queued job runs without a request.
            'filters' => [...$data, 'timezone' => UserTimezone::fromRequest($request)],
            'status' => 'queued',
        ]);

        // Exports move PHI/PII out of the app — record who pulled what.
        SecurityAuditLogger::record('report.export_requested', $request, actor: $request->user(), subject: $export, context: ['type' => $data['type'], 'format' => $data['format']]);

        ExportReportJob::dispatch($export);

        return response()->json($export, 202);
    }

    public function show(Request $request, ReportExport $reportExport)
    {
        abort_if(! $request->user()->canDo('reports.export'), 403);

        return response()->json($reportExport);
    }
}
