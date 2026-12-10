<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class GeneticAlgorithmService
{
    private $populasi;
    private $maxGenerasi;
    private $crossoverRate;
    private $mutationRate;

    public $onGenerationComplete = null;

    private $guruMapels;
    private $kelas;
    private $hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'];

    private $slotWaktuPerHari = [];
    private $maxJamPerHari = [];

    private $prioritasPagiGuruId;
    private $prioritasPagi;

    private $targetBebanJam = [];
    public $onNewBest = null;

    private $maxJamMap = [
        'Senin' => 11, 'Selasa' => 11, 'Rabu' => 11, 'Kamis' => 12, 'Jumat' => 12,
    ];

    private $targetBlokIdealCache = [];
    public $onLog = null;

    private $prioritasPagiMap = [];
    // === 1. TAMBAHKAN PENAMPUNG LOG DI SINI ===
    private $evolutionLogs = [];

    private $guruMapelsArray = [];
    private $kelasArray = [];
    private $dbBebanMap = [];
  public function __construct($params, $guruMapels, $kelas, $prioritasPagi = [])
    {
        $this->populasi = 100;
        $this->maxGenerasi = 500;
        $this->crossoverRate = 0.85;
        $this->mutationRate = 0.20;

        $this->prioritasPagiGuruId = $params['prioritas_pagi_guru_id'] ?? [];
        $this->prioritasPagi = $prioritasPagi;

        foreach ($this->hari as $h) {
            $this->maxJamPerHari[$h] = $this->maxJamMap[$h];

            for ($i = 1; $i <= $this->maxJamPerHari[$h]; $i++) {
                $this->slotWaktuPerHari[$h][$i] = [
                    'mulai' => '07:00:00',
                    'selesai' => '07:35:00'
                ];
            }
        }

        if (isset($params['slot_waktu']) && is_array($params['slot_waktu'])) {
            foreach ($this->hari as $h) {
                if (isset($params['slot_waktu'][$h])) {
                    $this->maxJamPerHari[$h] = count($params['slot_waktu'][$h]);
                    $this->maxJamMap[$h] = $this->maxJamPerHari[$h];
                    foreach ($params['slot_waktu'][$h] as $index => $slot) {
                        $jamKe = $index + 1;
                        $mulai = strlen($slot['mulai']) === 5 ? $slot['mulai'] . ':00' : $slot['mulai'];
                        $selesai = strlen($slot['selesai']) === 5 ? $slot['selesai'] . ':00' : $slot['selesai'];

                        $this->slotWaktuPerHari[$h][$jamKe] = [
                            'mulai' => $mulai,
                            'selesai' => $selesai
                        ];
                    }
                }
            }
        }

        $this->guruMapels = $guruMapels;
        $this->kelas = $kelas;

        // === OPTIMASI: Cache konversi Collection ke Array & Map Beban Jam sekali saja ===
        $this->guruMapelsArray = $guruMapels instanceof \Illuminate\Support\Collection
            ? $guruMapels->all()
            : (array) $guruMapels;

        $this->kelasArray = $kelas instanceof \Illuminate\Support\Collection
            ? $kelas->all()
            : (array) $kelas;

        foreach ($this->guruMapelsArray as $gm) {
            $this->targetBebanJam[$gm->id] = (int) $gm->beban_jam;
            if (!empty($gm->kelas_id) && !empty($gm->mapel_id)) {
                $this->dbBebanMap[$gm->kelas_id][$gm->mapel_id] = (int) $gm->beban_jam;
            }
        }

        $listPrioritas = !empty($prioritasPagi) ? $prioritasPagi : ($params['prioritas_pagi'] ?? []);
        $this->prioritasPagi = $listPrioritas;

        foreach ($listPrioritas as $item) {
            $kelasId = $item['kelas_id'] ?? null;
            $mapelId = $item['mapel_id'] ?? null;
            $guruId  = $item['guru_id'] ?? null;
            $nip     = $item['nip'] ?? null;
            $hari    = $item['hari'] ?? null;

            if ($kelasId && $mapelId && $hari) {
                if ($guruId) {
                    $this->prioritasPagiMap["g_{$guruId}_{$kelasId}_{$mapelId}"] = $hari;
                }
                if ($nip) {
                    $this->prioritasPagiMap["n_{$nip}_{$kelasId}_{$mapelId}"] = $hari;
                }
            }
        }
    }

    private function getMaxJam($hari)
    {
        return $this->maxJamMap[$hari] ?? 11;
    }

    private function getMaxJamInternal($hari)
    {
        return ($this->maxJamMap[$hari] ?? 11) + 1;
    }

    private function getSlotWaktu($hari, $jam)
    {
        return $this->slotWaktuPerHari[$hari][$jam] ?? ['mulai' => '07:00:00', 'selesai' => '07:35:00'];
    }
    private function getPrioritasHari($guruId, $nip, $kelasId, $mapelId)
    {
        if ($guruId && isset($this->prioritasPagiMap["g_{$guruId}_{$kelasId}_{$mapelId}"])) {
            return $this->prioritasPagiMap["g_{$guruId}_{$kelasId}_{$mapelId}"];
        }
        if ($nip && isset($this->prioritasPagiMap["n_{$nip}_{$kelasId}_{$mapelId}"])) {
            return $this->prioritasPagiMap["n_{$nip}_{$kelasId}_{$mapelId}"];
        }
        return null;
    }
    private function catatLog($tahap, $pesan, $dataPerubahan = [])
    {
        $logData = [
            'waktu' => date('Y-m-d H:i:s'),
            'tahap' => $tahap,
            'pesan' => $pesan,
            'data'  => $dataPerubahan
        ];

        // Simpan ke array untuk dilempar ke View
        $this->evolutionLogs[] = $logData;

        // Tulis ke laravel.log dalam bentuk JSON murni
        // Log::info(json_encode($logData));

        if (is_callable($this->onLog)) {
            ($this->onLog)($logData);
        }
    }
    private function getPerubahanKromosomDetail($oldKromosom, $newKromosom)
    {
        $perubahan = [];
        if (empty($oldKromosom)) {
            return ['status' => 'Inisialisasi kromosom terbaik pertama.'];
        }

        foreach ($newKromosom as $kelasId => $gensBaru) {
            $gensLama = $oldKromosom[$kelasId] ?? [];
            foreach ($gensBaru as $chunkId => $genBaru) {
                $genLama = $gensLama[$chunkId] ?? null;
                $namaMapel = $genBaru['nama_mapel'] ?? 'Mapel';
                $namaKelas = $genBaru['nama_kelas'] ?? 'Kelas';

                if (!$genLama) {
                    $perubahan[] = [
                        'tipe' => 'BARU',
                        'pesan' => "Blok $namaMapel ditambahkan di $namaKelas pada {$genBaru['hari']} jam ke-{$genBaru['jam_mulai']}"
                    ];
                } else {
                    $hariLama = $genLama['hari'] ?? '';
                    $jamLama = $genLama['jam_mulai'] ?? 0;
                    $hariBaru = $genBaru['hari'] ?? '';
                    $jamBaru = $genBaru['jam_mulai'] ?? 0;

                    if ($hariLama !== $hariBaru || $jamLama !== $jamBaru) {
                        $perubahan[] = [
                            'tipe' => 'GESER',
                            'mapel' => $namaMapel,
                            'kelas' => $namaKelas,
                            'dari' => "$hariLama Jam $jamLama",
                            'ke' => "$hariBaru Jam $jamBaru"
                        ];
                    }
                }
            }
        }

        // Batasi maksimal 15 detail perubahan agar log tidak terlalu panjang
        return array_slice($perubahan, 0, 15);
    }
 public function generate()
    {
        $this->catatLog('START', 'Memulai inisialisasi populasi penjadwalan...', ['populasi' => $this->populasi, 'max_generasi' => $this->maxGenerasi]);

        $populasiSaatIni = $this->inisialisasiPopulasi();

        foreach ($populasiSaatIni as $index => $kromosom) {
            $populasiSaatIni[$index] = $this->repairKromosom($kromosom);
            $populasiSaatIni[$index] = $this->smartMergeMapelKepecah($populasiSaatIni[$index]);
            $populasiSaatIni[$index] = $this->padatkanJadwalHarian($populasiSaatIni[$index]);
            $populasiSaatIni[$index] = $this->eliminasiMapelPecahHarian($populasiSaatIni[$index]);
            $populasiSaatIni[$index] = $this->agresifSisirSemua($populasiSaatIni[$index]);
        }

        $generasi = 0;
        $bestFitness = -999999.0;
        $bestKromosom = [];
        $stagnantGenerations = 0;
        $lastBestFitness = -999999.0;

        $currentMutationRate = $this->mutationRate ?? 0.30;
        $baseMutationRate = $currentMutationRate;

        while ($generasi < $this->maxGenerasi) {
            $fitnessPopulasi = [];

            foreach ($populasiSaatIni as $kromosom) {
                $fitness = $this->hitungFitness($kromosom, false);
                $fitnessPopulasi[] = [
                    'kromosom' => $kromosom,
                    'fitness'  => $fitness
                ];

                if ($fitness > $bestFitness) {
                    $detailPerubahan = $this->getPerubahanKromosomDetail($bestKromosom, $kromosom);

                    $bestFitness = $fitness;
                    $bestKromosom = $kromosom;
                    $stagnantGenerations = 0;

                    $this->catatLog('NEW_BEST', "Ditemukan jadwal lebih baik pada generasi $generasi", [
                        'generasi' => $generasi,
                        'fitness_baru' => round($bestFitness, 4),
                        'detail_perubahan' => $detailPerubahan
                    ]);

                    if (is_callable($this->onNewBest)) {
                        ($this->onNewBest)($generasi, $bestFitness, $bestKromosom);
                    }
                }
            }

            usort($fitnessPopulasi, function ($a, $b) {
                return $b['fitness'] <=> $a['fitness'];
            });

            if ($bestFitness > $lastBestFitness) {
                $lastBestFitness = $bestFitness;
                $stagnantGenerations = 0;
            } else {
                $stagnantGenerations++;
            }

            if ($stagnantGenerations >= 15) {
                $isSuperStagnant = ($stagnantGenerations >= 30);
                $rasioImigran = $isSuperStagnant ? 0.75 : 0.40;
                $currentMutationRate = min(0.95, $baseMutationRate * ($isSuperStagnant ? 3.0 : 2.0));

                $jumlahImigrant = (int) ($this->populasi * $rasioImigran);

                $this->catatLog('STAGNASI', "Sistem stuck selama $stagnantGenerations generasi. Menyuntikkan imigran baru.", [
                    'generasi' => $generasi,
                    'jumlah_imigran' => $jumlahImigrant,
                    'mutation_rate' => $currentMutationRate
                ]);

                for ($top = 0; $top < min(5, count($fitnessPopulasi)); $top++) {
                    $kroOpt = $fitnessPopulasi[$top]['kromosom'];
                    $kroOpt = $this->smartMergeMapelKepecah($kroOpt);
                    $kroOpt = $this->eliminasiMapelPecahHarian($kroOpt);
                    $kroOpt = $this->agresifSisirSemua($kroOpt, true);
                    $kroOpt = $this->padatkanJadwalHarian($kroOpt);

                    $fitnessPopulasi[$top]['kromosom'] = $kroOpt;
                    $fitnessPopulasi[$top]['fitness'] = $this->hitungFitness($kroOpt, false);
                }

                $populasiBaruImigrant = $this->inisialisasiPopulasi();
                $popSize = count($fitnessPopulasi);

                for ($imm = 0; $imm < min($jumlahImigrant, count($populasiBaruImigrant)); $imm++) {
                    $targetIndex = $popSize - 1 - $imm;
                    if ($targetIndex >= 5) {
                        $immKromosom = $populasiBaruImigrant[$imm];

                        foreach ($immKromosom as $kId => &$gens) {
                            foreach ($gens as $cId => &$gen) {
                                if (mt_rand(1, 100) <= 40) {
                                    $gen['hari'] = $this->hari[array_rand($this->hari)];
                                    $maxH = $this->getMaxJam($gen['hari']);
                                    $gen['jam_mulai'] = mt_rand(1, max(1, $maxH - ($gen['durasi'] ?? 1) + 1));
                                }
                            }
                        }
                        unset($gen, $gens);

                        $immKromosom = $this->repairKromosom($immKromosom);
                        $immKromosom = $this->smartMergeMapelKepecah($immKromosom);
                        $immKromosom = $this->eliminasiMapelPecahHarian($immKromosom);
                        $immKromosom = $this->agresifSisirSemua($immKromosom);
                        $immKromosom = $this->padatkanJadwalHarian($immKromosom);

                        $fitnessPopulasi[$targetIndex] = [
                            'kromosom' => $immKromosom,
                            'fitness'  => $this->hitungFitness($immKromosom, false)
                        ];
                    }
                }

                usort($fitnessPopulasi, function ($a, $b) {
                    return $b['fitness'] <=> $a['fitness'];
                });

                if ($isSuperStagnant) {
                    $stagnantGenerations = 0;
                }
            } else {
                $currentMutationRate = max($baseMutationRate, $currentMutationRate * 0.90);
            }

            if (is_callable($this->onGenerationComplete)) {
                ($this->onGenerationComplete)($generasi, $bestFitness);
            }

            $populasiBaru = [];
            $jumlahElitisme = max(1, (int) ($this->populasi * 0.20));
            for ($e = 0; $e < $jumlahElitisme; $e++) {
                if (isset($fitnessPopulasi[$e])) {
                    $populasiBaru[] = $fitnessPopulasi[$e]['kromosom'];
                }
            }

            $sisaPopulasi = $this->populasi - count($populasiBaru);
            $this->mutationRate = $currentMutationRate;

            for ($i = 0; $i < $sisaPopulasi; $i++) {
                $parent1 = $this->seleksi($fitnessPopulasi);
                $parent2 = $this->seleksi($fitnessPopulasi);

                $child = $this->crossover($parent1, $parent2);
                $child = $this->mutasi($child);
                $child = $this->repairKromosom($child);

                // Gabungkan blok yang pecah secara aman
                $child = $this->smartMergeMapelKepecah($child);
                $child = $this->eliminasiMapelPecahHarian($child);
                $child = $this->agresifSisirSemua($child);
                $child = $this->padatkanJadwalHarian($child);

                $populasiBaru[] = $child;
            }

            if ($bestFitness >= 0.95 || $generasi >= $this->maxGenerasi) {
                break;
            }

            $populasiSaatIni = $populasiBaru;
            $generasi++;
        }

        // Polishing terakhir pada kromosom terbaik sebelum dijadikan jadwal final
        if (!empty($bestKromosom)) {
            $kandidatFinal = $this->eliminasiMapelPecahHarian($bestKromosom);
            $kandidatFinal = $this->agresifSisirSemua($kandidatFinal);
            $kandidatFinal = $this->padatkanJadwalHarian($kandidatFinal);
            $fitnessFinal = $this->hitungFitness($kandidatFinal, false);

            if ($fitnessFinal >= $bestFitness) {
                $bestKromosom = $kandidatFinal;
                $bestFitness = $fitnessFinal;
            }
        }

        $flatJadwal = [];
        if (!empty($bestKromosom)) {
            foreach ($bestKromosom as $kelasId => $gens) {
                foreach ($gens as $chunkId => $gen) {
                    $durasi = (int) ($gen['durasi'] ?? 1);
                    for ($d = 0; $d < $durasi; $d++) {
                        $jamKe = (int) ($gen['jam_mulai'] ?? 1) + $d;
                        $waktu = $this->getSlotWaktu($gen['hari'], $jamKe);

                        $flatJadwal[] = [
                            'guru_id'              => $gen['guru_id'] ?? null,
                            't_list_guru_mapel_id' => $gen['t_list_guru_mapel_id'] ?? null,
                            'blok_id'              => $chunkId . '_' . $d,
                            'mapel_id'             => $gen['mapel_id'] ?? null,
                            'kelas_id'             => $gen['kelas_id'] ?? $kelasId,
                            'nama_kelas'           => $gen['nama_kelas'],
                            'nama_guru'            => $gen['nama_guru'],
                            'hari'                 => $gen['hari'],
                            'jam'                  => $jamKe,
                            'jam_mulai'            => $waktu['mulai'] ?? '00:00',
                            'jam_selesai'          => $waktu['selesai'] ?? '00:00',
                            'is_penjaskes'         => $gen['is_penjaskes'] ?? false
                        ];
                    }
                }
            }
        }

        usort($flatJadwal, function ($a, $b) {
            $hariOrder = ['Senin' => 1, 'Selasa' => 2, 'Rabu' => 3, 'Kamis' => 4, 'Jumat' => 5];
            $kelasCompare = strcmp((string) $a['kelas_id'], (string) $b['kelas_id']);
            if ($kelasCompare !== 0) return $kelasCompare;

            $hariA = $hariOrder[$a['hari']] ?? 99;
            $hariB = $hariOrder[$b['hari']] ?? 99;
            if ($hariA !== $hariB) return $hariA <=> $hariB;

            return $a['jam'] <=> $b['jam'];
        });

        $this->catatLog('FINISH', 'Proses algoritma genetika selesai.', [
            'generasi_terakhir' => $generasi,
            'fitness_terbaik' => round($bestFitness, 4)
        ]);

        return [
            'status'            => 'success',
            'generasi_terakhir' => $generasi,
            'fitness_terbaik'   => round($bestFitness, 6),
            'best_kromosom'     => $bestKromosom,
            'jadwal'            => $flatJadwal,
            'logs'              => $this->evolutionLogs
        ];
    }

    private function inisialisasiPopulasi()
{
    $populasi = [];

    $guruMapelsArray = $this->guruMapels instanceof \Illuminate\Support\Collection
        ? $this->guruMapels->all()
        : (array) $this->guruMapels;

    $totalBebanGuru = [];
    $guruMapelPerKelas = [];

    foreach ($guruMapelsArray as $gm) {
        $guruMapelPerKelas[$gm->kelas_id][] = $gm;
        $gId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : (!empty($gm->nip) ? 'n_' . $gm->nip : 'none');
        if ($gId !== 'none') {
            $totalBebanGuru[$gId] = ($totalBebanGuru[$gId] ?? 0) + (int) $gm->beban_jam;
        }
    }

    $kelasArray = $this->kelas instanceof \Illuminate\Support\Collection ? $this->kelas->all() : (array) $this->kelas;

    $kelasPrioritas = $kelasArray;
    usort($kelasPrioritas, function ($a, $b) use ($guruMapelPerKelas, $totalBebanGuru) {
        $aId = is_object($a) ? ($a->id ?? $a->kelas_id ?? null) : $a;
        $bId = is_object($b) ? ($b->id ?? $b->kelas_id ?? null) : $b;

        $bebanA = 0;
        foreach (($guruMapelPerKelas[$aId] ?? []) as $gm) {
            $gId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : 'none';
            $bebanA += $totalBebanGuru[$gId] ?? 0;
        }

        $bebanB = 0;
        foreach (($guruMapelPerKelas[$bId] ?? []) as $gm) {
            $gId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : 'none';
            $bebanB += $totalBebanGuru[$gId] ?? 0;
        }
        return $bebanB <=> $bebanA;
    });

    for ($i = 0; $i < $this->populasi; $i++) {
        $kromosom = [];
        $matrixGuru = [];
        $matrixKelasGlobal = [];
        $matrixMapelGlobal = [];

        foreach ($kelasPrioritas as $kls) {
            $kId = is_object($kls) ? ($kls->id ?? $kls->kelas_id ?? null) : $kls;
            if (!$kId) continue;

            foreach ($this->hari as $h) {
                $maxH = $this->getMaxJamInternal($h);
                $matrixKelasGlobal[$kId][$h] = array_fill(1, $maxH, false);
                $matrixMapelGlobal[$kId][$h] = [];
            }
        }

        $globalUnassignedChunks = [];

        foreach ($kelasPrioritas as $kls) {
            $kelasId = is_object($kls) ? ($kls->id ?? $kls->kelas_id ?? null) : $kls;
            if (!$kelasId) continue;

            // Ambil nama kelas dari objek kelas atau fallback ke guruMapel
            $namaKelas = is_object($kls) ? ($kls->nama_kelas ?? $kls->nama ?? null) : null;

            $mapelKelas = $guruMapelPerKelas[$kelasId] ?? [];
            if (empty($mapelKelas)) continue;
            if (!isset($kromosom[$kelasId])) $kromosom[$kelasId] = [];

            $allChunksToAllocate = [];
            foreach ($mapelKelas as $gm) {
                $bebanSeharusnya = (int) $gm->beban_jam;
                if ($bebanSeharusnya <= 0) continue;

                if (!$namaKelas && isset($gm->nama_kelas)) {
                    $namaKelas = $gm->nama_kelas;
                }

                $namaMapel = $gm->nama_mapel ?? 'Unknown';
                $namaMapelLower = strtolower($namaMapel);
                $isPenjaskes = str_contains($namaMapelLower, 'penjas') || str_contains($namaMapelLower, 'olahraga');

                $prioritasHari = $this->getPrioritasHari(
                    $gm->guru_id ?? null,
                    $gm->nip ?? null,
                    $kelasId,
                    $gm->mapel_id ?? null
                );

                $chunksDurasi = [];
                if ($isPenjaskes) {
                    $chunksDurasi = [$bebanSeharusnya];
                } else {
                    if ($bebanSeharusnya <= 3) {
                        $chunksDurasi = [$bebanSeharusnya];
                    } else {
                        $chunk1 = (int) ceil($bebanSeharusnya / 2);
                        $chunk2 = (int) floor($bebanSeharusnya / 2);
                        $chunksDurasi = [$chunk1, $chunk2];
                    }
                }

                foreach ($chunksDurasi as $idxChunk => $dur) {
                    // Jika mapel terpecah jadi 2 blok, hanya blok pertama yang dikunci ke prioritas_hari
                    $blokPrioritasHari = ($idxChunk === 0) ? $prioritasHari : null;

                    $allChunksToAllocate[] = [
                        'gm'             => $gm,
                        'durasi'         => $dur,
                        'is_penjaskes'   => $isPenjaskes,
                        'nama_mapel'     => $namaMapel,
                        'prioritas_hari' => $blokPrioritasHari,
                    ];
                }
            }

            // --- HANDLE PRIORITAS: Tempatkan prioritas_hari paling atas ---
            usort($allChunksToAllocate, function ($a, $b) use ($totalBebanGuru) {
                $pagiA = !empty($a['prioritas_hari']) ? 1 : 0;
                $pagiB = !empty($b['prioritas_hari']) ? 1 : 0;

                if ($pagiA !== $pagiB) return $pagiB <=> $pagiA;
                if ($a['is_penjaskes'] && !$b['is_penjaskes']) return -1;
                if (!$a['is_penjaskes'] && $b['is_penjaskes']) return 1;
                if ($a['durasi'] !== $b['durasi']) return $b['durasi'] <=> $a['durasi'];

                $gA = !empty($a['gm']->guru_id) ? 'g_' . $a['gm']->guru_id : 'none';
                $gB = !empty($b['gm']->guru_id) ? 'g_' . $b['gm']->guru_id : 'none';
                return ($totalBebanGuru[$gB] ?? 0) <=> ($totalBebanGuru[$gA] ?? 0);
            });

            $counterId = 1;
            foreach ($allChunksToAllocate as $item) {
                $gm = $item['gm'];
                $durasiChunk = $item['durasi'];
                $isPenjaskes = $item['is_penjaskes'];
                $namaMapel = $item['nama_mapel'];
                $prioritasHari = $item['prioritas_hari'] ?? null;

                // --- HANDLE MAPEL_ID NULL: Buat kunci unik jika mapel_id kosong ---
                $mapelId = $gm->mapel_id;
                $mapelCheckKey = !empty($mapelId) ? $mapelId : 'gm_' . $gm->id;

                $guruId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : (!empty($gm->nip) ? 'n_' . $gm->nip : 'none');
                $isPrioritasPagi = !empty($prioritasHari);

                $chunkId = 'gm_' . $gm->id . '_b_' . $counterId . '_p_' . $i;
                $counterId++;

                $assignedHari = null;
                $assignedJam = null;

                // --- HANDLE HARI: Dahulukan prioritas_hari jika ada ---
                if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
                    $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                    shuffle($hariLain);
                    $hariCekList = array_merge([$prioritasHari], $hariLain);
                } else {
                    $hariCekList = $this->hari;
                    shuffle($hariCekList);
                }

                foreach ($hariCekList as $hari) {
                    $maxH = $this->getMaxJamInternal($hari);
                    $batasMulaiJam = $isPenjaskes ? 1 : ($maxH - $durasiChunk + 1);

                    if (!$isPenjaskes && isset($matrixMapelGlobal[$kelasId][$hari][$mapelCheckKey])) continue;

                    for ($jm = 1; $jm <= $batasMulaiJam; $jm++) {
                        $bisa = true;
                        for ($d = 0; $d < $durasiChunk; $d++) {
                            $jamCek = $jm + $d;
                            if (
                                !empty($matrixKelasGlobal[$kelasId][$hari][$jamCek]) ||
                                (!$isPenjaskes && $guruId !== 'none' && !empty($matrixGuru[$guruId][$hari][$jamCek]))
                            ) {
                                $bisa = false;
                                break;
                            }
                        }
                        if ($bisa) {
                            $assignedHari = $hari;
                            $assignedJam = $jm;
                            break 2;
                        }
                    }
                }

                if ($assignedHari && $assignedJam) {
                    for ($d = 0; $d < $durasiChunk; $d++) {
                        $jamCek = $assignedJam + $d;
                        $matrixKelasGlobal[$kelasId][$assignedHari][$jamCek] = true;
                        if (!$isPenjaskes && $guruId !== 'none') $matrixGuru[$guruId][$assignedHari][$jamCek] = true;
                    }
                    if (!$isPenjaskes) $matrixMapelGlobal[$kelasId][$assignedHari][$mapelCheckKey] = true;

                    $kromosom[$kelasId][$chunkId] = [
                        'guru_id'              => $gm->guru_id ?? null,
                        'nip'                  => $gm->nip ?? null,
                        'g_id'                 => $guruId,
                        't_list_guru_mapel_id' => $gm->id,
                        'blok_id'              => $chunkId,
                        'nama_guru'            => $gm->nama_guru ?? null,
                        'nama_kelas'           => $namaKelas ?? ($gm->nama_kelas ?? null),
                        'mapel_id'             => $mapelId,
                        'nama_mapel'           => $namaMapel,
                        'kelas_id'             => $kelasId,
                        'hari'                 => $assignedHari,
                        'jam_mulai'            => (int) $assignedJam,
                        'durasi'               => (int) $durasiChunk,
                        'is_penjaskes'         => $isPenjaskes,
                        'prioritas_pagi'       => $isPrioritasPagi,
                        'prioritas_hari'       => $prioritasHari,
                    ];
                } else {
                    $globalUnassignedChunks[] = [
                        'kelas_id'        => $kelasId,
                        'gm'              => $gm,
                        'chunk_id'        => $chunkId,
                        'durasi'          => $durasiChunk,
                        'is_penjaskes'    => $isPenjaskes,
                        'nama_mapel'      => $namaMapel,
                        'guru_id'         => $guruId,
                        'mapel_id'        => $mapelId,
                        'mapel_check_key' => $mapelCheckKey,
                        'nama_kelas'      => $namaKelas ?? ($gm->nama_kelas ?? null),
                        'prioritas_pagi'  => $isPrioritasPagi,
                        'prioritas_hari'  => $prioritasHari,
                    ];
                }
            }
        }

        foreach ($globalUnassignedChunks as $unassigned) {
            $kelasId = $unassigned['kelas_id'];
            $gm = $unassigned['gm'];
            $chunkId = $unassigned['chunk_id'];
            $durasiChunk = $unassigned['durasi'];
            $isPenjaskes = $unassigned['is_penjaskes'];
            $namaMapel = $unassigned['nama_mapel'];
            $guruId = $unassigned['guru_id'];
            $mapelId = $unassigned['mapel_id'];
            $mapelCheckKey = $unassigned['mapel_check_key'] ?? (!empty($mapelId) ? $mapelId : 'gm_' . $gm->id);
            $namaKelasUnassigned = $unassigned['nama_kelas'] ?? ($gm->nama_kelas ?? null);
            $prioritasHari = $unassigned['prioritas_hari'] ?? null;
            $isPrioritasPagi = $unassigned['prioritas_pagi'] ?? false;

            $assignedHari = null;
            $assignedJam = null;

            if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
                $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                shuffle($hariLain);
                $hariAcak = array_merge([$prioritasHari], $hariLain);
            } else {
                $hariAcak = $this->hari;
                shuffle($hariAcak);
            }

            foreach ($hariAcak as $hari) {
                $maxH = $this->getMaxJamInternal($hari);
                $batasMulaiJam = $isPenjaskes ? 1 : ($maxH - $durasiChunk + 1);

                for ($jm = 1; $jm <= $batasMulaiJam; $jm++) {
                    $bisaSteril = true;
                    for ($d = 0; $d < $durasiChunk; $d++) {
                        $jamCek = $jm + $d;
                        if (
                            !empty($matrixKelasGlobal[$kelasId][$hari][$jamCek]) ||
                            (!$isPenjaskes && $guruId !== 'none' && !empty($matrixGuru[$guruId][$hari][$jamCek]))
                        ) {
                            $bisaSteril = false;
                            break;
                        }
                    }
                    if ($bisaSteril) {
                        $assignedHari = $hari;
                        $assignedJam = $jm;
                        break 2;
                    }
                }
            }

            if ($assignedHari && $assignedJam) {
                for ($d = 0; $d < $durasiChunk; $d++) {
                    $jamCek = $assignedJam + $d;
                    $matrixKelasGlobal[$kelasId][$assignedHari][$jamCek] = true;
                    if (!$isPenjaskes && $guruId !== 'none') $matrixGuru[$guruId][$assignedHari][$jamCek] = true;
                }
                if (!$isPenjaskes) $matrixMapelGlobal[$kelasId][$assignedHari][$mapelCheckKey] = true;

                $kromosom[$kelasId][$chunkId] = [
                    'guru_id'              => $gm->guru_id ?? null,
                    'nip'                  => $gm->nip ?? null,
                    'g_id'                 => $guruId,
                    't_list_guru_mapel_id' => $gm->id,
                    'blok_id'              => $chunkId,
                    'nama_guru'            => $gm->nama_guru ?? null,
                    'nama_kelas'           => $namaKelasUnassigned,
                    'mapel_id'             => $mapelId,
                    'nama_mapel'           => $namaMapel,
                    'kelas_id'             => $kelasId,
                    'hari'                 => $assignedHari,
                    'jam_mulai'            => (int) $assignedJam,
                    'durasi'               => (int) $durasiChunk,
                    'is_penjaskes'         => $isPenjaskes,
                    'prioritas_pagi'       => $isPrioritasPagi,
                    'prioritas_hari'       => $prioritasHari,
                ];
            } else {
                $sisaDurasi = $durasiChunk;
                $hariFallback = ($isPrioritasPagi && in_array($prioritasHari, $this->hari))
                    ? array_merge([$prioritasHari], array_values(array_diff($this->hari, [$prioritasHari])))
                    : $this->hari;

                foreach ($hariFallback as $hCoba) {
                    if (!$isPenjaskes && isset($matrixMapelGlobal[$kelasId][$hCoba][$mapelCheckKey])) continue;

                    $maxHInternal = $this->getMaxJamInternal($hCoba);
                    for ($jCoba = 1; $jCoba <= $maxHInternal; $jCoba++) {
                        $kelasKosong = empty($matrixKelasGlobal[$kelasId][$hCoba][$jCoba]);
                        $guruKosong = ($guruId === 'none') || empty($matrixGuru[$guruId][$hCoba][$jCoba]);

                        if ($kelasKosong && $guruKosong) {
                            $newChunkId = $chunkId . '_split_' . $sisaDurasi;
                            $matrixKelasGlobal[$kelasId][$hCoba][$jCoba] = true;
                            if (!$isPenjaskes && $guruId !== 'none') {
                                $matrixGuru[$guruId][$hCoba][$jCoba] = true;
                            }
                            if (!$isPenjaskes) $matrixMapelGlobal[$kelasId][$hCoba][$mapelCheckKey] = true;

                            $kromosom[$kelasId][$newChunkId] = [
                                'guru_id'              => $gm->guru_id ?? null,
                                'nip'                  => $gm->nip ?? null,
                                'g_id'                 => $guruId,
                                't_list_guru_mapel_id' => $gm->id,
                                'blok_id'              => $newChunkId,
                                'nama_guru'            => $gm->nama_guru ?? null,
                                'nama_kelas'           => $namaKelasUnassigned,
                                'mapel_id'             => $mapelId,
                                'nama_mapel'           => $namaMapel,
                                'kelas_id'             => $kelasId,
                                'hari'                 => $hCoba,
                                'jam_mulai'            => (int) $jCoba,
                                'durasi'               => 1,
                                'is_penjaskes'         => $isPenjaskes,
                                'prioritas_pagi'       => $isPrioritasPagi,
                                'prioritas_hari'       => $prioritasHari,
                            ];

                            $sisaDurasi--;
                            if ($sisaDurasi == 0) break 2;
                        }
                    }
                }
            }
        }
        $populasi[] = $kromosom;
    }

    return $populasi;
}
    private function hitungJumlahBlokIdeal($kelasId, $guruMapelsArray)
    {
        $totalBlokIdeal = 0;
        foreach ($guruMapelsArray as $gm) {
            if (($gm->kelas_id ?? null) != $kelasId) continue;

            $beban = (int) $gm->beban_jam;
            if ($beban <= 0) continue;

            $namaMapelLower = strtolower($gm->nama_mapel ?? '');
            $isPenjaskes = str_contains($namaMapelLower, 'penjas') || str_contains($namaMapelLower, 'olahraga');

            if ($isPenjaskes) {
                $totalBlokIdeal += 1;
            } else {
                if ($beban <= 3) {
                    $totalBlokIdeal += 1;
                } else {
                    $totalBlokIdeal += 2;
                }
            }
        }
        return $totalBlokIdeal;
    }

private function hitungFitness($kromosom, $isDebug = false)
    {
        $totalPenaltiKeras = 0;
        $totalPenaltiLunak = 0;

        $trackerGuru = [];
        $trackerKelas = [];
        $mapelHarianTracker = [];
        $penaltyArray = [
            'guru' => 0,
            'kelas' => 0,
            'mapel' => 0,
            'blok' => 0,
            'jam_bolong' => 0,
            'prioritas' => 0
        ];

        foreach ($kromosom as $kelasId => $gens) {
            if (!isset($this->targetBlokIdealCache[$kelasId])) {
                $this->targetBlokIdealCache[$kelasId] = $this->hitungJumlahBlokIdeal($kelasId, $this->guruMapelsArray);
            }
            $targetBlokIdeal = $this->targetBlokIdealCache[$kelasId];

            $aktualBlok = count($gens);
            if ($aktualBlok !== $targetBlokIdeal) {
                $totalPenaltiLunak += abs($targetBlokIdeal - $aktualBlok) * 2;
            }

            foreach ($gens as $gen) {
                $mId = $gen['mapel_id'] ?? null;
                $durasi = (int)($gen['durasi'] ?? 1);
                $hari = $gen['hari'] ?? null;
                $jamMulai = (int)($gen['jam_mulai'] ?? 1);

                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;
                $prioritasHari = $gen['prioritas_hari'] ?? null;

                if (!$hari || !$jamMulai) {
                    $totalPenaltiKeras += 10;
                    $penaltyArray['jam_bolong'] += 10;
                    continue;
                }

                if (!empty($prioritasHari)) {
                    if ($hari !== $prioritasHari) {
                        $totalPenaltiKeras += 150;
                        $penaltyArray['prioritas'] += 150;
                    } elseif ($jamMulai > 1) {
                        $penaltiJamPagi = ($jamMulai - 1) * 15;
                        $totalPenaltiLunak += $penaltiJamPagi;
                        $penaltyArray['prioritas'] += $penaltiJamPagi;
                    }
                }

                if ($isPenjaskes) {
                    $jamAkhir = $jamMulai + $durasi - 1;
                    if ($jamMulai > 1 || $jamAkhir > 3) {
                        $totalPenaltiLunak += 5;
                        $penaltyArray['mapel'] += 5;
                    }
                }

                if ($mId) {
                    if (!isset($mapelHarianTracker[$kelasId][$hari][$mId])) {
                        $mapelHarianTracker[$kelasId][$hari][$mId] = 0;
                    }
                    $mapelHarianTracker[$kelasId][$hari][$mId]++;
                }

                $maxJamHariIni = $this->maxJamMap[$hari] ?? 11;

                for ($d = 0; $d < $durasi; $d++) {
                    $jam = $jamMulai + $d;

                    if ($jam > $maxJamHariIni) {
                        $totalPenaltiKeras += 100;
                        $penaltyArray['jam_bolong'] += 1000;
                    }

                    if (!isset($trackerKelas[$kelasId][$hari])) {
                        $trackerKelas[$kelasId][$hari] = ['min' => $jam, 'max' => $jam, 'jams' => []];
                    } else {
                        if ($jam < $trackerKelas[$kelasId][$hari]['min']) $trackerKelas[$kelasId][$hari]['min'] = $jam;
                        if ($jam > $trackerKelas[$kelasId][$hari]['max']) $trackerKelas[$kelasId][$hari]['max'] = $jam;
                    }

                    if (isset($trackerKelas[$kelasId][$hari]['jams'][$jam])) {
                        $totalPenaltiKeras += 100;
                        $penaltyArray['kelas'] += 100;
                    } else {
                        $trackerKelas[$kelasId][$hari]['jams'][$jam] = true;
                    }

                    if ($gId !== 'none' && !$isPenjaskes) {
                        if (isset($trackerGuru[$gId][$hari][$jam])) {
                            $totalPenaltiKeras += 300;
                            $penaltyArray['guru'] += 300;
                        } else {
                            $trackerGuru[$gId][$hari][$jam] = true;
                        }
                    }
                }
            }
        }

        foreach ($trackerKelas as $kId => $hariList) {
            foreach ($hariList as $hari => $data) {
                $minJam = $data['min'];
                $maxJamValid = min($data['max'], $this->maxJamMap[$hari] ?? 11);

                if ($minJam > 1) {
                    $totalPenaltiLunak += ($minJam - 1) * 2;
                    $penaltyArray['jam_bolong'] += ($minJam - 1) * 2;
                }

                $jumlahJamAktif = count($data['jams']);
                $rentangJam = ($maxJamValid - $minJam) + 1;

                if ($rentangJam > $jumlahJamAktif) {
                    $totalPenaltiLunak += ($rentangJam - $jumlahJamAktif) * 3;
                    $penaltyArray['jam_bolong'] += ($rentangJam - $jumlahJamAktif) * 3;
                }
            }
        }

        foreach ($mapelHarianTracker as $kId => $hariList) {
            foreach ($hariList as $hari => $mList) {
                foreach ($mList as $mId => $count) {
                    if ($count > 1) {
                        $totalPenaltiLunak += ($count - 1) * 5;
                        $penaltyArray['mapel'] += ($count - 1) * 5;
                    }
                }
            }
        }

        if ($isDebug) {
            Log::info("PENALTI KERAS: " . $totalPenaltiKeras . ", PENALTI LUNAK: " . $totalPenaltiLunak);
            Log::info("DETAIL PENALTI: " . json_encode($penaltyArray));
        }

        if ($totalPenaltiKeras > 0) {
            $fitness = round(0.50 / (1.0 + ($totalPenaltiKeras / 200.0)), 6);
        } else {
            $fitness = round(0.70 + (0.30 / (1.0 + ($totalPenaltiLunak / 200.0))), 6);
        }

        return $fitness;
    }
private function repairKromosom($kromosom)
{
    $matrixKelas = [];
    $matrixGuru = [];
    $matrixMapel = [];
    $cleanedKromosom = [];
    $unassignedChunks = [];

    // $kelasArray = $this->kelas instanceof \Illuminate\Support\Collection ? $this->kelas->all() : (array) $this->kelas;

    foreach ($this->kelasArray as $kls) {
        $kId = is_object($kls) ? ($kls->id ?? $kls->kelas_id ?? null) : $kls;
        if (!$kId) continue;
        foreach ($this->hari as $h) {
            $maxH = $this->getMaxJam($h);
            for ($jm = 1; $jm <= $maxH; $jm++) {
                $matrixKelas[$kId][$h][$jm] = false;
            }
            $matrixMapel[$kId][$h] = [];
        }
    }

    // Langkah 1: Validasi gen yang sudah ada; utamakan gen prioritas_pagi dicek lebih dulu agar tidak tergeser
    foreach ($kromosom as $kelasId => $gens) {
        if (!isset($cleanedKromosom[$kelasId])) $cleanedKromosom[$kelasId] = [];

        uasort($gens, function ($a, $b) {
            $pagiA = !empty($a['prioritas_hari']) ? 1 : 0;
            $pagiB = !empty($b['prioritas_hari']) ? 1 : 0;
            return $pagiB <=> $pagiA;
        });

        foreach ($gens as $cId => $gen) {
            $hari = $gen['hari'] ?? null;
            $jamMulai = $gen['jam_mulai'] ?? null;
            $durasi = $gen['durasi'] ?? 0;
            $mapelId = $gen['mapel_id'] ?? null;
            $guruId = $gen['g_id'] ?? 'none';
            $isPenjaskes = $gen['is_penjaskes'] ?? false;
            $prioritasHari = $gen['prioritas_hari'] ?? null;

            // Jika punya prioritas_hari tetapi hari saat ini tidak sesuai target, lempar ke unassigned untuk diperbaiki
            if (!empty($prioritasHari) && $hari !== $prioritasHari) {
                $unassignedChunks[] = $gen;
                continue;
            }

            if (!$hari || !$jamMulai || $durasi <= 0 || (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hari][$mapelId]))) {
                $unassignedChunks[] = $gen;
                continue;
            }

            $maxH = $this->getMaxJam($hari);
            $bisa = true;

            for ($d = 0; $d < $durasi; $d++) {
                $jamCek = $jamMulai + $d;
                if ($jamCek > $maxH || $jamCek < 1) {
                    $bisa = false;
                    break;
                }
                if (!empty($matrixKelas[$kelasId][$hari][$jamCek])) {
                    $bisa = false;
                    break;
                }
                if (!$isPenjaskes && $guruId !== 'none' && !empty($matrixGuru[$guruId][$hari][$jamCek])) {
                    $bisa = false;
                    break;
                }
            }

            if ($bisa) {
                for ($d = 0; $d < $durasi; $d++) {
                    $jamCek = $jamMulai + $d;
                    $matrixKelas[$kelasId][$hari][$jamCek] = true;
                    if (!$isPenjaskes && $guruId !== 'none') {
                        $matrixGuru[$guruId][$hari][$jamCek] = true;
                    }
                }
                if (!$isPenjaskes && $mapelId) {
                    $matrixMapel[$kelasId][$hari][$mapelId] = true;
                }
                $cleanedKromosom[$kelasId][$cId] = $gen;
            } else {
                $unassignedChunks[] = $gen;
            }
        }
    }

    // Langkah 2: Urutkan unassignedChunks agar prioritas_hari ditempatkan lebih dulu
    usort($unassignedChunks, function ($a, $b) {
        $pagiA = !empty($a['prioritas_hari']) ? 1 : 0;
        $pagiB = !empty($b['prioritas_hari']) ? 1 : 0;
        return $pagiB <=> $pagiA;
    });

    $failedChunks = [];
    foreach ($unassignedChunks as $gen) {
        $kelasId = $gen['kelas_id'] ?? null;
        if (!$kelasId) continue;

        $durasi = $gen['durasi'] ?? 1;
        $mapelId = $gen['mapel_id'] ?? null;
        $guruId = $gen['g_id'] ?? 'none';
        $isPenjaskes = $gen['is_penjaskes'] ?? false;
        $cId = $gen['blok_id'] ?? ('chunk_' . uniqid());
        $prioritasHari = $gen['prioritas_hari'] ?? null;
        $isPrioritasPagi = !empty($prioritasHari);

        $assignedHari = null;
        $assignedJam = null;

        // Dahulukan prioritasHari jika ada
        if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
            $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
            shuffle($hariLain);
            $hariCekList = array_merge([$prioritasHari], $hariLain);
        } else {
            $hariCekList = $this->hari;
            shuffle($hariCekList);
        }

        foreach ($hariCekList as $hariCoba) {
            if (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hariCoba][$mapelId])) continue;

            $maxH = $this->getMaxJam($hariCoba);
            $batasMulai = $isPenjaskes ? min(3, $maxH - $durasi + 1) : ($maxH - $durasi + 1);

            for ($jmCoba = 1; $jmCoba <= $batasMulai; $jmCoba++) {
                $bisaSteril = true;
                for ($d = 0; $d < $durasi; $d++) {
                    $jamCek = $jmCoba + $d;
                    if (
                        !empty($matrixKelas[$kelasId][$hariCoba][$jamCek]) ||
                        (!$isPenjaskes && $guruId !== 'none' && !empty($matrixGuru[$guruId][$hariCoba][$jamCek]))
                    ) {
                        $bisaSteril = false;
                        break;
                    }
                }
                if ($bisaSteril) {
                    $assignedHari = $hariCoba;
                    $assignedJam = $jmCoba;
                    break 2;
                }
            }
        }

        if ($assignedHari && $assignedJam) {
            for ($d = 0; $d < $durasi; $d++) {
                $jamCek = $assignedJam + $d;
                $matrixKelas[$kelasId][$assignedHari][$jamCek] = true;
                if (!$isPenjaskes && $guruId !== 'none') $matrixGuru[$guruId][$assignedHari][$jamCek] = true;
            }
            if (!$isPenjaskes && $mapelId) $matrixMapel[$kelasId][$assignedHari][$mapelId] = true;

            $gen['hari'] = $assignedHari;
            $gen['jam_mulai'] = (int) $assignedJam;
            $cleanedKromosom[$kelasId][$cId] = $gen;
        } else {
            $failedChunks[] = $gen;
        }
    }

    // Langkah 3: Fallback jika masih ada gen yang belum dapat slot steril
    foreach ($failedChunks as $gen) {
        $kelasId = $gen['kelas_id'] ?? null;
        if (!$kelasId) continue;

        $durasi = $gen['durasi'] ?? 1;
        $mapelId = $gen['mapel_id'] ?? null;
        $guruId = $gen['g_id'] ?? 'none';
        $isPenjaskes = $gen['is_penjaskes'] ?? false;
        $cId = $gen['blok_id'] ?? ('chunk_p3_' . uniqid());
        $prioritasHari = $gen['prioritas_hari'] ?? null;
        $isPrioritasPagi = !empty($prioritasHari);

        $placed = false;

        if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
            $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
            shuffle($hariLain);
            $hariCekList = array_merge([$prioritasHari], $hariLain);
        } else {
            $hariCekList = $this->hari;
            shuffle($hariCekList);
        }

        foreach ($hariCekList as $hCoba) {
            if (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hCoba][$mapelId])) continue;

            $maxH = $this->getMaxJam($hCoba);
            $batasMulai = $maxH - $durasi + 1;

            for ($jCoba = 1; $jCoba <= $batasMulai; $jCoba++) {
                $kelasKosong = true;
                for ($d = 0; $d < $durasi; $d++) {
                    if (!empty($matrixKelas[$kelasId][$hCoba][$jCoba + $d])) {
                        $kelasKosong = false;
                        break;
                    }
                }

                if ($kelasKosong) {
                    for ($d = 0; $d < $durasi; $d++) {
                        $jamCek = $jCoba + $d;
                        $matrixKelas[$kelasId][$hCoba][$jamCek] = true;
                        if (!$isPenjaskes && $guruId !== 'none') {
                            $matrixGuru[$guruId][$hCoba][$jamCek] = true;
                        }
                    }
                    if (!$isPenjaskes && $mapelId) $matrixMapel[$kelasId][$hCoba][$mapelId] = true;

                    $gen['hari'] = $hCoba;
                    $gen['jam_mulai'] = (int) $jCoba;
                    $cleanedKromosom[$kelasId][$cId] = $gen;
                    $placed = true;
                    break 2;
                }
            }
        }

        if (!$placed) {
            $sisaJP = $durasi;
            $hariDarurat = ($isPrioritasPagi && in_array($prioritasHari, $this->hari))
                ? array_merge([$prioritasHari], array_values(array_diff($this->hari, [$prioritasHari])))
                : $this->hari;

            foreach ($hariDarurat as $hCoba) {
                $maxH = $this->getMaxJam($hCoba);
                for ($jCoba = 1; $jCoba <= $maxH; $jCoba++) {
                    if ($sisaJP > 0 && empty($matrixKelas[$kelasId][$hCoba][$jCoba])) {
                        $newSubId = $cId . '_p4_' . $sisaJP . '_' . uniqid();
                        $genP4 = $gen;
                        $genP4['hari'] = $hCoba;
                        $genP4['jam_mulai'] = $jCoba;
                        $genP4['durasi'] = 1;

                        $matrixKelas[$kelasId][$hCoba][$jCoba] = true;
                        if (!$isPenjaskes && $guruId !== 'none') {
                            $matrixGuru[$guruId][$hCoba][$jCoba] = true;
                        }

                        $cleanedKromosom[$kelasId][$newSubId] = $genP4;
                        $sisaJP--;
                    }
                }
            }
        }
    }

    $kromosom = $this->fixInternalClassOverlaps($cleanedKromosom);

    return $this->restoreBebanJamDatabase($kromosom);
}
 private function restoreBebanJamDatabase($kromosom)
    {
        foreach ($kromosom as $kId => &$gens) {
            $aktualMapel = [];
            foreach ($gens as $cId => $gen) {
                $mId = $gen['mapel_id'] ?? null;
                if ($mId) {
                    $aktualMapel[$mId] = ($aktualMapel[$mId] ?? 0) + (int)($gen['durasi'] ?? 0);
                }
            }

            foreach ($aktualMapel as $mId => $durasiSekarang) {
                $targetBeban = $this->dbBebanMap[$kId][$mId] ?? $durasiSekarang;

                if ($durasiSekarang < $targetBeban) {
                    $kekurangan = $targetBeban - $durasiSekarang;

                    foreach ($gens as $cId => &$gen) {
                        if (($gen['mapel_id'] ?? null) == $mId) {
                            $gen['durasi'] += $kekurangan;
                            break;
                        }
                    }
                    unset($gen);
                } elseif ($durasiSekarang > $targetBeban) {
                    $kelebihan = $durasiSekarang - $targetBeban;

                    foreach ($gens as $cId => &$gen) {
                        if (($gen['mapel_id'] ?? null) == $mId && $gen['durasi'] > $kelebihan) {
                            $gen['durasi'] -= $kelebihan;
                            break;
                        }
                    }
                    unset($gen);
                }
            }
        }
        unset($gens);

        return $kromosom;
    }

private function eliminasiMapelPecahHarian($kromosom)
    {
        $matrixKelas = [];
        $matrixGuru = [];
        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int)($gen['jam_mulai'] ?? 1);
                $dur = (int)($gen['durasi'] ?? 1);
                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if (!$h) continue;
                for ($d = 0; $d < $dur; $d++) {
                    $matrixKelas[$kId][$h][$jm + $d] = $cId;
                    if (!$isPenjaskes && $gId !== 'none') {
                        $matrixGuru[$gId][$h][$jm + $d] = $kId;
                    }
                }
            }
        }

        foreach ($kromosom as $kId => &$gens) {
            // 1. GABUNGKAN DULU YANG TERPISAH DI HARI YANG SAMA (Termasuk yang terhalang mapel lain di tengah)
            $mapelHariGroup = [];
            foreach ($gens as $cId => $gen) {
                // Gunakan fallback t_list_guru_mapel_id jika mapel_id null
                $mKey = !empty($gen['mapel_id']) ? 'm_' . $gen['mapel_id'] : 'gm_' . ($gen['t_list_guru_mapel_id'] ?? $cId);
                $h = $gen['hari'] ?? null;
                if ($h && !($gen['is_penjaskes'] ?? false)) {
                    $mapelHariGroup[$mKey][$h][$cId] = $gen;
                }
            }

            foreach ($mapelHariGroup as $mKey => $hariList) {
                foreach ($hariList as $hari => $chunks) {
                    if (count($chunks) <= 1) continue;

                    uasort($chunks, fn($a, $b) => ($a['jam_mulai'] ?? 1) <=> ($b['jam_mulai'] ?? 1));
                    $cIds = array_keys($chunks);
                    $cMainId = $cIds[0];

                    for ($i = 1; $i < count($cIds); $i++) {
                        $cPisahId = $cIds[$i];
                        if (!isset($gens[$cMainId]) || !isset($gens[$cPisahId])) continue;

                        $genMain = $gens[$cMainId];
                        $genPisah = $gens[$cPisahId];

                        $jMain = (int)$genMain['jam_mulai'];
                        $durMain = (int)($genMain['durasi'] ?? 1);
                        $jPisah = (int)$genPisah['jam_mulai'];
                        $durPisah = (int)($genPisah['durasi'] ?? 1);
                        $gMainId = $genMain['g_id'] ?? 'none';

                        // Kasus A: Sudah bersebelahan langsung -> langsung satukan
                        if ($jMain + $durMain === $jPisah) {
                            $gens[$cMainId]['durasi'] = $durMain + $durPisah;
                            for ($d = 0; $d < $durPisah; $d++) {
                                $matrixKelas[$kId][$hari][$jPisah + $d] = $cMainId;
                            }
                            unset($gens[$cPisahId]);
                            continue;
                        }

                        // Kasus B: Terhalang mapel lain di tengah (seperti Bahasa Arab - Tata Rias - Bahasa Arab)
                        // Cek apakah blok penghalang tepat di sebelah cMainId bisa ditukar posisinya dengan cPisahId
                        $jamPenghalang = $jMain + $durMain;
                        $cPenghalangId = $matrixKelas[$kId][$hari][$jamPenghalang] ?? null;

                        if ($cPenghalangId && isset($gens[$cPenghalangId]) && $cPenghalangId !== $cPisahId) {
                            $genPenghalang = $gens[$cPenghalangId];
                            $durPenghalang = (int)($genPenghalang['durasi'] ?? 1);
                            $gPenghalangId = $genPenghalang['g_id'] ?? 'none';

                            // Pastikan penghalang persis berada di antara cMain dan cPisah (atau tepat setelah cMain)
                            if ((int)$genPenghalang['jam_mulai'] === $jamPenghalang && ($jamPenghalang + $durPenghalang) === $jPisah) {
                                // Posisi baru setelah tukar:
                                // cMain (mulai di jMain, durasi = durMain + durPisah)
                                // cPenghalang geser ke (jMain + durMain + durPisah)
                                $jamBaruMain = $jMain;
                                $durBaruMain = $durMain + $durPisah;
                                $jamBaruPenghalang = $jamBaruMain + $durBaruMain;

                                // Cek apakah guru cMain aman di slot baru (slot lama milik penghalang)
                                $guruMainAman = true;
                                if ($gMainId !== 'none') {
                                    for ($d = 0; $d < $durPisah; $d++) {
                                        $cekJ = $jamPenghalang + $d;
                                        if (isset($matrixGuru[$gMainId][$hari][$cekJ]) && $matrixGuru[$gMainId][$hari][$cekJ] !== $kId) {
                                            $guruMainAman = false;
                                            break;
                                        }
                                    }
                                }

                                // Cek apakah guru cPenghalang aman di slot baru (slot lama milik cPisah)
                                $guruPenghalangAman = true;
                                if ($gPenghalangId !== 'none') {
                                    for ($d = 0; $d < $durPenghalang; $d++) {
                                        $cekJ = $jamBaruPenghalang + $d;
                                        if (isset($matrixGuru[$gPenghalangId][$hari][$cekJ]) && $matrixGuru[$gPenghalangId][$hari][$cekJ] !== $kId) {
                                            $guruPenghalangAman = false;
                                            break;
                                        }
                                    }
                                }

                                if ($guruMainAman && $guruPenghalangAman) {
                                    // Bersihkan matriks lama ketiga blok
                                    for ($d = 0; $d < $durMain; $d++) {
                                        unset($matrixKelas[$kId][$hari][$jMain + $d]);
                                        if ($gMainId !== 'none') unset($matrixGuru[$gMainId][$hari][$jMain + $d]);
                                    }
                                    for ($d = 0; $d < $durPenghalang; $d++) {
                                        unset($matrixKelas[$kId][$hari][$jamPenghalang + $d]);
                                        if ($gPenghalangId !== 'none') unset($matrixGuru[$gPenghalangId][$hari][$jamPenghalang + $d]);
                                    }
                                    for ($d = 0; $d < $durPisah; $d++) {
                                        unset($matrixKelas[$kId][$hari][$jPisah + $d]);
                                        if ($gMainId !== 'none') unset($matrixGuru[$gMainId][$hari][$jPisah + $d]);
                                    }

                                    // Isi matriks baru: cMain utuh di depan, cPenghalang digeser setelahnya
                                    for ($d = 0; $d < $durBaruMain; $d++) {
                                        $matrixKelas[$kId][$hari][$jamBaruMain + $d] = $cMainId;
                                        if ($gMainId !== 'none') $matrixGuru[$gMainId][$hari][$jamBaruMain + $d] = $kId;
                                    }
                                    for ($d = 0; $d < $durPenghalang; $d++) {
                                        $matrixKelas[$kId][$hari][$jamBaruPenghalang + $d] = $cPenghalangId;
                                        if ($gPenghalangId !== 'none') $matrixGuru[$gPenghalangId][$hari][$jamBaruPenghalang + $d] = $kId;
                                    }

                                    $gens[$cMainId]['durasi'] = $durBaruMain;
                                    $gens[$cPenghalangId]['jam_mulai'] = $jamBaruPenghalang;
                                    unset($gens[$cPisahId]);
                                }
                            }
                        }
                    }
                }
            }

            // 2. GABUNGKAN YANG TERPECAH LINTAS HARI JIKA MELEBIHI TARGET BLOK IDEAL
            $mapelGroup = [];
            foreach ($gens as $cId => $gen) {
                $mId = $gen['mapel_id'] ?? null;
                $mKey = !empty($mId) ? 'm_' . $mId : 'gm_' . ($gen['t_list_guru_mapel_id'] ?? $cId);
                if (!($gen['is_penjaskes'] ?? false)) {
                    $mapelGroup[$mKey][$cId] = $gen;
                }
            }

            foreach ($mapelGroup as $mKey => $chunks) {
                $firstGen = reset($chunks);
                $mId = $firstGen['mapel_id'] ?? null;
                $maxBebanDb = $mId ? ($this->dbBebanMap[$kId][$mId] ?? 0) : ($this->targetBebanJam[$firstGen['t_list_guru_mapel_id'] ?? 0] ?? 0);
                if ($maxBebanDb <= 0) continue;

                $targetJumlahBlok = ($maxBebanDb <= 3) ? 1 : 2;
                if (count($chunks) <= $targetJumlahBlok) continue;

                uasort($chunks, fn($a, $b) => ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1));
                $cIds = array_keys($chunks);
                $cMainId = $cIds[0];

                for ($i = 1; $i < count($cIds); $i++) {
                    if (count($chunks) <= $targetJumlahBlok) break;

                    $cPisahId = $cIds[$i];
                    if (!isset($gens[$cMainId]) || !isset($gens[$cPisahId])) continue;

                    $genMain = $gens[$cMainId];
                    $genPisah = $gens[$cPisahId];

                    $hMain = $genMain['hari'];
                    $jMain = (int)$genMain['jam_mulai'];
                    $durMain = (int)($genMain['durasi'] ?? 1);
                    $durPisah = (int)($genPisah['durasi'] ?? 1);
                    $gId = $genMain['g_id'] ?? 'none';
                    $maxH = $this->getMaxJam($hMain);

                    $slotSetelah = $jMain + $durMain;
                    if (($slotSetelah + $durPisah - 1) <= $maxH) {
                        $bisaSetelah = true;
                        for ($d = 0; $d < $durPisah; $d++) {
                            $cekJ = $slotSetelah + $d;
                            if (isset($matrixKelas[$kId][$hMain][$cekJ]) ||
                                ($gId !== 'none' && isset($matrixGuru[$gId][$hMain][$cekJ]) && $matrixGuru[$gId][$hMain][$cekJ] !== $kId)) {
                                $bisaSetelah = false;
                                break;
                            }
                        }
                        if ($bisaSetelah) {
                            for ($d = 0; $d < $durPisah; $d++) {
                                unset($matrixKelas[$kId][$genPisah['hari']][$genPisah['jam_mulai'] + $d]);
                                if ($gId !== 'none') unset($matrixGuru[$gId][$genPisah['hari']][$genPisah['jam_mulai'] + $d]);
                            }
                            for ($d = 0; $d < $durPisah; $d++) {
                                $matrixKelas[$kId][$hMain][$slotSetelah + $d] = $cMainId;
                                if ($gId !== 'none') $matrixGuru[$gId][$hMain][$slotSetelah + $d] = $kId;
                            }
                            $gens[$cMainId]['durasi'] = $durMain + $durPisah;
                            unset($gens[$cPisahId], $chunks[$cPisahId]);
                        }
                    }
                }
            }
        }
        unset($gens);

        return $this->restoreBebanJamDatabase($kromosom);
    }

    private function seleksi($fitnessPopulasi)
    {
        $ukuranTurnamen = 3;
        $kandidatTerbaik = null;
        for ($i = 0; $i < $ukuranTurnamen; $i++) {
            $kandidatAcak = $fitnessPopulasi[array_rand($fitnessPopulasi)];
            if ($kandidatTerbaik === null || $kandidatAcak['fitness'] > $kandidatTerbaik['fitness']) {
                $kandidatTerbaik = $kandidatAcak;
            }
        }
        return $kandidatTerbaik['kromosom'];
    }

private function crossover($parent1, $parent2)
    {
        if ((mt_rand() / mt_getrandmax()) > $this->crossoverRate) {
            return $parent1;
        }

        $child = $parent1;
        $kelasKeysParent2 = array_keys($parent2);

        if (!empty($kelasKeysParent2)) {
            $maxTukar = max(2, (int)(count($kelasKeysParent2) * 0.25));
            $jumlahTukar = mt_rand(1, $maxTukar);

            $keysTukar = array_rand($kelasKeysParent2, $jumlahTukar);
            if (!is_array($keysTukar)) {
                $keysTukar = [$keysTukar];
            }

            foreach ($keysTukar as $keyIndex) {
                $randomKelasId = $kelasKeysParent2[$keyIndex];
                if (isset($parent2[$randomKelasId])) {
                    $child[$randomKelasId] = $parent2[$randomKelasId];
                }
            }
        }

        // Langsung return $child (repairKromosom akan dijalankan setelah mutasi)
        return $child;
    }
private function mutasi($kromosom)
{
    $globalMatrixGuru = [];
    $globalMatrixKelas = [];
    $bentrokList = [];

    foreach ($kromosom as $kId => $gens) {
        foreach ($gens as $cId => $gen) {
            $h = $gen['hari'] ?? null;
            $jm = $gen['jam_mulai'] ?? null;
            $dur = $gen['durasi'] ?? 1;
            $gId = $gen['g_id'] ?? 'none';
            $isPenjaskes = $gen['is_penjaskes'] ?? false;
            $prioritasHari = $gen['prioritas_hari'] ?? null;

            if (!$h || !$jm) continue;

            // Tandai juga sebagai perlu dimutasi jika hari melenceng dari prioritas_hari
            if (!empty($prioritasHari) && $h !== $prioritasHari) {
                $bentrokList[] = ['kelas_id' => $kId, 'chunk_id' => $cId];
            }

            for ($d = 0; $d < $dur; $d++) {
                $jam = $jm + $d;

                if (isset($globalMatrixKelas[$kId][$h][$jam])) {
                    $bentrokList[] = ['kelas_id' => $kId, 'chunk_id' => $cId];
                }
                $globalMatrixKelas[$kId][$h][$jam] = true;

                if (!$isPenjaskes && $gId !== 'none') {
                    if (isset($globalMatrixGuru[$gId][$h][$jam])) {
                        $bentrokList[] = ['kelas_id' => $kId, 'chunk_id' => $cId];
                    }
                    $globalMatrixGuru[$gId][$h][$jam] = true;
                }
            }
        }
    }

    $effectiveMutationRate = !empty($bentrokList) ? max($this->mutationRate, 0.5) : $this->mutationRate;

    if ((mt_rand() / mt_getrandmax()) > $effectiveMutationRate) {
        return $kromosom;
    }

    foreach ($kromosom as $kId => &$gens) {
        foreach ($gens as $cId => &$gen) {
            $isBentrok = false;
            foreach ($bentrokList as $b) {
                if ($b['kelas_id'] == $kId && $b['chunk_id'] == $cId) {
                    $isBentrok = true;
                    break;
                }
            }

            $prioritasHari = $gen['prioritas_hari'] ?? null;
            $isPrioritasPagi = !empty($prioritasHari);

            // Jika tidak bentrok dan sudah berada di hari prioritasnya, jangan diacak oleh mutasi random
            if (!$isBentrok && ($isPrioritasPagi || (mt_rand() / mt_getrandmax()) > 0.05)) {
                continue;
            }

            $dur = $gen['durasi'] ?? 1;
            $guruId = $gen['g_id'] ?? 'none';
            $isPenjaskes = $gen['is_penjaskes'] ?? false;
            $hariLama = $gen['hari'] ?? null;
            $jamLama = $gen['jam_mulai'] ?? null;

            if ($hariLama && $jamLama) {
                for ($d = 0; $d < $dur; $d++) {
                    $jCek = $jamLama + $d;
                    unset($globalMatrixKelas[$kId][$hariLama][$jCek]);
                    if (!$isPenjaskes && $guruId !== 'none') {
                        unset($globalMatrixGuru[$guruId][$hariLama][$jCek]);
                    }
                }
            }

            // Dahulukan prioritas_hari jika ada
            if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
                $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                shuffle($hariLain);
                $hariList = array_merge([$prioritasHari], $hariLain);
            } else {
                $hariList = $this->hari;
                shuffle($hariList);
            }

            $slotFound = false;
            foreach ($hariList as $hCoba) {
                $maxH = $this->getMaxJamInternal($hCoba);
                $batasMulai = $isPenjaskes ? min(3, $maxH - $dur + 1) : ($maxH - $dur + 1);

                for ($jCoba = 1; $jCoba <= $batasMulai; $jCoba++) {
                    $steril = true;

                    for ($d = 0; $d < $dur; $d++) {
                        $jamCek = $jCoba + $d;

                        if (
                            !empty($globalMatrixKelas[$kId][$hCoba][$jamCek]) ||
                            (!$isPenjaskes && $guruId !== 'none' && !empty($globalMatrixGuru[$guruId][$hCoba][$jamCek]))
                        ) {
                            $steril = false;
                            break;
                        }
                    }

                    if ($steril) {
                        $gen['hari'] = $hCoba;
                        $gen['jam_mulai'] = $jCoba;
                        $slotFound = true;
                        break 2;
                    }
                }
            }

            if (!$slotFound) {
                if ($isPrioritasPagi && in_array($prioritasHari, $this->hari)) {
                    $hAcak = $prioritasHari;
                    $jAcak = 1; // Kunci di jam pagi (jam ke-1)
                } else {
                    $hAcak = $this->hari[array_rand($this->hari)];
                    $maxH = $this->getMaxJamInternal($hAcak);
                    $jAcak = mt_rand(1, max(1, $maxH - $dur + 1));
                }

                $gen['hari'] = $hAcak;
                $gen['jam_mulai'] = $jAcak;
            }

            for ($d = 0; $d < $dur; $d++) {
                $jCek = $gen['jam_mulai'] + $d;
                $globalMatrixKelas[$kId][$gen['hari']][$jCek] = true;
                if (!$isPenjaskes && $guruId !== 'none') {
                    $globalMatrixGuru[$guruId][$gen['hari']][$jCek] = true;
                }
            }
        }
    }
    unset($gen, $gens);

    // Padatkan jadwal harian setelah mutasi (pastikan uasort di padatkanJadwalHarian mengutamakan prioritas_pagi)
    $kromosom = $this->padatkanJadwalHarian($kromosom);

    return $this->fixInternalClassOverlaps($kromosom);
}
private function smartMergeMapelKepecah($kromosom)
    {
        // 1. Bangun matriks slot kelas & guru saat ini untuk validasi aman
        $matrixKelas = [];
        $matrixGuru = [];
        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int)($gen['jam_mulai'] ?? 1);
                $dur = (int)($gen['durasi'] ?? 1);
                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if (!$h) continue;
                for ($d = 0; $d < $dur; $d++) {
                    $matrixKelas[$kId][$h][$jm + $d] = $cId;
                    if (!$isPenjaskes && $gId !== 'none') {
                        $matrixGuru[$gId][$h][$jm + $d] = $kId;
                    }
                }
            }
        }

        foreach ($kromosom as $kId => &$gens) {
            $mapelAllChunks = [];
            foreach ($gens as $cId => $gen) {
                $mId = $gen['mapel_id'] ?? null;
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if ($isPenjaskes) {
                    $gens[$cId]['jam_mulai'] = 1;
                    continue;
                }

                if ($mId) {
                    $mapelAllChunks[$mId][$cId] = $gen;
                }
            }

            foreach ($mapelAllChunks as $mId => $chunks) {
                $maxBebanDb = $this->dbBebanMap[$kId][$mId] ?? 0;
                if ($maxBebanDb <= 0) continue;

                // Urutkan dari blok berdurasi terbesar & jam paling awal sebagai blok jangkar (utama)
                uasort($chunks, function ($a, $b) {
                    $durCompare = ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1);
                    if ($durCompare !== 0) return $durCompare;
                    return ($a['jam_mulai'] ?? 1) <=> ($b['jam_mulai'] ?? 1);
                });

                $cIds = array_keys($chunks);

                // =========================================================================
                // ATURAN 1: Beban <= 3 JP wajib ditarik menjadi 1 sesi utuh
                // =========================================================================
                if ($maxBebanDb <= 3) {
                    if (count($cIds) <= 1) {
                        $gens[$cIds[0]]['durasi'] = $maxBebanDb;
                        continue;
                    }

                    $baseId = $cIds[0];
                    $gId = $gens[$baseId]['g_id'] ?? 'none';

                    for ($i = 1; $i < count($cIds); $i++) {
                        $subId = $cIds[$i];
                        if (!isset($gens[$baseId]) || !isset($gens[$subId])) continue;

                        $durBase = (int)($gens[$baseId]['durasi'] ?? 1);
                        $durSub  = (int)($gens[$subId]['durasi'] ?? 1);
                        $hBase   = $gens[$baseId]['hari'];
                        $jmBase  = (int)$gens[$baseId]['jam_mulai'];
                        $maxH    = $this->getMaxJam($hBase);

                        $targetDurasi = min($durBase + $durSub, $maxBebanDb);
                        $tambahanDurasi = $targetDurasi - $durBase;

                        if ($tambahanDurasi <= 0) {
                            // Bebaskan slot subId karena durasi sudah cukup
                            for ($d = 0; $d < $durSub; $d++) {
                                unset($matrixKelas[$kId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                                if ($gId !== 'none') unset($matrixGuru[$gId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                            }
                            unset($gens[$subId]);
                            continue;
                        }

                        // Cek apakah bisa ditarik menempel tepat setelah baseId (baik dari hari sama maupun beda hari)
                        $slotSetelah = $jmBase + $durBase;
                        $bisaTarik = false;

                        if (($slotSetelah + $tambahanDurasi - 1) <= $maxH) {
                            $bisaTarik = true;
                            for ($d = 0; $d < $tambahanDurasi; $d++) {
                                $cekJ = $slotSetelah + $d;
                                $penghuniKelas = $matrixKelas[$kId][$hBase][$cekJ] ?? null;
                                // Boleh ditempati jika kosong atau jika ditempati oleh subId itu sendiri (kasus hari sama)
                                if ($penghuniKelas !== null && $penghuniKelas !== $subId) {
                                    $bisaTarik = false;
                                    break;
                                }
                                if ($gId !== 'none' && isset($matrixGuru[$gId][$hBase][$cekJ]) && $matrixGuru[$gId][$hBase][$cekJ] !== $kId) {
                                    $bisaTarik = false;
                                    break;
                                }
                            }
                        }

                        if ($bisaTarik) {
                            // Bebaskan slot lama milik subId
                            for ($d = 0; $d < $durSub; $d++) {
                                unset($matrixKelas[$kId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                                if ($gId !== 'none') unset($matrixGuru[$gId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                            }
                            // Isi slot baru yang menyatu dengan baseId
                            for ($d = 0; $d < $tambahanDurasi; $d++) {
                                $cekJ = $slotSetelah + $d;
                                $matrixKelas[$kId][$hBase][$cekJ] = $baseId;
                                if ($gId !== 'none') $matrixGuru[$gId][$hBase][$cekJ] = $kId;
                            }

                            $gens[$baseId]['durasi'] = $targetDurasi;
                            unset($gens[$subId]);
                        }
                    }
                }
                // =========================================================================
                // ATURAN 2: Beban > 3 JP wajib dibagi menjadi tepat 2 sesi (ideal1 & ideal2)
                // =========================================================================
                else {
                    $ideal1 = (int) ceil($maxBebanDb / 2);
                    $ideal2 = (int) floor($maxBebanDb / 2);
                    $gId = $gens[$cIds[0]]['g_id'] ?? 'none';

                    // Langkah A: Tarik dulu pecahan yang berada di HARI YANG SAMA agar menyatu
                    $groupedByDay = [];
                    foreach ($cIds as $cId) {
                        if (isset($gens[$cId])) {
                            $groupedByDay[$gens[$cId]['hari']][$cId] = $gens[$cId];
                        }
                    }

                    foreach ($groupedByDay as $hari => $dayChunks) {
                        if (count($dayChunks) <= 1) continue;

                        $dayCIds = array_keys($dayChunks);
                        $baseDayId = $dayCIds[0];

                        for ($i = 1; $i < count($dayCIds); $i++) {
                            $subDayId = $dayCIds[$i];
                            if (!isset($gens[$baseDayId]) || !isset($gens[$subDayId])) continue;

                            $durBase = (int)$gens[$baseDayId]['durasi'];
                            $durSub  = (int)$gens[$subDayId]['durasi'];
                            $jmBase  = (int)$gens[$baseDayId]['jam_mulai'];
                            $maxH    = $this->getMaxJam($hari);
                            $slotSetelah = $jmBase + $durBase;

                            if (($slotSetelah + $durSub - 1) <= $maxH) {
                                $bisaGabungHari = true;
                                for ($d = 0; $d < $durSub; $d++) {
                                    $cekJ = $slotSetelah + $d;
                                    $penghuni = $matrixKelas[$kId][$hari][$cekJ] ?? null;
                                    if ($penghuni !== null && $penghuni !== $subDayId) {
                                        $bisaGabungHari = false;
                                        break;
                                    }
                                    if ($gId !== 'none' && isset($matrixGuru[$gId][$hari][$cekJ]) && $matrixGuru[$gId][$hari][$cekJ] !== $kId) {
                                        $bisaGabungHari = false;
                                        break;
                                    }
                                }

                                if ($bisaGabungHari) {
                                    for ($d = 0; $d < $durSub; $d++) {
                                        unset($matrixKelas[$kId][$hari][$gens[$subDayId]['jam_mulai'] + $d]);
                                    }
                                    for ($d = 0; $d < $durSub; $d++) {
                                        $matrixKelas[$kId][$hari][$slotSetelah + $d] = $baseDayId;
                                        if ($gId !== 'none') $matrixGuru[$gId][$hari][$slotSetelah + $d] = $kId;
                                    }
                                    $gens[$baseDayId]['durasi'] = $durBase + $durSub;
                                    unset($gens[$subDayId]);
                                }
                            }
                        }
                    }

                    // Langkah B: Ambil sisa blok dan tarik lintas hari jika masih > 2 blok
                    $sisaChunks = [];
                    foreach ($gens as $cCheckId => $gCheck) {
                        if (($gCheck['mapel_id'] ?? null) == $mId) {
                            $sisaChunks[$cCheckId] = $gCheck;
                        }
                    }
                    uasort($sisaChunks, fn($a, $b) => ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1));
                    $sisaCIds = array_keys($sisaChunks);

                    while (count($sisaCIds) > 2) {
                        $cTarget = $sisaCIds[1]; // Blok kedua (yang akan menerima tambahan)
                        $cSumber = array_pop($sisaCIds); // Blok pecahan terkecil (yang akan ditarik)

                        if (!isset($gens[$cTarget]) || !isset($gens[$cSumber])) continue;

                        $hTarget   = $gens[$cTarget]['hari'];
                        $jmTarget  = (int)$gens[$cTarget]['jam_mulai'];
                        $durTarget = (int)$gens[$cTarget]['durasi'];
                        $durSumber = (int)$gens[$cSumber]['durasi'];
                        $maxH      = $this->getMaxJam($hTarget);
                        $slotSetelah = $jmTarget + $durTarget;

                        if (($slotSetelah + $durSumber - 1) <= $maxH) {
                            $bisaTarikLintasHari = true;
                            for ($d = 0; $d < $durSumber; $d++) {
                                $cekJ = $slotSetelah + $d;
                                if (
                                    isset($matrixKelas[$kId][$hTarget][$cekJ]) ||
                                    ($gId !== 'none' && isset($matrixGuru[$gId][$hTarget][$cekJ]))
                                ) {
                                    $bisaTarikLintasHari = false;
                                    break;
                                }
                            }

                            if ($bisaTarikLintasHari) {
                                for ($d = 0; $d < $durSumber; $d++) {
                                    unset($matrixKelas[$kId][$gens[$cSumber]['hari']][$gens[$cSumber]['jam_mulai'] + $d]);
                                    if ($gId !== 'none') unset($matrixGuru[$gId][$gens[$cSumber]['hari']][$gens[$cSumber]['jam_mulai'] + $d]);
                                }
                                for ($d = 0; $d < $durSumber; $d++) {
                                    $cekJ = $slotSetelah + $d;
                                    $matrixKelas[$kId][$hTarget][$cekJ] = $cTarget;
                                    if ($gId !== 'none') $matrixGuru[$gId][$hTarget][$cekJ] = $kId;
                                }
                                $gens[$cTarget]['durasi'] += $durSumber;
                                unset($gens[$cSumber]);
                            }
                        }
                    }

                    // Refresh daftar akhir untuk penyesuaian proporsi ideal1 & ideal2
                    $sisaChunks = [];
                    foreach ($gens as $cCheckId => $gCheck) {
                        if (($gCheck['mapel_id'] ?? null) == $mId) {
                            $sisaChunks[$cCheckId] = $gCheck;
                        }
                    }
                    $sisaCIds = array_keys($sisaChunks);

                    if (count($sisaCIds) == 2) {
                        $c1 = $sisaCIds[0];
                        $c2 = $sisaCIds[1];
                        // Hanya sesuaikan jika slot setelah masing-masing blok memang muat dan steril
                        if ($gens[$c1]['durasi'] !== $ideal1 || $gens[$c2]['durasi'] !== $ideal2) {
                            $gens[$c1]['durasi'] = $ideal1;
                            $gens[$c2]['durasi'] = $ideal2;
                        }
                    } elseif (count($sisaCIds) == 1) {
                        $c1 = $sisaCIds[0];
                        $h1 = $gens[$c1]['hari'];
                        $jm1 = (int)$gens[$c1]['jam_mulai'];
                        $durLama1 = (int)$gens[$c1]['durasi'];

                        // Bebaskan kelebihan jam pada c1 jika tadinya menyatu semua
                        for ($d = $ideal1; $d < $durLama1; $d++) {
                            unset($matrixKelas[$kId][$h1][$jm1 + $d]);
                            if ($gId !== 'none') unset($matrixGuru[$gId][$h1][$jm1 + $d]);
                        }
                        $gens[$c1]['durasi'] = $ideal1;

                        // Cari hari lain yang benar-benar steril untuk menempatkan sesi kedua (ideal2)
                        $hariLain = array_values(array_diff($this->hari, [$h1]));
                        shuffle($hariLain);
                        $hariDitemukan = null;
                        $jamDitemukan = null;

                        foreach ($hariLain as $hCoba) {
                            $maxHCoba = $this->getMaxJam($hCoba);
                            for ($jCoba = 1; $jCoba <= ($maxHCoba - $ideal2 + 1); $jCoba++) {
                                $steril = true;
                                for ($d = 0; $d < $ideal2; $d++) {
                                    if (
                                        isset($matrixKelas[$kId][$hCoba][$jCoba + $d]) ||
                                        ($gId !== 'none' && isset($matrixGuru[$gId][$hCoba][$jCoba + $d]))
                                    ) {
                                        $steril = false;
                                        break;
                                    }
                                }
                                if ($steril) {
                                    $hariDitemukan = $hCoba;
                                    $jamDitemukan = $jCoba;
                                    break 2;
                                }
                            }
                        }

                        if ($hariDitemukan && $jamDitemukan) {
                            $newCId = $c1 . '_split2';
                            $genBaru = $gens[$c1];
                            $genBaru['blok_id'] = $newCId;
                            $genBaru['durasi'] = $ideal2;
                            $genBaru['hari'] = $hariDitemukan;
                            $genBaru['jam_mulai'] = $jamDitemukan;
                            $gens[$newCId] = $genBaru;

                            for ($d = 0; $d < $ideal2; $d++) {
                                $matrixKelas[$kId][$hariDitemukan][$jamDitemukan + $d] = $newCId;
                                if ($gId !== 'none') $matrixGuru[$gId][$hariDitemukan][$jamDitemukan + $d] = $kId;
                            }
                        }
                    }
                }
            }
        }
        unset($gens);

        return $this->padatkanJadwalHarian($kromosom);
    }
    private function padatkanJadwalHarian($kromosom)
{
    foreach ($kromosom as $kId => &$gens) {
        $byHari = [];

        // Kelompokkan gen berdasarkan hari
        foreach ($gens as $cId => $gen) {
            $h = $gen['hari'] ?? 'Senin';
            $byHari[$h][$cId] = $gen;
        }

        foreach ($byHari as $hari => $chunks) {
            // Urutkan prioritas: Penjaskes di awal, lalu berdasarkan jam mulai
         uasort($chunks, function($a, $b) {
    $aPagi = !empty($a['prioritas_pagi']) && (($a['hari'] ?? '') === ($a['prioritas_hari'] ?? ''));
    $bPagi = !empty($b['prioritas_pagi']) && (($b['hari'] ?? '') === ($b['prioritas_hari'] ?? ''));

    if ($aPagi && !$bPagi) return -1;
    if (!$aPagi && $bPagi) return 1;

    $aPenjas = $a['is_penjaskes'] ?? false;
    $bPenjas = $b['is_penjaskes'] ?? false;

    if ($aPenjas && !$bPenjas) return -1;
    if (!$aPenjas && $bPenjas) return 1;

    return ($a['jam_mulai'] ?? 1) <=> ($b['jam_mulai'] ?? 1);
});

            $jamMulaiSekarang = 1;
            $maxJamHari = $this->getMaxJam($hari);

            foreach ($chunks as $cId => $gen) {
                $durasi = (int) ($gen['durasi'] ?? 1);
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if (isset($gens[$cId])) {
                    if ($isPenjaskes) {
                        // Penjaskes dikunci di jam pertama jika memungkinkan
                        $gens[$cId]['jam_mulai'] = 1;
                        $jamMulaiSekarang = max($jamMulaiSekarang, 1 + $durasi);
                    } else {
                        // Pastikan blok jam tidak melebihi batas maksimal hari
                        if (($jamMulaiSekarang + $durasi - 1) > $maxJamHari) {
                            // Jika tidak muat di sisa jam, geser ke awal atau sesuaikan secara aman
                            // Opsional: Anda bisa menyesuaikan penanganan jika blok tidak muat sama sekali
                            $jamMulaiSekarang = max(1, $maxJamHari - $durasi + 1);
                        }

                        $gens[$cId]['jam_mulai'] = $jamMulaiSekarang;
                        $jamMulaiSekarang += $durasi;
                    }

                    // Set juga jam selesai jika struktur data Anda memerlukannya
                    if (isset($gens[$cId]['jam_selesai'])) {
                        $gens[$cId]['jam_selesai'] = $gens[$cId]['jam_mulai'] + $durasi - 1;
                    }
                }
            }
        }
    }
    unset($gens); // Hapus referensi untuk menghindari bug di perulangan berikutnya

    return $kromosom;
}

// Tambahkan parameter $isLogging = false di sini
  private function agresifSisirSemua($kromosom, $isLogging = false)
    {
        $matrixGuru = [];
        $matrixKelasSlot = [];

        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int)($gen['jam_mulai'] ?? 1);
                $dur = (int)($gen['durasi'] ?? 1);
                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if (!$h) continue;
                for ($d = 0; $d < $dur; $d++) {
                    $matrixKelasSlot[$kId][$h][$jm + $d] = $cId;
                    if (!$isPenjaskes && $gId !== 'none') {
                        $matrixGuru[$gId][$h][$jm + $d][$kId][] = $cId;
                    }
                }
            }
        }

        foreach ($matrixGuru as $gId => $hariData) {
            foreach ($hariData as $hari => $jamData) {
                foreach ($jamData as $jam => $kelasData) {
                    $allAssignments = [];
                    foreach ($kelasData as $kAssigned => $chunkList) {
                        foreach ($chunkList as $cAssigned) {
                            $allAssignments[] = ['kelas_id' => $kAssigned, 'chunk_id' => $cAssigned];
                        }
                    }

                    if (count($allAssignments) > 1) {
                        $pindahTarget = $allAssignments[1];
                        $kTarget = $pindahTarget['kelas_id'];
                        $cTarget = $pindahTarget['chunk_id'];

                        if (!isset($kromosom[$kTarget][$cTarget])) continue;
                        $genPindah = $kromosom[$kTarget][$cTarget];
                        $durPindah = (int)($genPindah['durasi'] ?? 1);

                        $pindahSukses = false;
                        foreach ($this->hari as $hCoba) {
                            $maxH = $this->getMaxJam($hCoba);
                            $batasMulai = $maxH - $durPindah + 1;

                            for ($jCoba = 1; $jCoba <= $batasMulai; $jCoba++) {
                                // === OPTIMASI: Pengecekan O(1) via $matrixKelasSlot ===
                                $kelasSteril = true;
                                for ($d = 0; $d < $durPindah; $d++) {
                                    $cekJ = $jCoba + $d;
                                    if (isset($matrixKelasSlot[$kTarget][$hCoba][$cekJ]) && $matrixKelasSlot[$kTarget][$hCoba][$cekJ] !== $cTarget) {
                                        $kelasSteril = false;
                                        break;
                                    }
                                }

                                if (!$kelasSteril) continue;

                                $guruSteril = true;
                                for ($d = 0; $d < $durPindah; $d++) {
                                    $cekJ = $jCoba + $d;
                                    if (isset($matrixGuru[$gId][$hCoba][$cekJ])) {
                                        $guruSteril = false;
                                        break;
                                    }
                                }

                                if ($kelasSteril && $guruSteril) {
                                    $hLama = $kromosom[$kTarget][$cTarget]['hari'];
                                    $jmLama = $kromosom[$kTarget][$cTarget]['jam_mulai'];

                                    for ($d = 0; $d < $durPindah; $d++) {
                                        unset($matrixGuru[$gId][$hLama][$jmLama + $d][$kTarget]);
                                        unset($matrixKelasSlot[$kTarget][$hLama][$jmLama + $d]);
                                    }

                                    $kromosom[$kTarget][$cTarget]['hari'] = $hCoba;
                                    $kromosom[$kTarget][$cTarget]['jam_mulai'] = $jCoba;

                                    for ($d = 0; $d < $durPindah; $d++) {
                                        $matrixGuru[$gId][$hCoba][$jCoba + $d][$kTarget][] = $cTarget;
                                        $matrixKelasSlot[$kTarget][$hCoba][$jCoba + $d] = $cTarget;
                                    }

                                    if ($isLogging && is_callable($this->onLog)) {
                                        $namaMapel = $kromosom[$kTarget][$cTarget]['nama_mapel'] ?? 'Mapel';
                                        $namaKelas = $kromosom[$kTarget][$cTarget]['nama_kelas'] ?? 'Kelas';
                                        $namaGuru  = $kromosom[$kTarget][$cTarget]['nama_guru'] ?? 'Guru';

                                        $this->catatLog('RELOKASI_MAPEL', "Sistem memindahkan $namaMapel ($namaGuru) di $namaKelas untuk menghindari bentrok.", [
                                            'aksi' => 'pindah_slot',
                                            'kelas' => $namaKelas,
                                            'mapel' => $namaMapel,
                                            'guru' => $namaGuru,
                                            'dari' => "$hLama Jam ke-$jmLama",
                                            'ke' => "$hCoba Jam ke-$jCoba"
                                        ]);
                                    }

                                    $pindahSukses = true;
                                    break 2;
                                }
                            }
                        }

                        if (!$pindahSukses) {
                            foreach ($kromosom[$kTarget] as $cSwap => $genSwap) {
                                if ($cSwap === $cTarget) continue;
                                if ($genSwap['is_penjaskes'] ?? false) continue;

                                $durSwap = (int)($genSwap['durasi'] ?? 1);
                                $hSwap = $genSwap['hari'];
                                $jmSwap = $genSwap['jam_mulai'];
                                $gSwapId = $genSwap['g_id'] ?? 'none';
                                $hTargetAsli = $genPindah['hari'];
                                $jmTargetAsli = $genPindah['jam_mulai'];

                                if ($durPindah !== $durSwap) continue;
                                if (($jmSwap + $durPindah - 1) > $this->getMaxJam($hSwap)) continue;
                                if (($jmTargetAsli + $durSwap - 1) > $this->getMaxJam($hTargetAsli)) continue;

                                $guruTargetAman = true;
                                for ($d = 0; $d < $durPindah; $d++) {
                                    $cekJ = $jmSwap + $d;
                                    if (isset($matrixGuru[$gId][$hSwap][$cekJ])) {
                                        foreach ($matrixGuru[$gId][$hSwap][$cekJ] as $kCheck => $chunkListCheck) {
                                            if ($kCheck !== $kTarget) {
                                                $guruTargetAman = false;
                                                break 2;
                                            }
                                        }
                                    }
                                }

                                $guruSwapAman = true;
                                if ($gSwapId !== 'none') {
                                    for ($d = 0; $d < $durSwap; $d++) {
                                        $cekJ = $jmTargetAsli + $d;
                                        if (isset($matrixGuru[$gSwapId][$hTargetAsli][$cekJ])) {
                                            foreach ($matrixGuru[$gSwapId][$hTargetAsli][$cekJ] as $kCheck => $chunkListCheck) {
                                                if ($kCheck !== $kTarget) {
                                                    $guruSwapAman = false;
                                                    break 2;
                                                }
                                            }
                                        }
                                    }
                                }

                                if ($guruTargetAman && $guruSwapAman) {
                                    if ($isLogging && is_callable($this->onLog)) {
                                        $mapel1 = $kromosom[$kTarget][$cTarget]['nama_mapel'] ?? 'Mapel 1';
                                        $mapel2 = $kromosom[$kTarget][$cSwap]['nama_mapel'] ?? 'Mapel 2';
                                        $namaKelas = $kromosom[$kTarget][$cTarget]['nama_kelas'] ?? 'Kelas';

                                        $this->catatLog('TUKAR_MAPEL', "Sistem menukar posisi $mapel1 dengan $mapel2 di $namaKelas.", [
                                            'aksi' => 'tukar_posisi',
                                            'kelas' => $namaKelas,
                                            'mapel_1' => $mapel1,
                                            'posisi_1' => "$hTargetAsli Jam ke-$jmTargetAsli",
                                            'mapel_2' => $mapel2,
                                            'posisi_2' => "$hSwap Jam ke-$jmSwap"
                                        ]);
                                    }

                                    // Update matriks slot kelas setelah swap
                                    for ($d = 0; $d < $durPindah; $d++) {
                                        $matrixKelasSlot[$kTarget][$hSwap][$jmSwap + $d] = $cTarget;
                                        $matrixKelasSlot[$kTarget][$hTargetAsli][$jmTargetAsli + $d] = $cSwap;
                                    }

                                    $kromosom[$kTarget][$cTarget]['hari'] = $hSwap;
                                    $kromosom[$kTarget][$cTarget]['jam_mulai'] = $jmSwap;

                                    $kromosom[$kTarget][$cSwap]['hari'] = $hTargetAsli;
                                    $kromosom[$kTarget][$cSwap]['jam_mulai'] = $jmTargetAsli;
                                    break;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $this->padatkanJadwalHarian($kromosom);
    }
    // FUNGSI UTAMA: Membongkar dan memindahkan mapel yang numpuk secara cepat
 private function fixInternalClassOverlaps($kromosom)
    {
        $newKromosom = [];

        foreach ($kromosom as $kId => $gens) {
            $matrixSlot = [];
            $assignedChunks = [];
            $conflictChunks = [];

            uasort($gens, function ($a, $b) {
                return ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1);
            });

            foreach ($gens as $cId => $gen) {
                $hari = $gen['hari'] ?? 'Senin';
                $jamMulai = (int)($gen['jam_mulai'] ?? 1);
                $durasi = (int)($gen['durasi'] ?? 1);
                $maxH = $this->getMaxJam($hari);

                $bisa = true;
                if ($jamMulai < 1 || ($jamMulai + $durasi - 1) > $maxH) {
                    $bisa = false;
                } else {
                    for ($d = 0; $d < $durasi; $d++) {
                        if (isset($matrixSlot[$hari][$jamMulai + $d])) {
                            $bisa = false;
                            break;
                        }
                    }
                }

                if ($bisa) {
                    for ($d = 0; $d < $durasi; $d++) {
                        $matrixSlot[$hari][$jamMulai + $d] = true;
                    }
                    $assignedChunks[$cId] = $gen;
                } else {
                    $conflictChunks[] = $gen;
                }
            }

            foreach ($conflictChunks as $gen) {
                $durasi = (int)($gen['durasi'] ?? 1);
                $placed = false;

                foreach ($this->hari as $hCoba) {
                    $maxH = $this->getMaxJam($hCoba);
                    $batasMulai = $maxH - $durasi + 1;

                    for ($jCoba = 1; $jCoba <= $batasMulai; $jCoba++) {
                        $steril = true;
                        for ($d = 0; $d < $durasi; $d++) {
                            if (isset($matrixSlot[$hCoba][$jCoba + $d])) {
                                $steril = false;
                                break;
                            }
                        }

                        if ($steril) {
                            for ($d = 0; $d < $durasi; $d++) {
                                $matrixSlot[$hCoba][$jCoba + $d] = true;
                            }
                            $gen['hari'] = $hCoba;
                            $gen['jam_mulai'] = $jCoba;
                            $assignedChunks[$gen['blok_id'] ?? ('chunk_' . uniqid())] = $gen;
                            $placed = true;
                            break 2;
                        }
                    }
                }

                // === OPTIMASI: Pertahankan durasi asli jika slot penuh, biarkan hitungFitness memberi penalti ===
                if (!$placed) {
                    $assignedChunks[$gen['blok_id'] ?? ('chunk_' . uniqid())] = $gen;
                }
            }

            $newKromosom[$kId] = $assignedChunks;
        }

        return $newKromosom;
    }
}
