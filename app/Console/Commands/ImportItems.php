<?php
namespace App\Console\Commands;

use App\Models\Item;
use App\Models\MasterCategory;
use App\Models\MasterCondition;
use App\Models\MasterStatus;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportItems extends Command
{
    protected $signature = 'items:import
        {file : Path file Excel}
        {--dry-run : Cek saja, tidak menyimpan}
        {--detail : Tampilkan semua baris error}
        {--fill-attrs : Isi atribut wajib yang kosong dengan "-"}
        {--responsible= : Penanggung jawab default bila kolom kosong}';

    protected $description = 'Impor barang dari file Excel (format SIMAN)';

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

        $norm       = fn($name) => Str::lower(trim($name));
        $categories = MasterCategory::pluck('id', 'name')->mapWithKeys(fn($id, $n) => [$norm($n) => $id]);
        $statuses   = MasterStatus::pluck('id', 'name')->mapWithKeys(fn($id, $n) => [$norm($n) => $id]);
        $conditions = MasterCondition::pluck('id', 'name')->mapWithKeys(fn($id, $n) => [$norm($n) => $id]);
        $attrs      = DB::table('master_category_attributes')->get()->groupBy('master_category_id');
        $locs       = DB::table('master_category_locations')->get()->groupBy('master_category_id');
        $users      = User::get(['id', 'name', 'nip']);
        $refs       = DB::table('master_item_references')->pluck('name', 'code');
        $buildings  = DB::table('master_buildings')->get()->mapWithKeys(fn($b) => [$norm($b->name) => $b->id]);
        $rooms      = DB::table('master_rooms')->get();
        $existing   = DB::table('items')->get(['code', 'nup'])
            ->mapWithKeys(fn($i) => [$i->code . '|' . $i->nup => true]);

        $valid   = [];
        $errors  = [];
        $seen    = [];
        $skipped = 0;

        foreach ($rows as $i => $row) {
            $line = $i + 2; // baris 1 = header

            if ($row->filter(fn($v) => trim((string) $v) !== '')->isEmpty()) {
                continue;
            }

            $err = [];

            $code   = $this->clean($this->pick($row, ['kode_barang', 'kode']));
            $nupRaw = $this->pick($row, ['nup']);
            $nup    = null;

            if (! $code) {
                $err[] = 'Kode barang kosong';
            }
            if ($nupRaw === null || ! is_numeric($nupRaw) || (int) $nupRaw != $nupRaw || (int) $nupRaw < 1) {
                $err[] = 'NUP kosong atau bukan bilangan bulat >= 1';
            } else {
                $nup = (int) $nupRaw;
            }

            $name = $this->pick($row, ['nama_barang', 'nama', 'uraian_barang']) ?? ($code ? ($refs[$code] ?? null) : null);
            if (! $name) {
                $err[] = 'Nama barang kosong dan kode tidak ada di referensi';
            }

            $catName    = $this->pick($row, ['kategori']);
            $categoryId = $catName ? ($categories[$norm($catName)] ?? null) : null;
            if (! $categoryId) {
                $err[] = "Kategori tidak dikenal: '{$catName}'";
            }

            $stName   = $this->pick($row, ['status']);
            $statusId = $stName ? ($statuses[$norm($stName)] ?? null) : null;
            if (! $statusId) {
                $err[] = "Status tidak dikenal: '{$stName}'";
            }

            $coName      = $this->pick($row, ['kondisi']);
            $conditionId = $coName ? ($conditions[$norm($coName)] ?? null) : null;
            if (! $conditionId) {
                $err[] = "Kondisi tidak dikenal: '{$coName}'";
            }

            $responsible = $this->pick($row, ['penanggung_jawab']) ?? $this->option('responsible');
            if (! $responsible) {
                $err[] = 'Penanggung jawab kosong (isi kolomnya atau pakai --responsible)';
            }

            $userId  = null;
            $userRaw = $this->pick($row, ['pengguna_barang', 'pengguna', 'nip_pengguna']);
            if ($userRaw) {
                $u = $users->first(fn($x) => (string) $x->nip === (string) $this->clean($userRaw)) ?? $users->first(fn($x) => $norm($x->name) === $norm($userRaw));
                if ($u) {
                    $userId = $u->id;
                } else {
                    $err[] = "Pengguna tidak ditemukan: '{$userRaw}'";
                }
            }

            // Atribut dinamis sesuai kategori
            $attributes = [];
            foreach ($categoryId ? $attrs->get($categoryId, collect()) : [] as $a) {
                $val = $this->pick($row, [Str::slug($a->name, '_'), $a->key]);
                if ($val === null && $a->is_required) {
                    if ($this->option('fill-attrs')) {
                        $val = '-';
                    } else {
                        $err[] = "{$a->name} wajib diisi";
                    }
                }
                if ($val !== null) {
                    $attributes[$a->key] = $val;
                }
            }

            // Lokasi: nama ruangan dicocokkan ke master (opsional: gedung untuk membedakan)
            $locationValues = [];
            if ($categoryId && $locs->has($categoryId)) {
                $roomName     = $this->pick($row, ['ruangan', 'nama_ruangan', 'room']);
                $buildingName = $this->pick($row, ['gedung']);
                $desc         = $this->pick($row, ['uraian_ruangan', 'room_description']);

                if ($roomName) {
                    $candidates = $rooms->filter(fn($r) => $norm($r->name) === $norm($roomName));
                    $buildingOk = true;

                    if ($buildingName) {
                        $bid = $buildings[$norm($buildingName)] ?? null;
                        if ($bid) {
                            $candidates = $candidates->where('master_building_id', $bid);
                        } else {
                            $err[]      = "Gedung tidak dikenal: '{$buildingName}'";
                            $buildingOk = false;
                        }
                    }

                    if ($buildingOk) {
                        if ($candidates->count() === 1) {
                            $room                        = $candidates->first();
                            $locationValues['room']      = $room->name;
                            $locationValues['room_code'] = $room->code ?? '';
                        } elseif ($candidates->count() > 1) {
                            $err[] = "Ruangan '{$roomName}' ada di beberapa gedung, isi kolom Gedung";
                        } else {
                            $err[] = "Ruangan tidak ditemukan di master: '{$roomName}'";
                        }
                    }
                }

                if ($desc) {
                    $locationValues['room_description'] = $desc;
                }
            }

            if ($code && $nup) {
                $key = $code . '|' . $nup;
                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }
                if (isset($seen[$key])) {
                    $err[] = "Kode+NUP dobel dengan baris {$seen[$key]}";
                } else {
                    $seen[$key] = $line;
                }
            }

            if ($err) {
                $errors[] = [$line, implode('; ', $err)];
                continue;
            }

            $valid[] = [
                'name'            => $name,
                'code'            => $code,
                'nup'             => $nup,
                'category_id'     => $categoryId,
                'status_id'       => $statusId,
                'condition_id'    => $conditionId,
                'responsible'     => $responsible,
                'user_id'         => $userId,
                'attributes'      => $attributes,
                'location_values' => $locationValues,
            ];
        }

        if (! $this->option('dry-run') && $valid) {
            DB::transaction(function () use ($valid) {
                foreach ($valid as $data) {
                    Item::create($data);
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
                    $g->count(),
                    $msg,
                    $g->pluck(0)->take(5)->implode(', '),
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

    // Ubah "3100102002.0" / "3.1001E+9" jadi bulat, tapi teks seperti "0123" tetap utuh
    private function clean(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_numeric($v) && preg_match('/[.eE]/', $v)) {
            return sprintf('%.0f', (float) $v);
        }
        return $v;
    }
}
