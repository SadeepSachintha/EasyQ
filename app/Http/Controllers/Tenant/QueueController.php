<?php

namespace App\Http\Controllers\Tenant;

use App\Events\AdminQueueUpdated;
use App\Events\QueueUpdated;
use App\Http\Controllers\Controller;
use App\Jobs\SendSmsJob;
use App\Models\QueueItem;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class QueueController extends Controller
{
    /**
     * Get public queue status data (backward-compatible alias).
     */
    public function getQueueData(): array
    {
        return $this->getPublicQueueData();
    }

    /**
     * Get sanitized queue status data safe for unauthenticated public displays.
     */
    public function getPublicQueueData(): array
    {
        return $this->buildQueuePayload(false);
    }

    /**
     * Get full queue status data (including customer phone) for authenticated staff.
     */
    public function getAdminQueueData(): array
    {
        return $this->buildQueuePayload(true);
    }

    /**
     * Fetch sanitized queue status for public JSON APIs.
     */
    public function status()
    {
        return response()->json($this->getPublicQueueData());
    }

    /**
     * Fetch full queue status for authenticated tenant staff.
     */
    public function adminStatus()
    {
        Gate::authorize('manage', QueueItem::class);

        return response()->json($this->getAdminQueueData());
    }

    /**
     * Render the lobby TV display screen.
     */
    public function display()
    {
        $services = Service::all();
        $queueData = $this->getPublicQueueData();

        return Inertia::render('Tenant/Display', [
            'services' => $services,
            'initialQueue' => $queueData,
            'tenant' => ['id' => tenant('id')],
        ]);
    }

    /**
     * Let a walk-in join the queue.
     */
    public function join(Request $request)
    {
        $request->validate([
            'customer_name' => 'required|string|max:100',
            'customer_phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9\s\-().]{7,20}$/'],
            'service_id' => 'nullable|integer|exists:services,id',
        ]);

        $customerName = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $request->string('customer_name')->toString()));
        if ($customerName === '') {
            return response()->json([
                'message' => 'The customer name field is required.',
            ], 422);
        }

        $today = Carbon::today();

        $item = DB::transaction(function () use ($request, $customerName, $today) {
            $countToday = QueueItem::whereDate('created_at', $today)
                ->lockForUpdate()
                ->count();
            $ticketNum = 'Q-'.str_pad((string) ($countToday + 1), 3, '0', STR_PAD_LEFT);

            $serviceName = 'Walk-in General';
            if ($request->service_id) {
                $service = Service::find($request->service_id);
                if ($service) {
                    $serviceName = $service->name;
                }
            }

            $waitingCount = QueueItem::whereDate('created_at', $today)
                ->where('status', 'waiting')
                ->count();
            $inServiceCount = QueueItem::whereDate('created_at', $today)
                ->where('status', 'in-service')
                ->count();

            $avgServiceSeconds = $this->getAverageServiceSeconds($today);
            $avgServiceMinutes = $avgServiceSeconds ? ($avgServiceSeconds / 60) : 10;
            $activeCounters = max(1, $inServiceCount);
            $estWait = max(1, (int) round((($waitingCount + 1) / $activeCounters) * $avgServiceMinutes));

            return QueueItem::create([
                'customer_name' => $customerName,
                'customer_phone' => $request->customer_phone,
                'ticket_number' => $ticketNum,
                'service_name' => $serviceName,
                'status' => 'waiting',
                'estimated_wait_minutes' => $estWait,
            ]);
        });

        // Send check-in welcome SMS
        if ($item->customer_phone) {
            $msg = "EasyQ Welcome! You joined the queue. Ticket: {$item->ticket_number}. Est. wait: {$item->estimated_wait_minutes} mins.";
            SendSmsJob::dispatch($item->customer_phone, $msg);
        }

        // Broadcast sanitized payload publicly and full payload to authenticated staff
        broadcast(new QueueUpdated($this->getPublicQueueData()))->toOthers();
        broadcast(new AdminQueueUpdated($this->getAdminQueueData()));

        return response()->json([
            'success' => true,
            'ticket' => [
                'id' => $item->id,
                'ticket_number' => $item->ticket_number,
                'customer_name' => $item->customer_name,
                'service_name' => $item->service_name,
                'estimated_wait_minutes' => $item->estimated_wait_minutes,
                'status' => $item->status,
            ],
        ]);
    }

    /**
     * Call the next waiting customer (Move to in-service).
     */
    public function callNext(Request $request)
    {
        Gate::authorize('manage', QueueItem::class);

        $request->validate([
            'counter_name' => 'nullable|string|max:50',
        ]);

        $rawCounter = $request->input('counter_name', 'Main Desk');
        $counterName = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($rawCounter ?: 'Main Desk')));
        if ($counterName === '') {
            $counterName = 'Main Desk';
        }

        $today = Carbon::today();
        $next = QueueItem::whereDate('created_at', $today)
            ->where('status', 'waiting')
            ->orderBy('id', 'asc')
            ->first();

        if ($next) {
            $next->update([
                'status' => 'in-service',
                'counter_name' => $counterName,
                'called_at' => Carbon::now(),
            ]);

            // Send call next SMS
            if ($next->customer_phone) {
                $msg = "EasyQ Alert: Your ticket {$next->ticket_number} is being served at {$counterName}!";
                SendSmsJob::dispatch($next->customer_phone, $msg);
            }

            // Find new next-in-line waiting customer to send "Near Turn" alert
            $newNext = QueueItem::whereDate('created_at', $today)
                ->where('status', 'waiting')
                ->orderBy('id', 'asc')
                ->first();

            if ($newNext && $newNext->customer_phone) {
                $msg = 'EasyQ Update: You are next in line! Please prepare to proceed shortly.';
                SendSmsJob::dispatch($newNext->customer_phone, $msg);
            }

            broadcast(new QueueUpdated($this->getPublicQueueData()));
            broadcast(new AdminQueueUpdated($this->getAdminQueueData()));

            return response()->json(['success' => true, 'item' => $next]);
        }

        return response()->json(['success' => false, 'message' => 'No customers waiting']);
    }

    /**
     * Mark a customer service as completed.
     */
    public function complete($tenant, $id)
    {
        if ((string) $tenant !== (string) tenant('id')) {
            abort(403, 'Tenant context mismatch.');
        }

        $item = QueueItem::findOrFail($id);
        Gate::authorize('manage', $item);

        $item->update([
            'status' => 'completed',
            'completed_at' => Carbon::now(),
        ]);

        broadcast(new QueueUpdated($this->getPublicQueueData()));
        broadcast(new AdminQueueUpdated($this->getAdminQueueData()));

        return response()->json(['success' => true]);
    }

    /**
     * Mark a customer as no-show.
     */
    public function noshow($tenant, $id)
    {
        if ((string) $tenant !== (string) tenant('id')) {
            abort(403, 'Tenant context mismatch.');
        }

        $item = QueueItem::findOrFail($id);
        Gate::authorize('manage', $item);

        $item->update([
            'status' => 'no-show',
            'completed_at' => Carbon::now(),
        ]);

        broadcast(new QueueUpdated($this->getPublicQueueData()));
        broadcast(new AdminQueueUpdated($this->getAdminQueueData()));

        return response()->json(['success' => true]);
    }

    /**
     * Remove an item from the queue.
     */
    public function remove($tenant, $id)
    {
        if ((string) $tenant !== (string) tenant('id')) {
            abort(403, 'Tenant context mismatch.');
        }

        $item = QueueItem::findOrFail($id);
        Gate::authorize('manage', $item);

        $item->delete();

        broadcast(new QueueUpdated($this->getPublicQueueData()));
        broadcast(new AdminQueueUpdated($this->getAdminQueueData()));

        return response()->json(['success' => true]);
    }

    /**
     * Build queue status payload with optional PII stripping for public views.
     */
    private function buildQueuePayload(bool $includePii): array
    {
        $today = Carbon::today();

        $waiting = QueueItem::whereDate('created_at', $today)
            ->where('status', 'waiting')
            ->orderBy('id', 'asc')
            ->get();

        $inService = QueueItem::whereDate('created_at', $today)
            ->where('status', 'in-service')
            ->orderBy('called_at', 'asc')
            ->get();

        $completed = QueueItem::whereDate('created_at', $today)
            ->whereIn('status', ['completed', 'no-show'])
            ->orderBy('updated_at', 'desc')
            ->take(10)
            ->get();

        $avgServiceSeconds = $this->getAverageServiceSeconds($today);
        $avgServiceMinutes = $avgServiceSeconds ? ($avgServiceSeconds / 60) : 10;
        $activeCounters = max(1, count($inService));

        // Compute dynamic wait times in memory only to avoid write amplification on GET requests
        foreach ($waiting as $index => $item) {
            $item->estimated_wait_minutes = max(1, (int) round((($index + 1) / $activeCounters) * $avgServiceMinutes));
        }

        $nextWaitMinutes = max(1, (int) round(((count($waiting) + 1) / $activeCounters) * $avgServiceMinutes));

        return [
            'waiting' => $includePii ? $waiting : $waiting->map(fn (QueueItem $item) => $this->formatPublicItem($item))->values()->all(),
            'in_service' => $includePii ? $inService : $inService->map(fn (QueueItem $item) => $this->formatPublicItem($item))->values()->all(),
            'completed' => $includePii ? $completed : $completed->map(fn (QueueItem $item) => $this->formatPublicItem($item))->values()->all(),
            'stats' => [
                'total_waiting' => count($waiting),
                'total_in_service' => count($inService),
                'next_ticket' => count($waiting) > 0 ? $waiting[0]->ticket_number : 'None',
                'avg_wait_minutes' => $nextWaitMinutes,
                'avg_service_minutes' => round($avgServiceMinutes, 1),
            ],
        ];
    }

    /**
     * Format a queue item for public endpoints without phone numbers or full last names.
     */
    private function formatPublicItem(QueueItem $item): array
    {
        return [
            'id' => $item->id,
            'ticket_number' => $item->ticket_number,
            'customer_name' => $this->maskCustomerName((string) $item->customer_name),
            'service_name' => $item->service_name,
            'status' => $item->status,
            'estimated_wait_minutes' => $item->estimated_wait_minutes,
            'counter_name' => $item->counter_name,
            'called_at' => $item->called_at,
            'completed_at' => $item->completed_at,
        ];
    }

    /**
     * Mask customer name for public display (e.g., "John Doe" -> "John D.").
     */
    private function maskCustomerName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (count($parts) > 1 && $parts[1] !== '') {
            return $parts[0].' '.mb_substr($parts[1], 0, 1).'.';
        }

        return trim($name);
    }

    /**
     * Calculate actual average service duration today (in seconds).
     * Supports both SQLite (strftime) and MySQL (TIMESTAMPDIFF) dialects.
     */
    private function getAverageServiceSeconds(Carbon|string $today): ?float
    {
        $dateString = $today instanceof Carbon ? $today->toDateString() : $today;
        $dbDriver = DB::connection()->getDriverName();

        $query = DB::table('queue_items')
            ->whereDate('created_at', $dateString)
            ->where('status', 'completed')
            ->whereNotNull('called_at')
            ->whereNotNull('completed_at');

        if ($dbDriver === 'sqlite') {
            return $query->selectRaw('AVG(strftime("%s", completed_at) - strftime("%s", called_at)) as avg_time')
                ->value('avg_time');
        }

        return $query->selectRaw('AVG(TIMESTAMPDIFF(SECOND, called_at, completed_at)) as avg_time')
            ->value('avg_time');
    }
}
