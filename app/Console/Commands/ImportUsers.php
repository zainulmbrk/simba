<?php
namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportUsers extends Command
{
    protected $signature = 'users:import
        {file : Path file Excel}
        {--dry-run : Cek saja, tidak menyimpan}
        {--detail : Tampilkan semua baris error}
        {--role=user : Role bawaan bila kolom Role kosong (admin/user)}
        {--password= : Password awal untuk semua user baru (kosong = NIP)}';

    protected $description = 'Impor user dari file Excel (user yang sudah ada dilewati)';

    public function handle(): int
    {
        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");
            return self::FAILURE;
        }

        // Baca Excel: baris 1 = header
        $data    = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        $headers = array_map(fn($h) => Str::slug((string) $h, '_'), array_shift($data));
        $rows    = collect($data)->map(fn($r) => collect(
            array_combine($headers, array_slice(array_pad($r, count($headers), null), 0, count($headers)))
        ));

        $existingNip   = User::whereNotNull('nip')->pluck('nip')->map(fn($v) => (string) $v)->flip();
        $existingEmail = User::pluck('email')->map(fn($v) => Str::lower($v))->flip();

        $valid    = [];
        $errors   = [];
        $seenNip  = [];
        $seenMail = [];
        $skipped  = 0;

        foreach ($rows as $i => $row) {
            $line = $i + 2;

            if ($row->filter(fn($v) => trim((string) $v) !== '')->isEmpty()) {
                continue;
            }

            $err = [];

            $name  = $this->pick($row, ['nama', 'name', 'nama_pegawai']);
            $nip   = $this->pick($row, ['nip', 'nip_id']);
            $email = $this->pick($row, ['email']);
            $job   = $this->pick($row, ['jabatan', 'job_title']);
            $phone = $this->pick($row, ['telepon', 'no_hp', 'phone', 'no_telepon']);
            $role  = Str::lower($this->pick($row, ['role']) ?? $this->option('role'));

            if (! $name) {
                $err[] = 'Nama kosong';
            }
            if (! $nip) {
                $err[] = 'NIP kosong';
            } elseif (preg_match('/[eE.]/', $nip)) {
                $err[] = "NIP rusak ('{$nip}'): format kolom NIP di Excel harus Text";
            }
            if (! in_array($role, ['admin', 'user'], true)) {
                $err[] = "Role tidak valid: '{$role}' (harus admin/user)";
            }

            if ($email) {
                $email = Str::lower($email);
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $err[] = "Format email salah: '{$email}'";
                }
            } elseif ($nip) {
                $email = $nip . '@simba.local';
            }

            // User yang sudah ada dilewati
            if (($nip && isset($existingNip[$nip])) || ($email && isset($existingEmail[$email]))) {
                $skipped++;
                continue;
            }

            if ($nip && isset($seenNip[$nip])) {
                $err[] = "NIP dobel dengan baris {$seenNip[$nip]}";
            } elseif ($nip) {
                $seenNip[$nip] = $line;
            }
            if ($email && isset($seenMail[$email])) {
                $err[] = "Email dobel dengan baris {$seenMail[$email]}";
            } elseif ($email) {
                $seenMail[$email] = $line;
            }

            if ($err) {
                $errors[] = [$line, implode('; ', $err)];
                continue;
            }

            $valid[] = [
                'name'              => $name,
                'nip'               => $nip,
                'email'             => $email,
                'job_title'         => $job,
                'phone'             => $phone,
                'role'              => $role,
                'password'          => Hash::make($this->option('password') ?: $nip),
                'email_verified_at' => now(),
            ];
        }

        if (! $this->option('dry-run') && $valid) {
            DB::transaction(function () use ($valid) {
                foreach ($valid as $u) {
                    User::forceCreate($u);
                }
            });
        }

        $this->newLine();
        $this->info(($this->option('dry-run') ? '[DRY RUN] ' : '')
            . 'Siap/masuk: ' . count($valid)
            . ' | Dilewati (sudah ada): ' . $skipped
            . ' | Error: ' . count($errors));

        if ($errors) {
            if ($this->option('detail')) {
                $this->table(['Baris Excel', 'Masalah'], $errors);
            } else {
                $grouped = collect($errors)->groupBy(1)->map(fn($g, $msg) => [
                    $g->count(), $msg, $g->pluck(0)->take(5)->implode(', '),
                ])->values()->all();
                $this->table(['Jumlah', 'Masalah', 'Contoh baris'], $grouped);
            }
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }

    private function pick(Collection $row, array $aliases): ?string
    {
        foreach ($aliases as $a) {
            if ($row->has($a) && trim((string) $row[$a]) !== '') {
                return trim((string) $row[$a]);
            }
        }
        return null;
    }
}
