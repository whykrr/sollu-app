<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pos\PosSyncDeadLetter;
use App\Services\Pos\SyncV2\PosSyncPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ManagePosDeadLettersCommand extends Command
{
    protected $signature = 'pos:dead-letters
        {action=list : list | show | replay | dismiss}
        {id? : Dead letter UUID (required for show, replay, dismiss)}
        {--outlet= : Filter list by outlet UUID}
        {--type= : Filter list by operation_type}
        {--status=pending : Filter list by status (pending | replayed | dismissed | all)}
        {--limit=50 : Max rows to list}
        {--patch= : JSON object patch to merge into payload before replay}
        {--note= : Resolution note for dismiss/replay}';

    protected $description = 'Inspect, replay, or dismiss failed POS Sync V2 dead-letter operations';

    public function handle(PosSyncPushService $pushService): int
    {
        $action = strtolower((string) $this->argument('action'));

        return match ($action) {
            'list' => $this->handleList(),
            'show' => $this->handleShow(),
            'replay' => $this->handleReplay($pushService),
            'dismiss' => $this->handleDismiss(),
            default => $this->invalidAction($action),
        };
    }

    private function invalidAction(string $action): int
    {
        $this->error("Aksi tidak dikenal: {$action}. Gunakan: list | show | replay | dismiss.");

        return self::INVALID;
    }

    private function handleList(): int
    {
        $query = PosSyncDeadLetter::query()
            ->with('outlet:id,name')
            ->orderByDesc('last_seen_at');

        $status = (string) $this->option('status');
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($outlet = $this->option('outlet')) {
            $query->where('outlet_id', (string) $outlet);
        }

        if ($type = $this->option('type')) {
            $query->where('operation_type', (string) $type);
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $rows = $query->limit($limit)->get();

        if ($rows->isEmpty()) {
            $this->info('Tidak ada data dead-letter yang cocok dengan filter.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Outlet', 'Type', 'Entity ID', 'Error Code', 'Attempts', 'Status', 'Last Seen', 'Error'],
            $rows->map(fn (PosSyncDeadLetter $row): array => [
                $row->id,
                $row->outlet?->name ?? $row->outlet_id,
                $row->operation_type,
                $row->entity_id,
                $row->error_code,
                $row->attempts,
                $row->status,
                $row->last_seen_at?->toDateTimeString() ?? '-',
                Str::limit($row->error_message, 60),
            ])->all()
        );

        return self::SUCCESS;
    }

    private function handleShow(): int
    {
        $record = $this->resolveRecord();
        if (! $record) {
            return self::FAILURE;
        }

        $record->loadMissing(['outlet:id,name', 'device:id,device_name']);

        $this->info('=== POS Sync Dead-Letter Detail ===');
        $this->line("ID              : {$record->id}");
        $this->line("Status          : {$record->status}");
        $this->line("Business ID     : {$record->business_id}");
        $this->line('Outlet          : '.($record->outlet?->name ?? $record->outlet_id)." ({$record->outlet_id})");
        $this->line('Device          : '.($record->device?->device_name ?? $record->device_id)." ({$record->device_id})");
        $this->line("Operation Type  : {$record->operation_type}");
        $this->line("Entity ID       : {$record->entity_id}");
        $this->line("Idempotency Key : {$record->idempotency_key}");
        $this->line('Trace ID        : '.($record->trace_id ?? '-'));
        $this->line('Occurred At     : '.($record->occurred_at?->toIso8601String() ?? '-'));
        $this->line("Attempts        : {$record->attempts}");
        $this->line("Error Code      : {$record->error_code}");
        $this->line('Exception Class : '.($record->exception_class ?? '-'));
        $this->line("Error Message   : {$record->error_message}");
        $this->line('Resolution Note : '.($record->resolution_note ?? '-'));
        $this->newLine();
        $this->info('Payload:');
        $this->line((string) json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if ($record->stack_trace) {
            $this->newLine();
            $this->info('Stack Trace:');
            $this->line($record->stack_trace);
        }

        return self::SUCCESS;
    }

    private function handleReplay(PosSyncPushService $pushService): int
    {
        $record = $this->resolveRecord();
        if (! $record) {
            return self::FAILURE;
        }

        $device = $record->device()->with('outlet.business')->first();
        if (! $device || ! $device->outlet) {
            $this->error("OutletDevice {$record->device_id} tidak ditemukan.");

            return self::FAILURE;
        }

        $payload = is_array($record->payload) ? $record->payload : [];
        $patchOption = $this->option('patch');
        if ($patchOption !== null && trim((string) $patchOption) !== '') {
            $decoded = json_decode((string) $patchOption, true);
            if (! is_array($decoded)) {
                $this->error('Option --patch harus berupa objek JSON yang valid.');

                return self::INVALID;
            }
            $payload = array_replace_recursive($payload, $decoded);
        }

        $result = $pushService->processBatch(
            device: $device,
            operations: [[
                'idempotency_key' => $record->idempotency_key,
                'type' => $record->operation_type,
                'entity_id' => $record->entity_id,
                'occurred_at' => $record->occurred_at?->toIso8601String() ?? now()->toIso8601String(),
                'payload' => $payload,
            ]],
            batchId: (string) Str::uuid(),
            appVersion: $record->app_version,
        );

        $first = $result['results'][0] ?? null;
        $status = (string) ($first['status'] ?? 'rejected');

        if (in_array($status, ['applied', 'duplicate'], true)) {
            $record->refresh()->update([
                'status' => PosSyncDeadLetter::STATUS_REPLAYED,
                'resolved_at' => now(),
                'resolution_note' => (string) ($this->option('note') ?: 'Replayed via pos:dead-letters CLI'),
            ]);
            $this->info("Berhasil replay dead-letter {$record->id} (status: {$status}).");

            return self::SUCCESS;
        }

        $this->error("Replay gagal: [{$first['error_code']}] {$first['error_message']}");

        return self::FAILURE;
    }

    private function handleDismiss(): int
    {
        $record = $this->resolveRecord();
        if (! $record) {
            return self::FAILURE;
        }

        $note = trim((string) ($this->option('note') ?? ''));
        if ($note === '') {
            $this->error('Option --note wajib diisi saat melakukan dismiss.');

            return self::INVALID;
        }

        $record->update([
            'status' => PosSyncDeadLetter::STATUS_DISMISSED,
            'resolved_at' => now(),
            'resolution_note' => $note,
        ]);

        $this->info("Dead-letter {$record->id} ditandai sebagai dismissed.");

        return self::SUCCESS;
    }

    private function resolveRecord(): ?PosSyncDeadLetter
    {
        $id = (string) ($this->argument('id') ?? '');
        if ($id === '' || ! Str::isUuid($id)) {
            $this->error('UUID dead-letter wajib diberikan.');

            return null;
        }

        $record = PosSyncDeadLetter::find($id);
        if (! $record) {
            $this->error("Dead-letter {$id} tidak ditemukan.");

            return null;
        }

        return $record;
    }
}
