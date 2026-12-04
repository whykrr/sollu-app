<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairDuplicateShiftsCommand extends Command
{
    protected $signature = 'shifts:repair-duplicates {--dry-run : Tampilkan pasangan duplikat tanpa mengubah database}';

    protected $description = 'Gabungkan record shift open duplikat akibat UUID mismatch ke record shift closed miliknya dan pindahkan relasi transaksi/cash log.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $closedCandidates = Shift::where('status', 'closed')
            ->orderBy('created_at', 'desc')
            ->get()
            ->filter(fn (Shift $shift) => is_numeric((string) $shift->shift_number));

        $mergedCount = 0;
        $usedOpenIds = [];

        foreach ($closedCandidates as $closedShift) {
            $openCandidates = Shift::where('status', 'open')
                ->where('outlet_id', $closedShift->outlet_id)
                ->where('user_id', $closedShift->user_id)
                ->where('opening_cash', $closedShift->opening_cash)
                ->where('shift_number', 'like', 'SH-%')
                ->when(! empty($usedOpenIds), fn ($q) => $q->whereNotIn('id', $usedOpenIds))
                ->get();

            /** @var Shift|null $matchedOpen */
            $matchedOpen = $openCandidates
                ->filter(function (Shift $openShift) use ($closedShift) {
                    $diffSeconds = abs(
                        Carbon::parse($closedShift->created_at)->diffInSeconds(Carbon::parse($openShift->created_at))
                    );

                    return $diffSeconds <= 7200;
                })
                ->sortBy(function (Shift $openShift) use ($closedShift) {
                    $openTs = Carbon::parse($openShift->created_at)->timestamp;
                    $closedTs = Carbon::parse($closedShift->created_at)->timestamp;
                    $isAfter = $openTs > $closedTs ? 100000 : 0;

                    return $isAfter + abs($closedTs - $openTs);
                })
                ->first();

            if (! $matchedOpen) {
                continue;
            }

            $usedOpenIds[] = $matchedOpen->id;
            $txCount = Transaction::where('shift_id', $matchedOpen->id)->count();
            $logCount = ShiftCashLog::where('shift_id', $matchedOpen->id)->count();

            $this->line(sprintf(
                '%s Merge open [%s | %s] -> closed [%s | %s] (tx: %d, logs: %d)',
                $dryRun ? '[DRY-RUN]' : '[REPAIR]',
                $matchedOpen->id,
                $matchedOpen->shift_number,
                $closedShift->id,
                $closedShift->shift_number,
                $txCount,
                $logCount
            ));

            if (! $dryRun) {
                DB::transaction(function () use ($matchedOpen, $closedShift) {
                    Transaction::where('shift_id', $matchedOpen->id)
                        ->update(['shift_id' => $closedShift->id]);

                    ShiftCashLog::where('shift_id', $matchedOpen->id)
                        ->update(['shift_id' => $closedShift->id]);

                    $closedShift->shift_number = $matchedOpen->shift_number;
                    $closedShift->created_at = $matchedOpen->created_at;

                    if ((float) $closedShift->total_sales <= 0) {
                        $computedSales = (float) Transaction::where('shift_id', $closedShift->id)
                            ->where('status', 'completed')
                            ->sum('total');
                        if ($computedSales > 0) {
                            $closedShift->total_sales = $computedSales;
                        }
                    }

                    $closedShift->save();
                    $matchedOpen->delete();
                });
            }

            $mergedCount++;
        }

        $this->info(
            $dryRun
                ? "Ditemukan {$mergedCount} pasangan shift duplikat (dry-run, belum ada perubahan)."
                : "Berhasil menggabungkan dan membersihkan {$mergedCount} pasangan shift duplikat."
        );

        return self::SUCCESS;
    }
}
