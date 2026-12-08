<?php

namespace App\Jobs\Employee;

use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ExcelImportCompleted;
use App\Services\App\Employee\EmployeeService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use Throwable;

class ImportEmployeeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    protected string $userId;

    public ?User $user = null;

    protected string $filePath;

    public function __construct(User $user, string $filePath)
    {
        $this->user = $user;
        $this->userId = $user->id;
        $this->filePath = $filePath;
        $this->onQueue('imports');
    }

    public function getModuleName(): string
    {
        return 'Pegawai';
    }

    public function handle(): void
    {
        DB::disableQueryLog();

        if (! $this->user) {
            $this->user = User::find($this->userId);
        }

        if (! $this->user) {
            return;
        }

        if (! Storage::disk('local')->exists($this->filePath)) {
            $this->notifyFatalFailure('File impor tidak ditemukan di penyimpanan.');

            return;
        }

        config(['excel.imports.heading_row.formatter' => 'none']);
        HeadingRowFormatter::reset();

        $businessId = $this->user->business_id;
        $availableRoles = Role::where('business_id', $businessId)->get();
        $availableOutlets = Outlet::where('business_id', $businessId)->get();
        $rootUser = User::where('business_id', $businessId)->where('is_root_user', true)->first();

        $existingUsers = User::withTrashed()
            ->where('business_id', $businessId)
            ->select(['email', 'phone'])
            ->get();

        $existingEmailsCache = [];
        $existingPhonesCache = [];
        foreach ($existingUsers as $existingUser) {
            if (! empty($existingUser->email)) {
                $existingEmailsCache[mb_strtolower((string) $existingUser->email)] = true;
            }
            if (! empty($existingUser->phone)) {
                $existingPhonesCache[(string) $existingUser->phone] = true;
            }
        }

        $processedResults = [];
        $successCount = 0;
        $failedCount = 0;

        $importClass = new class($this, $availableRoles, $availableOutlets, $rootUser, $existingEmailsCache, $existingPhonesCache, $processedResults, $successCount, $failedCount) implements ToCollection, WithChunkReading, WithHeadingRow
        {
            public function __construct(
                private ImportEmployeeJob $job,
                private Collection $roles,
                private Collection $outlets,
                private ?User $rootUser,
                private array &$existingEmailsCache,
                private array &$existingPhonesCache,
                public array &$results,
                public int &$successCount,
                public int &$failedCount
            ) {}

            public function chunkSize(): int
            {
                return 250;
            }

            public function collection(Collection $rows)
            {
                foreach ($rows as $row) {
                    $rowData = $row->toArray();

                    if (empty(array_filter($rowData, fn ($val) => $val !== null && $val !== ''))) {
                        continue;
                    }

                    $clean = [];
                    foreach ($rowData as $k => $v) {
                        $cleanKey = is_string($k) ? trim($k) : $k;
                        $cleanVal = is_string($v) ? trim($v) : $v;
                        $clean[$cleanKey] = $cleanVal;
                    }

                    $name = $clean['Nama Lengkap'] ?? ($clean['Nama'] ?? null);
                    $email = $clean['Email'] ?? null;
                    $phone = $clean['Nomor Telepon'] ?? ($clean['Telepon'] ?? ($clean['Phone'] ?? null));
                    $pin = $clean['PIN (6 Angka)'] ?? ($clean['PIN'] ?? ($clean['Pin'] ?? null));
                    $roleInput = $clean['Peran'] ?? ($clean['Role'] ?? null);
                    $outletInput = $clean['Outlet'] ?? null;

                    try {
                        $validator = Validator::make([
                            'name' => $name,
                            'email' => $email,
                            'phone' => $phone,
                            'pin' => $pin,
                            'role' => $roleInput,
                        ], [
                            'name' => 'required|string|max:200',
                            'email' => 'required|email|max:200',
                            'phone' => 'nullable|numeric|digits_between:8,16',
                            'pin' => 'required|numeric|digits:6',
                            'role' => 'required|string',
                        ], [
                            'name.required' => 'Nama lengkap wajib diisi.',
                            'email.required' => 'Alamat email wajib diisi.',
                            'email.email' => 'Format email tidak valid.',
                            'pin.required' => 'PIN wajib diisi.',
                            'pin.digits' => 'PIN harus berupa 6 angka.',
                            'role.required' => 'Peran wajib diisi.',
                        ]);

                        if ($validator->fails()) {
                            throw new Exception(implode(', ', $validator->errors()->all()));
                        }

                        $businessId = $this->job->user->business_id;

                        // Check root user protection: Akun Utama cannot be modified or overwritten via employee import
                        if ($this->rootUser) {
                            if ($email && strcasecmp((string) $this->rootUser->email, (string) $email) === 0) {
                                throw new Exception("Email '{$email}' adalah Akun Pemilik Usaha (Root). Akun Utama tidak dapat dimodifikasi atau ditimpa melalui impor pegawai.");
                            }
                            if (! empty($phone) && ! empty($this->rootUser->phone) && $this->rootUser->phone === $phone) {
                                throw new Exception("Nomor telepon '{$phone}' adalah milik Akun Pemilik Usaha (Root). Akun Utama tidak dapat dimodifikasi atau ditimpa melalui impor pegawai.");
                            }
                        }

                        // Check email & phone uniqueness via in-memory cache
                        $normalizedEmail = mb_strtolower((string) $email);
                        if (isset($this->existingEmailsCache[$normalizedEmail])) {
                            throw new Exception("Email '{$email}' sudah terdaftar pada bisnismu.");
                        }

                        if (! empty($phone) && isset($this->existingPhonesCache[(string) $phone])) {
                            throw new Exception("Nomor telepon '{$phone}' sudah digunakan pada bisnismu.");
                        }

                        // Resolve Role
                        $matchedRole = $this->roles->first(function (Role $r) use ($roleInput) {
                            return strcasecmp($r->name, $roleInput) === 0
                                || strcasecmp($r->label ?? '', $roleInput) === 0;
                        });

                        if (! $matchedRole) {
                            $validRoles = $this->roles->map(fn ($r) => $r->label ?? $r->name)->implode(', ');
                            throw new Exception("Peran '{$roleInput}' tidak ditemukan. Pilihan peran yang tersedia: {$validRoles}");
                        }

                        // Resolve Outlets
                        $assignedOutletIds = [];
                        $assignedOutletNames = [];

                        if (! empty($outletInput)) {
                            $requestedOutlets = array_map('trim', explode(',', $outletInput));
                            foreach ($requestedOutlets as $reqName) {
                                $foundOutlet = $this->outlets->first(function (Outlet $o) use ($reqName) {
                                    return strcasecmp($o->name, $reqName) === 0 || strcasecmp($o->slug, $reqName) === 0;
                                });

                                if ($foundOutlet) {
                                    $assignedOutletIds[] = $foundOutlet->id;
                                    $assignedOutletNames[] = $foundOutlet->name;
                                }
                            }
                        }

                        // If no outlets matched or none specified, assign to all available outlets or main outlet
                        if (empty($assignedOutletIds)) {
                            $assignedOutletIds = $this->outlets->pluck('id')->toArray();
                            $assignedOutletNames = $this->outlets->pluck('name')->toArray();
                        }

                        $defaultPassword = EmployeeService::generateDefaultPassword();

                        DB::beginTransaction();
                        try {
                            /** @var User $newUser */
                            $newUser = $this->job->user->business->users()->create([
                                'name' => $name,
                                'email' => $email,
                                'phone' => $phone ?: null,
                                'password' => $defaultPassword,
                                'pin' => (string) $pin,
                                'is_root_user' => false,
                                'email_verified_at' => Carbon::now(),
                            ]);

                            $newUser->assignRole($matchedRole->name);
                            if (! empty($assignedOutletIds)) {
                                $newUser->outlets()->attach($assignedOutletIds);
                            }

                            DB::commit();
                        } catch (Throwable $ex) {
                            DB::rollBack();
                            throw $ex;
                        }

                        $this->existingEmailsCache[$normalizedEmail] = true;
                        if (! empty($phone)) {
                            $this->existingPhonesCache[(string) $phone] = true;
                        }

                        $this->results[] = [
                            'Nama Lengkap' => $name,
                            'Email' => $email,
                            'Nomor Telepon' => $phone ?? '-',
                            'PIN' => $pin,
                            'Peran' => $matchedRole->label ?? $matchedRole->name,
                            'Outlet' => implode(', ', $assignedOutletNames),
                            'Password Default' => $defaultPassword,
                            'Status' => 'Berhasil',
                            'Keterangan' => 'Akun berhasil dibuat',
                        ];
                        $this->successCount++;
                    } catch (Throwable $e) {
                        $this->results[] = [
                            'Nama Lengkap' => $name ?? '-',
                            'Email' => $email ?? '-',
                            'Nomor Telepon' => $phone ?? '-',
                            'PIN' => $pin ?? '-',
                            'Peran' => $roleInput ?? '-',
                            'Outlet' => $outletInput ?? '-',
                            'Password Default' => '-',
                            'Status' => 'Gagal',
                            'Keterangan' => $e->getMessage(),
                        ];
                        $this->failedCount++;
                    }
                }
            }
        };

        try {
            Excel::import($importClass, Storage::disk('local')->path($this->filePath));
        } finally {
            Storage::disk('local')->delete($this->filePath);
        }

        $resultUrl = null;
        if (! empty($processedResults)) {
            Storage::disk('public')->makeDirectory('exports');
            $resultFileName = 'hasil_impor_pegawai_'.time().'.xlsx';
            $resultFilePath = 'exports/'.$resultFileName;

            $exportResults = new class($processedResults) implements FromArray
            {
                public function __construct(private array $data) {}

                public function array(): array
                {
                    if (empty($this->data)) {
                        return [];
                    }
                    $headers = array_keys($this->data[0]);

                    return array_merge([$headers], $this->data);
                }
            };

            Excel::store($exportResults, $resultFilePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
            $resultUrl = route('exports.download', ['file' => $resultFileName]);
        }

        $this->user->notify(new ExcelImportCompleted(
            $this->getModuleName(),
            $successCount,
            $failedCount,
            $resultUrl,
            now()->addDays(7),
            'Unduh Hasil Impor & Password'
        ));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Excel employee import job failed', [
            'user_id' => $this->userId,
            'file_path' => $this->filePath,
            'error' => $exception->getMessage(),
        ]);

        if ($this->filePath !== '' && Storage::disk('local')->exists($this->filePath)) {
            Storage::disk('local')->delete($this->filePath);
        }

        $this->notifyFatalFailure($exception->getMessage());
    }

    protected function notifyFatalFailure(string $errorMessage): void
    {
        $user = $this->user ?? User::find($this->userId);

        if (! $user) {
            return;
        }

        $user->notify(new ExcelImportCompleted(
            moduleName: $this->getModuleName(),
            successCount: 0,
            failedCount: 0,
            errorMessage: $errorMessage,
        ));
    }
}
