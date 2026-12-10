<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class GeneticAlgorithmService
{
    private $populasi;
    private $maxGenerasi;
    private $crossoverRate;
    private $mutationRate;
    private $maxExecutionSeconds = 570; // Batas aman 9.5 menit (570 detik)

    public $onGenerationComplete = null;
    public $onNewBest = null;
    public $onLog = null;

    private $guruMapels;
    private $kelas;
    private $hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'];
    private $hariMap = [];

    private $slotWaktuPerHari = [];
    private $maxJamPerHari = [];

    private $prioritasPagiGuruId;
    private $prioritasPagi;

    private $targetBebanJam = [];
    private $maxJamMap = [
        'Senin' => 11, 'Selasa' => 11, 'Rabu' => 11, 'Kamis' => 12, 'Jumat' => 12,
    ];

    private $targetBlokIdealCache = [];
    private $prioritasPagiMap = [];
    private $evolutionLogs = [];

    private $guruMapelsArray = [];
    private $kelasArray = [];
    private $dbBebanMap = [];
    private $preparedKelasData = [];
    private $baseMatrixKelas = [];
    private $baseMatrixMapel = [];

    public function __construct($params, $guruMapels, $kelas, $prioritasPagi = [])
    {
        $this->populasi = $params['populasi'] ?? 36;
        $this->maxGenerasi = $params['max_generasi'] ?? 500;
        $this->crossoverRate = 0.85;
        $this->mutationRate = 0.20;
        $this->hariMap = array_flip($this->hari);

        $this->prioritasPagiGuruId = $params['prioritas_pagi_guru_id'] ?? [];

        foreach ($this->hari as $h) {
            $this->maxJamPerHari[$h] = $this->maxJamMap[$h];
            for ($i = 1; $i <= $this->maxJamPerHari[$h]; $i++) {
                $this->slotWaktuPerHari[$h][$i] = [
                    'mulai'   => '07:00:00',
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
                            'mulai'   => $mulai,
                            'selesai' => $selesai
                        ];
                    }
                }
            }
        }

        $this->guruMapels = $guruMapels;
        $this->kelas = $kelas;

        $this->guruMapelsArray = $guruMapels instanceof \Illuminate\Support\Collection
            ? $guruMapels->all()
            : (array) $guruMapels;

        $this->kelasArray = $kelas instanceof \Illuminate\Support\Collection
            ? $kelas->all()
            : (array) $kelas;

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

        $this->precomputeMasterData();
    }

    private function precomputeMasterData()
    {
        $totalBebanGuru = [];
        $guruMapelPerKelas = [];

        foreach ($this->guruMapelsArray as $gm) {
            $this->targetBebanJam[$gm->id] = (int) $gm->beban_jam;
            if (!empty($gm->kelas_id) && !empty($gm->mapel_id)) {
                $this->dbBebanMap[$gm->kelas_id][$gm->mapel_id] = (int) $gm->beban_jam;
            }

            $guruMapelPerKelas[$gm->kelas_id][] = $gm;
            $gId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : (!empty($gm->nip) ? 'n_' . $gm->nip : 'none');
            if ($gId !== 'none') {
                $totalBebanGuru[$gId] = ($totalBebanGuru[$gId] ?? 0) + (int) $gm->beban_jam;
            }
        }

        $kelasPrioritas = $this->kelasArray;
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

        foreach ($kelasPrioritas as $kls) {
            $kelasId = is_object($kls) ? ($kls->id ?? $kls->kelas_id ?? null) : $kls;
            if (!$kelasId) continue;

            $namaKelas = is_object($kls) ? ($kls->nama_kelas ?? $kls->nama ?? null) : null;
            $mapelKelas = $guruMapelPerKelas[$kelasId] ?? [];

            $chunksTemplate = [];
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

                $chunksDurasi = $isPenjaskes
                    ? [$bebanSeharusnya]
                    : ($bebanSeharusnya <= 3 ? [$bebanSeharusnya] : [(int) ceil($bebanSeharusnya / 2), (int) floor($bebanSeharusnya / 2)]);

                foreach ($chunksDurasi as $idxChunk => $dur) {
                    $chunksTemplate[] = [
                        'gm'             => $gm,
                        'durasi'         => $dur,
                        'is_penjaskes'   => $isPenjaskes,
                        'nama_mapel'     => $namaMapel,
                        'prioritas_hari' => ($idxChunk === 0) ? $prioritasHari : null,
                    ];
                }
            }

            usort($chunksTemplate, function ($a, $b) use ($totalBebanGuru) {
                $pagiA = !empty($a['prioritas_hari']) ? 1 : 0;
                $pagiB = !empty($b['prioritas_hari']) ? 1 : 0;

                if ($pagiA !== $pagiB) return $pagiB <=> $pagiA;
                if ($a['is_penjaskes'] !== $b['is_penjaskes']) return $a['is_penjaskes'] ? -1 : 1;
                if ($a['durasi'] !== $b['durasi']) return $b['durasi'] <=> $a['durasi'];

                $gA = !empty($a['gm']->guru_id) ? 'g_' . $a['gm']->guru_id : 'none';
                $gB = !empty($b['gm']->guru_id) ? 'g_' . $b['gm']->guru_id : 'none';
                return ($totalBebanGuru[$gB] ?? 0) <=> ($totalBebanGuru[$gA] ?? 0);
            });

            $this->preparedKelasData[] = [
                'kelas_id'   => $kelasId,
                'nama_kelas' => $namaKelas,
                'chunks'     => $chunksTemplate,
            ];

            foreach ($this->hari as $h) {
                $maxH = $this->getMaxJamInternal($h);
                $this->baseMatrixKelas[$kelasId][$h] = array_fill(1, $maxH, false);
                $this->baseMatrixMapel[$kelasId][$h] = [];
            }

            $this->targetBlokIdealCache[$kelasId] = $this->hitungJumlahBlokIdeal($kelasId, $this->guruMapelsArray);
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

        if (count($this->evolutionLogs) >= 200) {
            array_shift($this->evolutionLogs);
        }
        $this->evolutionLogs[] = $logData;

        if (is_callable($this->onLog)) {
            ($this->onLog)($logData);
        }
    }

    private function getPerubahanKromosomDetail($oldKromosom, $newKromosom)
    {
        if (empty($oldKromosom)) {
            return ['status' => 'Inisialisasi kromosom terbaik pertama.'];
        }

        $perubahan = [];
        foreach ($newKromosom as $kelasId => $gensBaru) {
            $gensLama = $oldKromosom[$kelasId] ?? [];
            foreach ($gensBaru as $chunkId => $genBaru) {
                $genLama = $gensLama[$chunkId] ?? null;
                if (!$genLama) {
                    $namaMapel = $genBaru['nama_mapel'] ?? 'Mapel';
                    $namaKelas = $genBaru['nama_kelas'] ?? 'Kelas';
                    $perubahan[] = [
                        'tipe'  => 'BARU',
                        'pesan' => "Blok $namaMapel ditambahkan di $namaKelas pada {$genBaru['hari']} jam ke-{$genBaru['jam_mulai']}"
                    ];
                } elseif (($genLama['hari'] ?? '') !== ($genBaru['hari'] ?? '') || ($genLama['jam_mulai'] ?? 0) !== ($genBaru['jam_mulai'] ?? 0)) {
                    $perubahan[] = [
                        'tipe'  => 'GESER',
                        'mapel' => $genBaru['nama_mapel'] ?? 'Mapel',
                        'kelas' => $genBaru['nama_kelas'] ?? 'Kelas',
                        'dari'  => ($genLama['hari'] ?? '') . ' Jam ' . ($genLama['jam_mulai'] ?? 0),
                        'ke'    => ($genBaru['hari'] ?? '') . ' Jam ' . ($genBaru['jam_mulai'] ?? 0)
                    ];
                }

                if (count($perubahan) >= 15) {
                    return $perubahan;
                }
            }
        }

        return $perubahan;
    }

    private function polishKromosom($kromosom, $deepClean = true, $isLogging = false)
    {
        $kromosom = $this->repairKromosom($kromosom);
        $kromosom = $this->restoreBebanJamDatabase($kromosom);

        if ($deepClean) {
            $kromosom = $this->smartMergeMapelKepecah($kromosom, false);
            $kromosom = $this->eliminasiMapelPecahHarian($kromosom, false);
            $kromosom = $this->agresifSisirSemua($kromosom, $isLogging, false);
        }

        return $this->padatkanJadwalHarian($kromosom);
    }

    /**
     * Identifikasi kelas-kelas yang masih memiliki penalti lunak (celah kosong, jam pertama kosong,
     * atau prioritas pagi belum di jam ke-1) agar Hill-Climbing tepat sasaran.
     */
    private function getKelasBerpenalti($kromosom): array
    {
        $berpenalti = [];

        foreach ($kromosom as $kId => $gens) {
            $tracker = [];
            $mapelHarian = [];
            $punyaPenalti = false;

            // 1. Cek apakah jumlah blok aktual kelas melebihi target blok ideal (mapel kececer)
            $targetBlokIdeal = $this->targetBlokIdealCache[$kId] ?? 0;
            if ($targetBlokIdeal > 0 && count($gens) !== $targetBlokIdeal) {
                $punyaPenalti = true;
            }

            foreach ($gens as $gen) {
                $hari = $gen['hari'] ?? null;
                $jm = (int) ($gen['jam_mulai'] ?? 1);
                $dur = (int) ($gen['durasi'] ?? 1);
                $mId = $gen['mapel_id'] ?? null;
                $prioritasHari = $gen['prioritas_hari'] ?? null;

                if (!$hari) {
                    $punyaPenalti = true;
                    break;
                }

                // 2. Cek prioritas pagi belum di jam ke-1 atau salah hari
                if (!empty($prioritasHari) && ($hari !== $prioritasHari || $jm > 1)) {
                    $punyaPenalti = true;
                }

                // 3. Cek apakah mapel yang sama muncul > 1 blok dalam satu hari (kececer harian)
                if ($mId && !($gen['is_penjaskes'] ?? false)) {
                    $mapelHarian[$hari][$mId] = ($mapelHarian[$hari][$mId] ?? 0) + 1;
                    if ($mapelHarian[$hari][$mId] > 1) {
                        $punyaPenalti = true;
                    }
                }

                for ($d = 0; $d < $dur; $d++) {
                    $jam = $jm + $d;
                    if (!isset($tracker[$hari])) {
                        $tracker[$hari] = ['min' => $jam, 'max' => $jam, 'count' => 0];
                    } else {
                        if ($jam < $tracker[$hari]['min']) $tracker[$hari]['min'] = $jam;
                        if ($jam > $tracker[$hari]['max']) $tracker[$hari]['max'] = $jam;
                    }
                    $tracker[$hari]['count']++;
                }
            }

            // 4. Cek jam ke-1 kosong atau ada celah (gap) di tengah hari
            if (!$punyaPenalti) {
                foreach ($tracker as $info) {
                    if ($info['min'] > 1 || (($info['max'] - $info['min'] + 1) > $info['count'])) {
                        $punyaPenalti = true;
                        break;
                    }
                }
            }

            if ($punyaPenalti) {
                $berpenalti[] = $kId;
            }
        }

        return !empty($berpenalti) ? $berpenalti : array_keys($kromosom);
    }

    /**
     * Guided Local Hill-Climbing Search:
     * Memfokuskan pencarian pada kelas yang memiliki penalti lunak, mendukung baik swap antar blok
     * maupun relokasi blok ke hari lain yang lebih renggang.
     */
    private function localSearchHillClimb($kromosom, $currentFitness, $maxAttempts = 40)
    {
        $bestKro = $kromosom;
        $bestFit = $currentFitness;
        $targetKelasIds = $this->getKelasBerpenalti($bestKro);
        if (empty($targetKelasIds)) return [$bestKro, $bestFit];

        for ($step = 0; $step < $maxAttempts; $step++) {
            $kId = $targetKelasIds[array_rand($targetKelasIds)];
            $cIds = array_keys($bestKro[$kId]);
            if (count($cIds) < 2) continue;

            $kandidat = $bestKro;

            // 70% peluang tukar posisi dua blok dalam kelas tersebut; 30% peluang pindahkan 1 blok ke hari berbeda
            if (mt_rand(1, 100) <= 70) {
                $c1 = $cIds[array_rand($cIds)];
                $c2 = $cIds[array_rand($cIds)];
                if ($c1 === $c2) continue;

                $g1 = $bestKro[$kId][$c1];
                $g2 = $bestKro[$kId][$c2];

                if (($g1['durasi'] ?? 1) !== ($g2['durasi'] ?? 1)) continue;
                if (!empty($g1['prioritas_hari']) && $g2['hari'] !== $g1['prioritas_hari']) continue;
                if (!empty($g2['prioritas_hari']) && $g1['hari'] !== $g2['prioritas_hari']) continue;

                $kandidat[$kId][$c1]['hari'] = $g2['hari'];
                $kandidat[$kId][$c1]['jam_mulai'] = $g2['jam_mulai'];
                $kandidat[$kId][$c2]['hari'] = $g1['hari'];
                $kandidat[$kId][$c2]['jam_mulai'] = $g1['jam_mulai'];
            } else {
                $c1 = $cIds[array_rand($cIds)];
                $g1 = $bestKro[$kId][$c1];
                if (!empty($g1['prioritas_hari']) || ($g1['is_penjaskes'] ?? false)) continue;

                $hariAcak = $this->hari[array_rand($this->hari)];
                if ($hariAcak === ($g1['hari'] ?? '')) continue;

                // Pastikan tidak menduplikasi mapel yang sama di hari tujuan
                $sudahAdaMapel = false;
                foreach ($bestKro[$kId] as $otherId => $otherGen) {
                    if ($otherId !== $c1 && ($otherGen['hari'] ?? '') === $hariAcak && ($otherGen['mapel_id'] ?? null) === ($g1['mapel_id'] ?? null)) {
                        $sudahAdaMapel = true;
                        break;
                    }
                }
                if ($sudahAdaMapel) continue;

                $kandidat[$kId][$c1]['hari'] = $hariAcak;
                $kandidat[$kId][$c1]['jam_mulai'] = 1;
            }

            $kandidat = $this->smartMergeMapelKepecah($kandidat, false);
            $kandidat = $this->eliminasiMapelPecahHarian($kandidat, false);
            $kandidat = $this->padatkanJadwalHarian($kandidat);
            $fitBaru = $this->hitungFitness($kandidat, false);

            if ($fitBaru > $bestFit) {
                $bestKro = $kandidat;
                $bestFit = $fitBaru;
            }
        }

        return [$bestKro, $bestFit];
    }

    public function generate()
    {
        $startTime = microtime(true);

        $this->catatLog('START', 'Memulai inisialisasi populasi penjadwalan...', [
            'populasi'     => $this->populasi,
            'max_generasi' => $this->maxGenerasi,
            'batas_waktu'  => $this->maxExecutionSeconds . ' detik'
        ]);

        $populasiAwal = $this->inisialisasiPopulasi();
        $fitnessPopulasi = [];

        foreach ($populasiAwal as $kromosom) {
            $kroClean = $this->polishKromosom($kromosom, true, false);
            $fitnessPopulasi[] = [
                'kromosom' => $kroClean,
                'fitness'  => $this->hitungFitness($kroClean, false),
            ];
        }

        usort($fitnessPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);

        $generasi = 0;
        $bestKromosom = $fitnessPopulasi[0]['kromosom'] ?? [];
        $bestFitness = $fitnessPopulasi[0]['fitness'] ?? -999999.0;
        $stagnantGenerations = 0;

        if (!empty($bestKromosom)) {
            [$bestKromosom, $bestFitness] = $this->localSearchHillClimb($bestKromosom, $bestFitness, 40);
            $fitnessPopulasi[0] = ['kromosom' => $bestKromosom, 'fitness' => $bestFitness];

            $this->catatLog('NEW_BEST', 'Inisialisasi kromosom terbaik awal', [
                'generasi'     => 0,
                'fitness_baru' => round($bestFitness, 4),
            ]);
            if (is_callable($this->onNewBest)) {
                ($this->onNewBest)(0, $bestFitness, $bestKromosom);
            }
        }

        $currentMutationRate = $this->mutationRate ?? 0.20;
        $baseMutationRate = $currentMutationRate;

        while ($generasi < $this->maxGenerasi) {
            $elapsed = microtime(true) - $startTime;
            if ($elapsed >= $this->maxExecutionSeconds) {
                $this->catatLog('TIMEOUT_GUARD', 'Menghentikan iterasi karena mendekati batas waktu 10 menit.', [
                    'generasi'        => $generasi,
                    'durasi_detik'    => round($elapsed, 2),
                    'fitness_terbaik' => round($bestFitness, 4)
                ]);
                break;
            }

            $this->mutationRate = $currentMutationRate;
            $jumlahElitisme = max(2, (int) ($this->populasi * 0.20));

            $nextGenPopulasi = array_slice($fitnessPopulasi, 0, $jumlahElitisme);
            $sisaPopulasi = $this->populasi - count($nextGenPopulasi);
            $isDeepGen = ($generasi % 6 === 0);
            $foundBetterInGen = false;

            for ($i = 0; $i < $sisaPopulasi; $i++) {
                $parent1 = $this->seleksi($fitnessPopulasi);
                $parent2 = $this->seleksi($fitnessPopulasi);

                $child = $this->crossover($parent1, $parent2);
                $child = $this->mutasi($child);
                $child = $this->polishKromosom($child, $isDeepGen, false);

                $fitChild = $this->hitungFitness($child, false);

                if (!$isDeepGen && $fitChild >= ($bestFitness - 0.02)) {
                    $child = $this->polishKromosom($child, true, false);
                    $fitChild = $this->hitungFitness($child, false);
                }

                $nextGenPopulasi[] = [
                    'kromosom' => $child,
                    'fitness'  => $fitChild,
                ];

                if ($fitChild > $bestFitness) {
                    $detailPerubahan = $this->getPerubahanKromosomDetail($bestKromosom, $child);
                    $bestFitness = $fitChild;
                    $bestKromosom = $child;
                    $foundBetterInGen = true;

                    $this->catatLog('NEW_BEST', "Ditemukan jadwal lebih baik pada generasi $generasi", [
                        'generasi'         => $generasi,
                        'fitness_baru'     => round($bestFitness, 4),
                        'detail_perubahan' => $detailPerubahan
                    ]);

                    if (is_callable($this->onNewBest)) {
                        ($this->onNewBest)($generasi, $bestFitness, $bestKromosom);
                    }
                }
            }

            usort($nextGenPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);

            if ($foundBetterInGen) {
                $stagnantGenerations = 0;
            } else {
                $stagnantGenerations++;
            }

            if ($stagnantGenerations > 0 && $stagnantGenerations % 10 === 0) {
                $isSuperStagnant = ($stagnantGenerations >= 20);
                $currentMutationRate = min(0.85, $baseMutationRate * ($isSuperStagnant ? 2.5 : 1.8));

                $this->catatLog('STAGNASI', "Stagnan $stagnantGenerations generasi. Menjalankan guided local search.", [
                    'generasi'      => $generasi,
                    'mutation_rate' => $currentMutationRate
                ]);

                for ($top = 0; $top < min(3, count($nextGenPopulasi)); $top++) {
                    $kroOpt = $this->polishKromosom($nextGenPopulasi[$top]['kromosom'], true, false);
                    $fitOpt = $this->hitungFitness($kroOpt, false);
                    [$kroOpt, $fitOpt] = $this->localSearchHillClimb($kroOpt, $fitOpt, $isSuperStagnant ? 75 : 45);

                    $nextGenPopulasi[$top] = [
                        'kromosom' => $kroOpt,
                        'fitness'  => $fitOpt,
                    ];

                    if ($fitOpt > $bestFitness) {
                        $bestFitness = $fitOpt;
                        $bestKromosom = $kroOpt;
                        $stagnantGenerations = 0;
                        if (is_callable($this->onNewBest)) {
                            ($this->onNewBest)($generasi, $bestFitness, $bestKromosom);
                        }
                    }
                }

                $jumlahImigrant = max(2, (int) ($this->populasi * 0.20));
                $populasiBaruImigrant = $this->inisialisasiPopulasi($jumlahImigrant);
                $popSize = count($nextGenPopulasi);

                for ($imm = 0; $imm < count($populasiBaruImigrant); $imm++) {
                    $targetIndex = $popSize - 1 - $imm;
                    if ($targetIndex >= $jumlahElitisme) {
                        $immKromosom = $this->polishKromosom($populasiBaruImigrant[$imm], false, false);
                        $nextGenPopulasi[$targetIndex] = [
                            'kromosom' => $immKromosom,
                            'fitness'  => $this->hitungFitness($immKromosom, false)
                        ];
                    }
                }

                usort($nextGenPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);
            } else {
                $currentMutationRate = max($baseMutationRate, $currentMutationRate * 0.90);
            }

            if (is_callable($this->onGenerationComplete)) {
                ($this->onGenerationComplete)($generasi, $bestFitness);
            }

            if ($bestFitness >= 0.93 || ($bestFitness >= 0.88 && $stagnantGenerations >= 35)) {
                $this->catatLog('EARLY_STOP', 'Solusi optimal bebas bentrok telah tercapai.', [
                    'generasi' => $generasi,
                    'fitness'  => round($bestFitness, 4)
                ]);
                break;
            }

            $fitnessPopulasi = $nextGenPopulasi;
            $generasi++;
        }

        if (!empty($bestKromosom)) {
            $kandidatFinal = $this->polishKromosom($bestKromosom, true, false);
            $fitnessFinal = $this->hitungFitness($kandidatFinal, false);
            [$kandidatFinal, $fitnessFinal] = $this->localSearchHillClimb($kandidatFinal, $fitnessFinal, 60);

            if ($fitnessFinal >= $bestFitness) {
                $bestKromosom = $kandidatFinal;
                $bestFitness = $fitnessFinal;
            }
        }

        $flatJadwal = $this->formatFinalJadwal($bestKromosom);
        $totalWaktu = round(microtime(true) - $startTime, 2);

        $this->catatLog('FINISH', "Proses algoritma genetika selesai dalam {$totalWaktu} detik.", [
            'generasi_terakhir' => $generasi,
            'fitness_terbaik'   => round($bestFitness, 4),
            'durasi_detik'      => $totalWaktu
        ]);

        return [
            'status'            => 'success',
            'generasi_terakhir' => $generasi,
            'fitness_terbaik'   => round($bestFitness, 6),
            'durasi_detik'      => $totalWaktu,
            'best_kromosom'     => $bestKromosom,
            'jadwal'            => $flatJadwal,
            'logs'              => $this->evolutionLogs
        ];
    }

    public function formatFinalJadwal($bestKromosom)
    {
        $flatJadwal = [];
        if (empty($bestKromosom)) {
            return $flatJadwal;
        }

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

        $hariOrder = ['Senin' => 1, 'Selasa' => 2, 'Rabu' => 3, 'Kamis' => 4, 'Jumat' => 5];
        usort($flatJadwal, function ($a, $b) use ($hariOrder) {
            $kelasCompare = strcmp((string) $a['kelas_id'], (string) $b['kelas_id']);
            if ($kelasCompare !== 0) return $kelasCompare;

            $hariA = $hariOrder[$a['hari']] ?? 99;
            $hariB = $hariOrder[$b['hari']] ?? 99;
            if ($hariA !== $hariB) return $hariA <=> $hariB;

            return $a['jam'] <=> $b['jam'];
        });

        return $flatJadwal;
    }

    private function inisialisasiPopulasi($jumlahIndividu = null)
    {
        $targetPopulasi = $jumlahIndividu ?? $this->populasi;
        $populasi = [];

        for ($i = 0; $i < $targetPopulasi; $i++) {
            $kromosom = [];
            $matrixGuru = [];
            $matrixKelasGlobal = $this->baseMatrixKelas;
            $matrixMapelGlobal = $this->baseMatrixMapel;
            $globalUnassignedChunks = [];

            foreach ($this->preparedKelasData as $kData) {
                $kelasId = $kData['kelas_id'];
                $namaKelas = $kData['nama_kelas'];
                $allChunksToAllocate = $kData['chunks'];

                if (empty($allChunksToAllocate)) continue;
                $kromosom[$kelasId] = [];

                $counterId = 1;
                foreach ($allChunksToAllocate as $item) {
                    $gm = $item['gm'];
                    $durasiChunk = $item['durasi'];
                    $isPenjaskes = $item['is_penjaskes'];
                    $namaMapel = $item['nama_mapel'];
                    $prioritasHari = $item['prioritas_hari'] ?? null;

                    $mapelId = $gm->mapel_id;
                    $mapelCheckKey = !empty($mapelId) ? $mapelId : 'gm_' . $gm->id;
                    $guruId = !empty($gm->guru_id) ? 'g_' . $gm->guru_id : (!empty($gm->nip) ? 'n_' . $gm->nip : 'none');
                    $isPrioritasPagi = !empty($prioritasHari);

                    $chunkId = 'gm_' . $gm->id . '_b_' . $counterId . '_p_' . $i;
                    $counterId++;

                    $assignedHari = null;
                    $assignedJam = null;

                    if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
                        $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                        shuffle($hariLain);
                        $hariCekList = array_merge([$prioritasHari], $hariLain);
                    } else {
                        $hariCekList = $this->hari;
                        shuffle($hariCekList);
                    }

                    foreach ($hariCekList as $hari) {
                        if (!$isPenjaskes && isset($matrixMapelGlobal[$kelasId][$hari][$mapelCheckKey])) continue;

                        $maxH = $this->getMaxJamInternal($hari);
                        $batasMulaiJam = $isPenjaskes ? 1 : ($maxH - $durasiChunk + 1);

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
                $mapelCheckKey = $unassigned['mapel_check_key'];
                $namaKelasUnassigned = $unassigned['nama_kelas'];
                $prioritasHari = $unassigned['prioritas_hari'];
                $isPrioritasPagi = $unassigned['prioritas_pagi'];

                $assignedHari = null;
                $assignedJam = null;

                if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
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
                    $hariFallback = ($isPrioritasPagi && isset($this->hariMap[$prioritasHari]))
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
                                if ($sisaDurasi === 0) break 2;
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

            $totalBlokIdeal += ($isPenjaskes || $beban <= 3) ? 1 : 2;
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

        foreach ($kromosom as $kelasId => $gens) {
            $targetBlokIdeal = $this->targetBlokIdealCache[$kelasId] ?? 0;

            $aktualBlok = count($gens);
            if ($aktualBlok !== $targetBlokIdeal) {
                $totalPenaltiLunak += abs($targetBlokIdeal - $aktualBlok) * 2;
            }

            foreach ($gens as $gen) {
                $mId = $gen['mapel_id'] ?? null;
                $durasi = (int) ($gen['durasi'] ?? 1);
                $hari = $gen['hari'] ?? null;
                $jamMulai = (int) ($gen['jam_mulai'] ?? 1);

                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;
                $prioritasHari = $gen['prioritas_hari'] ?? null;

                if (!$hari || !$jamMulai) {
                    $totalPenaltiKeras += 10;
                    continue;
                }

                if (!empty($prioritasHari)) {
                    if ($hari !== $prioritasHari) {
                        $totalPenaltiKeras += 150;
                    } elseif ($jamMulai > 1) {
                        $totalPenaltiLunak += ($jamMulai - 1) * 15;
                    }
                }

                if ($isPenjaskes && ($jamMulai > 1 || ($jamMulai + $durasi - 1) > 3)) {
                    $totalPenaltiLunak += 5;
                }

                if ($mId) {
                    $mapelHarianTracker[$kelasId][$hari][$mId] = ($mapelHarianTracker[$kelasId][$hari][$mId] ?? 0) + 1;
                }

                $maxJamHariIni = $this->maxJamMap[$hari] ?? 11;

                for ($d = 0; $d < $durasi; $d++) {
                    $jam = $jamMulai + $d;

                    if ($jam > $maxJamHariIni) {
                        $totalPenaltiKeras += 100;
                    }

                    if (!isset($trackerKelas[$kelasId][$hari])) {
                        $trackerKelas[$kelasId][$hari] = ['min' => $jam, 'max' => $jam, 'jams' => []];
                    } else {
                        if ($jam < $trackerKelas[$kelasId][$hari]['min']) $trackerKelas[$kelasId][$hari]['min'] = $jam;
                        if ($jam > $trackerKelas[$kelasId][$hari]['max']) $trackerKelas[$kelasId][$hari]['max'] = $jam;
                    }

                    if (isset($trackerKelas[$kelasId][$hari]['jams'][$jam])) {
                        $totalPenaltiKeras += 100;
                    } else {
                        $trackerKelas[$kelasId][$hari]['jams'][$jam] = true;
                    }

                    if ($gId !== 'none' && !$isPenjaskes) {
                        if (isset($trackerGuru[$gId][$hari][$jam])) {
                            $totalPenaltiKeras += 300;
                        } else {
                            $trackerGuru[$gId][$hari][$jam] = true;
                        }
                    }
                }
            }
        }

        foreach ($trackerKelas as $hariList) {
            foreach ($hariList as $hari => $data) {
                $minJam = $data['min'];
                $maxJamValid = min($data['max'], $this->maxJamMap[$hari] ?? 11);

                if ($minJam > 1) {
                    $totalPenaltiLunak += ($minJam - 1) * 2;
                }

                $jumlahJamAktif = count($data['jams']);
                $rentangJam = ($maxJamValid - $minJam) + 1;

                if ($rentangJam > $jumlahJamAktif) {
                    $totalPenaltiLunak += ($rentangJam - $jumlahJamAktif) * 3;
                }
            }
        }

        foreach ($mapelHarianTracker as $hariList) {
            foreach ($hariList as $mList) {
                foreach ($mList as $count) {
                    if ($count > 1) {
                        $totalPenaltiLunak += ($count - 1) * 5;
                    }
                }
            }
        }

        if ($isDebug) {
            Log::info("PENALTI KERAS: $totalPenaltiKeras, PENALTI LUNAK: $totalPenaltiLunak");
        }

        if ($totalPenaltiKeras > 0) {
            return round(0.50 / (1.0 + ($totalPenaltiKeras / 200.0)), 6);
        }

        // Skalakan toleransi penalti lunak berdasarkan jumlah kelas agar proporsional di sekolah besar
        $skalaKelas = max(200.0, count($kromosom) * 18.0);
        return round(0.70 + (0.30 / (1.0 + ($totalPenaltiLunak / $skalaKelas))), 6);
    }

    private function repairKromosom($kromosom)
    {
        $matrixKelas = [];
        $matrixGuru = [];
        $matrixMapel = [];
        $cleanedKromosom = [];
        $unassignedChunks = [];

        foreach ($kromosom as $kelasId => $gens) {
            $cleanedKromosom[$kelasId] = [];

            uasort($gens, function ($a, $b) {
                return (!empty($b['prioritas_hari']) ? 1 : 0) <=> (!empty($a['prioritas_hari']) ? 1 : 0);
            });

            foreach ($gens as $cId => $gen) {
                $hari = $gen['hari'] ?? null;
                $jamMulai = $gen['jam_mulai'] ?? null;
                $durasi = $gen['durasi'] ?? 0;
                $mapelId = $gen['mapel_id'] ?? null;
                $guruId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;
                $prioritasHari = $gen['prioritas_hari'] ?? null;

                if (!empty($prioritasHari) && $hari !== $prioritasHari) {
                    $unassignedChunks[] = $gen;
                    continue;
                }

                if (!$hari || !$jamMulai || $durasi <= 0 || (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hari][$mapelId]))) {
                    $unassignedChunks[] = $gen;
                    continue;
                }

                $maxH = $this->maxJamMap[$hari] ?? 11;
                if ($jamMulai < 1 || ($jamMulai + $durasi - 1) > $maxH) {
                    $unassignedChunks[] = $gen;
                    continue;
                }

                $bisa = true;
                for ($d = 0; $d < $durasi; $d++) {
                    $jamCek = $jamMulai + $d;
                    if (
                        isset($matrixKelas[$kelasId][$hari][$jamCek]) ||
                        (!$isPenjaskes && $guruId !== 'none' && isset($matrixGuru[$guruId][$hari][$jamCek]))
                    ) {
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

        if (empty($unassignedChunks)) {
            return $cleanedKromosom;
        }

        usort($unassignedChunks, function ($a, $b) {
            return (!empty($b['prioritas_hari']) ? 1 : 0) <=> (!empty($a['prioritas_hari']) ? 1 : 0);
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

            if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
                $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                shuffle($hariLain);
                $hariCekList = array_merge([$prioritasHari], $hariLain);
            } else {
                $hariCekList = $this->hari;
                shuffle($hariCekList);
            }

            foreach ($hariCekList as $hariCoba) {
                if (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hariCoba][$mapelId])) continue;

                $maxH = $this->maxJamMap[$hariCoba] ?? 11;
                $batasMulai = $isPenjaskes ? min(3, $maxH - $durasi + 1) : ($maxH - $durasi + 1);

                for ($jmCoba = 1; $jmCoba <= $batasMulai; $jmCoba++) {
                    $bisaSteril = true;
                    for ($d = 0; $d < $durasi; $d++) {
                        $jamCek = $jmCoba + $d;
                        if (
                            isset($matrixKelas[$kelasId][$hariCoba][$jamCek]) ||
                            (!$isPenjaskes && $guruId !== 'none' && isset($matrixGuru[$guruId][$hariCoba][$jamCek]))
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

            if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
                $hariLain = array_values(array_diff($this->hari, [$prioritasHari]));
                shuffle($hariLain);
                $hariCekList = array_merge([$prioritasHari], $hariLain);
            } else {
                $hariCekList = $this->hari;
                shuffle($hariCekList);
            }

            foreach ($hariCekList as $hCoba) {
                if (!$isPenjaskes && $mapelId && isset($matrixMapel[$kelasId][$hCoba][$mapelId])) continue;

                $maxH = $this->maxJamMap[$hCoba] ?? 11;
                $batasMulai = $maxH - $durasi + 1;

                for ($jCoba = 1; $jCoba <= $batasMulai; $jCoba++) {
                    $kelasKosong = true;
                    for ($d = 0; $d < $durasi; $d++) {
                        if (isset($matrixKelas[$kelasId][$hCoba][$jCoba + $d])) {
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
                $hariDarurat = ($isPrioritasPagi && isset($this->hariMap[$prioritasHari]))
                    ? array_merge([$prioritasHari], array_values(array_diff($this->hari, [$prioritasHari])))
                    : $this->hari;

                foreach ($hariDarurat as $hCoba) {
                    $maxH = $this->maxJamMap[$hCoba] ?? 11;
                    for ($jCoba = 1; $jCoba <= $maxH; $jCoba++) {
                        if ($sisaJP > 0 && !isset($matrixKelas[$kelasId][$hCoba][$jCoba])) {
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

        return $this->fixInternalClassOverlaps($cleanedKromosom);
    }

    private function restoreBebanJamDatabase($kromosom)
    {
        foreach ($kromosom as $kId => &$gens) {
            $aktualMapel = [];
            foreach ($gens as $gen) {
                $mId = $gen['mapel_id'] ?? null;
                if ($mId) {
                    $aktualMapel[$mId] = ($aktualMapel[$mId] ?? 0) + (int) ($gen['durasi'] ?? 0);
                }
            }

            foreach ($aktualMapel as $mId => $durasiSekarang) {
                $targetBeban = $this->dbBebanMap[$kId][$mId] ?? $durasiSekarang;

                if ($durasiSekarang < $targetBeban) {
                    $kekurangan = $targetBeban - $durasiSekarang;
                    foreach ($gens as &$gen) {
                        if (($gen['mapel_id'] ?? null) == $mId) {
                            $gen['durasi'] += $kekurangan;
                            break;
                        }
                    }
                    unset($gen);
                } elseif ($durasiSekarang > $targetBeban) {
                    $kelebihan = $durasiSekarang - $targetBeban;
                    foreach ($gens as &$gen) {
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

    private function eliminasiMapelPecahHarian($kromosom, $runRestore = true)
    {
        $matrixKelas = [];
        $matrixGuru = [];
        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int) ($gen['jam_mulai'] ?? 1);
                $dur = (int) ($gen['durasi'] ?? 1);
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
            $mapelHariGroup = [];
            foreach ($gens as $cId => $gen) {
                $mKey = !empty($gen['mapel_id']) ? 'm_' . $gen['mapel_id'] : 'gm_' . ($gen['t_list_guru_mapel_id'] ?? $cId);
                $h = $gen['hari'] ?? null;
                if ($h && !($gen['is_penjaskes'] ?? false)) {
                    $mapelHariGroup[$mKey][$h][$cId] = $gen;
                }
            }

            foreach ($mapelHariGroup as $hariList) {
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

                        $jMain = (int) $genMain['jam_mulai'];
                        $durMain = (int) ($genMain['durasi'] ?? 1);
                        $jPisah = (int) $genPisah['jam_mulai'];
                        $durPisah = (int) ($genPisah['durasi'] ?? 1);
                        $gMainId = $genMain['g_id'] ?? 'none';

                        if ($jMain + $durMain === $jPisah) {
                            $gens[$cMainId]['durasi'] = $durMain + $durPisah;
                            for ($d = 0; $d < $durPisah; $d++) {
                                $matrixKelas[$kId][$hari][$jPisah + $d] = $cMainId;
                            }
                            unset($gens[$cPisahId]);
                            continue;
                        }

                        $jamPenghalang = $jMain + $durMain;
                        $cPenghalangId = $matrixKelas[$kId][$hari][$jamPenghalang] ?? null;

                        if ($cPenghalangId && isset($gens[$cPenghalangId]) && $cPenghalangId !== $cPisahId) {
                            $genPenghalang = $gens[$cPenghalangId];
                            $durPenghalang = (int) ($genPenghalang['durasi'] ?? 1);
                            $gPenghalangId = $genPenghalang['g_id'] ?? 'none';

                            if ((int) $genPenghalang['jam_mulai'] === $jamPenghalang && ($jamPenghalang + $durPenghalang) === $jPisah) {
                                $jamBaruMain = $jMain;
                                $durBaruMain = $durMain + $durPisah;
                                $jamBaruPenghalang = $jamBaruMain + $durBaruMain;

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

            $mapelGroup = [];
            foreach ($gens as $cId => $gen) {
                $mId = $gen['mapel_id'] ?? null;
                $mKey = !empty($mId) ? 'm_' . $mId : 'gm_' . ($gen['t_list_guru_mapel_id'] ?? $cId);
                if (!($gen['is_penjaskes'] ?? false)) {
                    $mapelGroup[$mKey][$cId] = $gen;
                }
            }

            foreach ($mapelGroup as $chunks) {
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
                    $jMain = (int) $genMain['jam_mulai'];
                    $durMain = (int) ($genMain['durasi'] ?? 1);
                    $durPisah = (int) ($genPisah['durasi'] ?? 1);
                    $gId = $genMain['g_id'] ?? 'none';
                    $maxH = $this->maxJamMap[$hMain] ?? 11;

                    $slotSetelah = $jMain + $durMain;
                    if (($slotSetelah + $durPisah - 1) <= $maxH) {
                        $bisaSetelah = true;
                        for ($d = 0; $d < $durPisah; $d++) {
                            $cekJ = $slotSetelah + $d;
                            if (
                                isset($matrixKelas[$kId][$hMain][$cekJ]) ||
                                ($gId !== 'none' && isset($matrixGuru[$gId][$hMain][$cekJ]) && $matrixGuru[$gId][$hMain][$cekJ] !== $kId)
                            ) {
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

        return $runRestore ? $this->restoreBebanJamDatabase($kromosom) : $kromosom;
    }

    private function seleksi($fitnessPopulasi)
    {
        $popCount = count($fitnessPopulasi);
        $kandidatTerbaik = null;
        for ($i = 0; $i < 3; $i++) {
            $kandidatAcak = $fitnessPopulasi[mt_rand(0, $popCount - 1)];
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
        $totalKelas = count($kelasKeysParent2);

        if ($totalKelas > 0) {
            $maxTukar = max(2, (int) ($totalKelas * 0.25));
            $jumlahTukar = min($totalKelas, mt_rand(1, $maxTukar));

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

        return $child;
    }

    private function mutasi($kromosom)
    {
        $globalMatrixGuru = [];
        $globalMatrixKelas = [];
        $bentrokMap = [];
        $adaBentrok = false;

        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = $gen['jam_mulai'] ?? null;
                $dur = $gen['durasi'] ?? 1;
                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;
                $prioritasHari = $gen['prioritas_hari'] ?? null;

                if (!$h || !$jm) continue;

                if (!empty($prioritasHari) && $h !== $prioritasHari) {
                    $bentrokMap[$kId][$cId] = true;
                    $adaBentrok = true;
                }

                for ($d = 0; $d < $dur; $d++) {
                    $jam = $jm + $d;

                    if (isset($globalMatrixKelas[$kId][$h][$jam])) {
                        $bentrokMap[$kId][$cId] = true;
                        $adaBentrok = true;
                    }
                    $globalMatrixKelas[$kId][$h][$jam] = true;

                    if (!$isPenjaskes && $gId !== 'none') {
                        if (isset($globalMatrixGuru[$gId][$h][$jam])) {
                            $bentrokMap[$kId][$cId] = true;
                            $adaBentrok = true;
                        }
                        $globalMatrixGuru[$gId][$h][$jam] = true;
                    }
                }
            }
        }

        $effectiveMutationRate = $adaBentrok ? max($this->mutationRate, 0.5) : $this->mutationRate;

        if ((mt_rand() / mt_getrandmax()) > $effectiveMutationRate) {
            return $kromosom;
        }

        foreach ($kromosom as $kId => &$gens) {
            foreach ($gens as $cId => &$gen) {
                $isBentrok = isset($bentrokMap[$kId][$cId]);
                $prioritasHari = $gen['prioritas_hari'] ?? null;
                $isPrioritasPagi = !empty($prioritasHari);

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

                if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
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
                                isset($globalMatrixKelas[$kId][$hCoba][$jamCek]) ||
                                (!$isPenjaskes && $guruId !== 'none' && isset($globalMatrixGuru[$guruId][$hCoba][$jamCek]))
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
                    if ($isPrioritasPagi && isset($this->hariMap[$prioritasHari])) {
                        $gen['hari'] = $prioritasHari;
                        $gen['jam_mulai'] = 1;
                    } else {
                        $hAcak = $this->hari[array_rand($this->hari)];
                        $maxH = $this->getMaxJamInternal($hAcak);
                        $gen['hari'] = $hAcak;
                        $gen['jam_mulai'] = mt_rand(1, max(1, $maxH - $dur + 1));
                    }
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

        return $kromosom;
    }

    private function smartMergeMapelKepecah($kromosom, $runPadatkan = true)
    {
        $matrixKelas = [];
        $matrixGuru = [];
        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int) ($gen['jam_mulai'] ?? 1);
                $dur = (int) ($gen['durasi'] ?? 1);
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
                if ($gen['is_penjaskes'] ?? false) {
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

                uasort($chunks, function ($a, $b) {
                    $durCompare = ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1);
                    return $durCompare !== 0 ? $durCompare : (($a['jam_mulai'] ?? 1) <=> ($b['jam_mulai'] ?? 1));
                });

                $cIds = array_keys($chunks);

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

                        $durBase = (int) ($gens[$baseId]['durasi'] ?? 1);
                        $durSub  = (int) ($gens[$subId]['durasi'] ?? 1);
                        $hBase   = $gens[$baseId]['hari'];
                        $jmBase  = (int) $gens[$baseId]['jam_mulai'];
                        $maxH    = $this->maxJamMap[$hBase] ?? 11;

                        $targetDurasi = min($durBase + $durSub, $maxBebanDb);
                        $tambahanDurasi = $targetDurasi - $durBase;

                        if ($tambahanDurasi <= 0) {
                            for ($d = 0; $d < $durSub; $d++) {
                                unset($matrixKelas[$kId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                                if ($gId !== 'none') unset($matrixGuru[$gId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                            }
                            unset($gens[$subId]);
                            continue;
                        }

                        $slotSetelah = $jmBase + $durBase;
                        $bisaTarik = false;

                        if (($slotSetelah + $tambahanDurasi - 1) <= $maxH) {
                            $bisaTarik = true;
                            for ($d = 0; $d < $tambahanDurasi; $d++) {
                                $cekJ = $slotSetelah + $d;
                                $penghuniKelas = $matrixKelas[$kId][$hBase][$cekJ] ?? null;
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
                            for ($d = 0; $d < $durSub; $d++) {
                                unset($matrixKelas[$kId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                                if ($gId !== 'none') unset($matrixGuru[$gId][$gens[$subId]['hari']][$gens[$subId]['jam_mulai'] + $d]);
                            }
                            for ($d = 0; $d < $tambahanDurasi; $d++) {
                                $cekJ = $slotSetelah + $d;
                                $matrixKelas[$kId][$hBase][$cekJ] = $baseId;
                                if ($gId !== 'none') $matrixGuru[$gId][$hBase][$cekJ] = $kId;
                            }

                            $gens[$baseId]['durasi'] = $targetDurasi;
                            unset($gens[$subId]);
                        }
                    }
                } else {
                    $ideal1 = (int) ceil($maxBebanDb / 2);
                    $ideal2 = (int) floor($maxBebanDb / 2);
                    $gId = $gens[$cIds[0]]['g_id'] ?? 'none';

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

                            $durBase = (int) $gens[$baseDayId]['durasi'];
                            $durSub  = (int) $gens[$subDayId]['durasi'];
                            $jmBase  = (int) $gens[$baseDayId]['jam_mulai'];
                            $maxH    = $this->maxJamMap[$hari] ?? 11;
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

                    $sisaChunks = [];
                    foreach ($gens as $cCheckId => $gCheck) {
                        if (($gCheck['mapel_id'] ?? null) == $mId) {
                            $sisaChunks[$cCheckId] = $gCheck;
                        }
                    }
                    uasort($sisaChunks, fn($a, $b) => ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1));
                    $sisaCIds = array_keys($sisaChunks);

                    while (count($sisaCIds) > 2) {
                        $cTarget = $sisaCIds[1];
                        $cSumber = array_pop($sisaCIds);

                        if (!isset($gens[$cTarget]) || !isset($gens[$cSumber])) continue;

                        $hTarget   = $gens[$cTarget]['hari'];
                        $jmTarget  = (int) $gens[$cTarget]['jam_mulai'];
                        $durTarget = (int) $gens[$cTarget]['durasi'];
                        $durSumber = (int) $gens[$cSumber]['durasi'];
                        $maxH      = $this->maxJamMap[$hTarget] ?? 11;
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

                    $sisaChunks = [];
                    foreach ($gens as $cCheckId => $gCheck) {
                        if (($gCheck['mapel_id'] ?? null) == $mId) {
                            $sisaChunks[$cCheckId] = $gCheck;
                        }
                    }
                    $sisaCIds = array_keys($sisaChunks);

                    if (count($sisaCIds) === 2) {
                        $c1 = $sisaCIds[0];
                        $c2 = $sisaCIds[1];
                        if ($gens[$c1]['durasi'] !== $ideal1 || $gens[$c2]['durasi'] !== $ideal2) {
                            $gens[$c1]['durasi'] = $ideal1;
                            $gens[$c2]['durasi'] = $ideal2;
                        }
                    } elseif (count($sisaCIds) === 1) {
                        $c1 = $sisaCIds[0];
                        $h1 = $gens[$c1]['hari'];
                        $jm1 = (int) $gens[$c1]['jam_mulai'];
                        $durLama1 = (int) $gens[$c1]['durasi'];

                        for ($d = $ideal1; $d < $durLama1; $d++) {
                            unset($matrixKelas[$kId][$h1][$jm1 + $d]);
                            if ($gId !== 'none') unset($matrixGuru[$gId][$h1][$jm1 + $d]);
                        }
                        $gens[$c1]['durasi'] = $ideal1;

                        $hariLain = array_values(array_diff($this->hari, [$h1]));
                        shuffle($hariLain);
                        $hariDitemukan = null;
                        $jamDitemukan = null;

                        foreach ($hariLain as $hCoba) {
                            $maxHCoba = $this->maxJamMap[$hCoba] ?? 11;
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

        return $runPadatkan ? $this->padatkanJadwalHarian($kromosom) : $kromosom;
    }

    private function padatkanJadwalHarian($kromosom)
    {
        $matrixGuru = [];
        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int) ($gen['jam_mulai'] ?? 1);
                $dur = (int) ($gen['durasi'] ?? 1);
                $gId = $gen['g_id'] ?? 'none';
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if ($h && !$isPenjaskes && $gId !== 'none') {
                    for ($d = 0; $d < $dur; $d++) {
                        $matrixGuru[$gId][$h][$jm + $d][$kId] = true;
                    }
                }
            }
        }

        foreach ($kromosom as $kId => &$gens) {
            $byHari = [];
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? 'Senin';
                $byHari[$h][$cId] = $gen;
            }

            foreach ($byHari as $hari => $chunks) {
                foreach ($chunks as $gen) {
                    $gId = $gen['g_id'] ?? 'none';
                    $jm = (int) ($gen['jam_mulai'] ?? 1);
                    $dur = (int) ($gen['durasi'] ?? 1);
                    if (!($gen['is_penjaskes'] ?? false) && $gId !== 'none') {
                        for ($d = 0; $d < $dur; $d++) {
                            unset($matrixGuru[$gId][$hari][$jm + $d][$kId]);
                        }
                    }
                }

                uasort($chunks, function ($a, $b) {
                    $aPagi = !empty($a['prioritas_pagi']) && (($a['hari'] ?? '') === ($a['prioritas_hari'] ?? ''));
                    $bPagi = !empty($b['prioritas_pagi']) && (($b['hari'] ?? '') === ($b['prioritas_hari'] ?? ''));
                    if ($aPagi !== $bPagi) return $aPagi ? -1 : 1;

                    $aPenjas = $a['is_penjaskes'] ?? false;
                    $bPenjas = $b['is_penjaskes'] ?? false;
                    if ($aPenjas !== $bPenjas) return $aPenjas ? -1 : 1;

                    return ($a['jam_mulai'] ?? 1) <=> ($b['jam_mulai'] ?? 1);
                });

                $maxJamHari = $this->maxJamMap[$hari] ?? 11;
                $slotTerisiKelas = [];
                $antrianTunda = [];

                foreach ($chunks as $cId => $gen) {
                    $durasi = (int) ($gen['durasi'] ?? 1);
                    $gId = $gen['g_id'] ?? 'none';
                    $isPenjaskes = $gen['is_penjaskes'] ?? false;

                    if ($isPenjaskes) {
                        $gens[$cId]['jam_mulai'] = 1;
                        for ($d = 0; $d < $durasi; $d++) {
                            $slotTerisiKelas[1 + $d] = true;
                        }
                        continue;
                    }

                    $jamTerpilih = null;
                    for ($jmCoba = 1; $jmCoba <= ($maxJamHari - $durasi + 1); $jmCoba++) {
                        $aman = true;
                        for ($d = 0; $d < $durasi; $d++) {
                            $cekJ = $jmCoba + $d;
                            if (
                                isset($slotTerisiKelas[$cekJ]) ||
                                ($gId !== 'none' && !empty($matrixGuru[$gId][$hari][$cekJ]))
                            ) {
                                $aman = false;
                                break;
                            }
                        }
                        if ($aman) {
                            $jamTerpilih = $jmCoba;
                            break;
                        }
                    }

                    if ($jamTerpilih !== null) {
                        $gens[$cId]['jam_mulai'] = $jamTerpilih;
                        for ($d = 0; $d < $durasi; $d++) {
                            $slotTerisiKelas[$jamTerpilih + $d] = true;
                            if ($gId !== 'none') {
                                $matrixGuru[$gId][$hari][$jamTerpilih + $d][$kId] = true;
                            }
                        }
                    } else {
                        $antrianTunda[$cId] = $gen;
                    }
                }

                foreach ($antrianTunda as $cId => $gen) {
                    $durasi = (int) ($gen['durasi'] ?? 1);
                    $gId = $gen['g_id'] ?? 'none';
                    $jamFallback = (int) ($gen['jam_mulai'] ?? 1);

                    for ($jmCoba = 1; $jmCoba <= ($maxJamHari - $durasi + 1); $jmCoba++) {
                        $kelasKosong = true;
                        for ($d = 0; $d < $durasi; $d++) {
                            if (isset($slotTerisiKelas[$jmCoba + $d])) {
                                $kelasKosong = false;
                                break;
                            }
                        }
                        if ($kelasKosong) {
                            $jamFallback = $jmCoba;
                            break;
                        }
                    }

                    $gens[$cId]['jam_mulai'] = $jamFallback;
                    for ($d = 0; $d < $durasi; $d++) {
                        $slotTerisiKelas[$jamFallback + $d] = true;
                        if ($gId !== 'none') {
                            $matrixGuru[$gId][$hari][$jamFallback + $d][$kId] = true;
                        }
                    }
                }
            }
        }
        unset($gens);

        return $kromosom;
    }

    private function agresifSisirSemua($kromosom, $isLogging = false, $runPadatkan = true)
    {
        $matrixGuru = [];
        $matrixKelasSlot = [];
        $matrixMapelHari = [];

        foreach ($kromosom as $kId => $gens) {
            foreach ($gens as $cId => $gen) {
                $h = $gen['hari'] ?? null;
                $jm = (int) ($gen['jam_mulai'] ?? 1);
                $dur = (int) ($gen['durasi'] ?? 1);
                $gId = $gen['g_id'] ?? 'none';
                $mId = $gen['mapel_id'] ?? null;
                $isPenjaskes = $gen['is_penjaskes'] ?? false;

                if (!$h) continue;
                if (!$isPenjaskes && $mId) {
                    $matrixMapelHari[$kId][$h][$mId] = ($matrixMapelHari[$kId][$h][$mId] ?? 0) + 1;
                }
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

                    if (count($allAssignments) <= 1) continue;

                    for ($idx = 1; $idx < count($allAssignments); $idx++) {
                        $kTarget = $allAssignments[$idx]['kelas_id'];
                        $cTarget = $allAssignments[$idx]['chunk_id'];

                        if (!isset($kromosom[$kTarget][$cTarget])) continue;
                        $genPindah = $kromosom[$kTarget][$cTarget];
                        $durPindah = (int) ($genPindah['durasi'] ?? 1);
                        $mTarget = $genPindah['mapel_id'] ?? null;
                        $prioritasHari = $genPindah['prioritas_hari'] ?? null;

                        $kandidatHari = (!empty($prioritasHari) && isset($this->hariMap[$prioritasHari]))
                            ? [$prioritasHari]
                            : $this->hari;

                        $pindahSukses = false;
                        foreach ($kandidatHari as $hCoba) {
                            if ($hCoba !== $genPindah['hari'] && $mTarget && !empty($matrixMapelHari[$kTarget][$hCoba][$mTarget])) {
                                continue;
                            }

                            $maxH = $this->maxJamMap[$hCoba] ?? 11;
                            for ($jCoba = 1; $jCoba <= ($maxH - $durPindah + 1); $jCoba++) {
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
                                    if (!empty($matrixGuru[$gId][$hCoba][$jCoba + $d])) {
                                        $guruSteril = false;
                                        break;
                                    }
                                }

                                if ($guruSteril) {
                                    $hLama = $kromosom[$kTarget][$cTarget]['hari'];
                                    $jmLama = $kromosom[$kTarget][$cTarget]['jam_mulai'];

                                    for ($d = 0; $d < $durPindah; $d++) {
                                        unset($matrixGuru[$gId][$hLama][$jmLama + $d][$kTarget]);
                                        unset($matrixKelasSlot[$kTarget][$hLama][$jmLama + $d]);
                                    }
                                    if ($mTarget && isset($matrixMapelHari[$kTarget][$hLama][$mTarget])) {
                                        $matrixMapelHari[$kTarget][$hLama][$mTarget]--;
                                    }

                                    $kromosom[$kTarget][$cTarget]['hari'] = $hCoba;
                                    $kromosom[$kTarget][$cTarget]['jam_mulai'] = $jCoba;

                                    for ($d = 0; $d < $durPindah; $d++) {
                                        $matrixGuru[$gId][$hCoba][$jCoba + $d][$kTarget][] = $cTarget;
                                        $matrixKelasSlot[$kTarget][$hCoba][$jCoba + $d] = $cTarget;
                                    }
                                    if ($mTarget) {
                                        $matrixMapelHari[$kTarget][$hCoba][$mTarget] = ($matrixMapelHari[$kTarget][$hCoba][$mTarget] ?? 0) + 1;
                                    }

                                    $pindahSukses = true;
                                    break 2;
                                }
                            }
                        }

                        if (!$pindahSukses) {
                            foreach ($kromosom[$kTarget] as $cSwap => $genSwap) {
                                if ($cSwap === $cTarget || ($genSwap['is_penjaskes'] ?? false)) continue;
                                if (!empty($genSwap['prioritas_hari']) && $genSwap['hari'] !== $genPindah['hari']) continue;
                                if (!empty($prioritasHari) && $genSwap['hari'] !== $prioritasHari) continue;

                                $durSwap = (int) ($genSwap['durasi'] ?? 1);
                                if ($durPindah !== $durSwap) continue;

                                $hSwap = $genSwap['hari'];
                                $jmSwap = $genSwap['jam_mulai'];
                                $gSwapId = $genSwap['g_id'] ?? 'none';
                                $hTargetAsli = $genPindah['hari'];
                                $jmTargetAsli = $genPindah['jam_mulai'];

                                if (($jmSwap + $durPindah - 1) > ($this->maxJamMap[$hSwap] ?? 11)) continue;
                                if (($jmTargetAsli + $durSwap - 1) > ($this->maxJamMap[$hTargetAsli] ?? 11)) continue;

                                $guruTargetAman = true;
                                for ($d = 0; $d < $durPindah; $d++) {
                                    $cekJ = $jmSwap + $d;
                                    if (!empty($matrixGuru[$gId][$hSwap][$cekJ])) {
                                        foreach (array_keys($matrixGuru[$gId][$hSwap][$cekJ]) as $kCheck) {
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
                                        if (!empty($matrixGuru[$gSwapId][$hTargetAsli][$cekJ])) {
                                            foreach (array_keys($matrixGuru[$gSwapId][$hTargetAsli][$cekJ]) as $kCheck) {
                                                if ($kCheck !== $kTarget) {
                                                    $guruSwapAman = false;
                                                    break 2;
                                                }
                                            }
                                        }
                                    }
                                }

                                if ($guruTargetAman && $guruSwapAman) {
                                    for ($d = 0; $d < $durPindah; $d++) {
                                        unset($matrixGuru[$gId][$hTargetAsli][$jmTargetAsli + $d][$kTarget]);
                                        if ($gSwapId !== 'none') unset($matrixGuru[$gSwapId][$hSwap][$jmSwap + $d][$kTarget]);

                                        $matrixGuru[$gId][$hSwap][$jmSwap + $d][$kTarget][] = $cTarget;
                                        if ($gSwapId !== 'none') $matrixGuru[$gSwapId][$hTargetAsli][$jmTargetAsli + $d][$kTarget][] = $cSwap;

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

        return $runPadatkan ? $this->padatkanJadwalHarian($kromosom) : $kromosom;
    }

    private function fixInternalClassOverlaps($kromosom)
    {
        $newKromosom = [];

        foreach ($kromosom as $kId => $gens) {
            $matrixSlot = [];
            $assignedChunks = [];
            $conflictChunks = [];

            uasort($gens, fn($a, $b) => ($b['durasi'] ?? 1) <=> ($a['durasi'] ?? 1));

            foreach ($gens as $cId => $gen) {
                $hari = $gen['hari'] ?? 'Senin';
                $jamMulai = (int) ($gen['jam_mulai'] ?? 1);
                $durasi = (int) ($gen['durasi'] ?? 1);
                $maxH = $this->maxJamMap[$hari] ?? 11;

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
                $durasi = (int) ($gen['durasi'] ?? 1);
                $placed = false;

                foreach ($this->hari as $hCoba) {
                    $maxH = $this->maxJamMap[$hCoba] ?? 11;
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

                if (!$placed) {
                    $assignedChunks[$gen['blok_id'] ?? ('chunk_' . uniqid())] = $gen;
                }
            }

            $newKromosom[$kId] = $assignedChunks;
        }

        return $newKromosom;
    }

    public function generateBatch(?array $savedState = null, int $batchGenerasi = 15): array
    {
        $startTime = microtime(true);
        $this->evolutionLogs = [];
        $newBestInBatch = false;

        if (empty($savedState)) {
            $this->catatLog('START', 'Memulai inisialisasi populasi penjadwalan (Mode Batch)...', [
                'populasi'     => $this->populasi,
                'max_generasi' => $this->maxGenerasi,
            ]);

            $populasiAwal = $this->inisialisasiPopulasi();
            $fitnessPopulasi = [];

            foreach ($populasiAwal as $kromosom) {
                $kroClean = $this->polishKromosom($kromosom, true, false);
                $fitnessPopulasi[] = [
                    'kromosom' => $kroClean,
                    'fitness'  => $this->hitungFitness($kroClean, false),
                ];
            }

            usort($fitnessPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);

            $generasi = 0;
            $bestKromosom = $fitnessPopulasi[0]['kromosom'] ?? [];
            $bestFitness = $fitnessPopulasi[0]['fitness'] ?? -999999.0;
            $stagnantGenerations = 0;
            $currentMutationRate = $this->mutationRate ?? 0.20;
            $elapsedTotal = 0.0;

            if (!empty($bestKromosom)) {
                [$bestKromosom, $bestFitness] = $this->localSearchHillClimb($bestKromosom, $bestFitness, 40);
                $fitnessPopulasi[0] = ['kromosom' => $bestKromosom, 'fitness' => $bestFitness];
                $newBestInBatch = true;

                $this->catatLog('NEW_BEST', 'Inisialisasi kromosom terbaik awal', [
                    'generasi'     => 0,
                    'fitness_baru' => round($bestFitness, 4),
                ]);
            }
        } else {
            $fitnessPopulasi     = $savedState['fitness_populasi'];
            $generasi            = (int) $savedState['generasi'];
            $bestKromosom        = $savedState['best_kromosom'];
            $bestFitness         = (float) $savedState['best_fitness'];
            $stagnantGenerations = (int) $savedState['stagnant_generations'];
            $currentMutationRate = (float) $savedState['current_mutation_rate'];
            $elapsedTotal        = (float) ($savedState['elapsed_total'] ?? 0);
        }

        $baseMutationRate = 0.20;
        $targetGenerasiBatch = min($this->maxGenerasi, $generasi + $batchGenerasi);
        $isFinished = false;
        $stopReason = '';

        while ($generasi < $targetGenerasiBatch) {
            $batchElapsed = microtime(true) - $startTime;
            if (($elapsedTotal + $batchElapsed) >= $this->maxExecutionSeconds) {
                $isFinished = true;
                $stopReason = 'Mencapai batas waktu maksimal 10 menit.';
                break;
            }

            $this->mutationRate = $currentMutationRate;
            $jumlahElitisme = max(2, (int) ($this->populasi * 0.20));
            $nextGenPopulasi = array_slice($fitnessPopulasi, 0, $jumlahElitisme);
            $sisaPopulasi = $this->populasi - count($nextGenPopulasi);
            $isDeepGen = ($generasi % 6 === 0);
            $foundBetterInGen = false;

            for ($i = 0; $i < $sisaPopulasi; $i++) {
                $parent1 = $this->seleksi($fitnessPopulasi);
                $parent2 = $this->seleksi($fitnessPopulasi);

                $child = $this->crossover($parent1, $parent2);
                $child = $this->mutasi($child);
                $child = $this->polishKromosom($child, $isDeepGen, false);

                $fitChild = $this->hitungFitness($child, false);

                if (!$isDeepGen && $fitChild >= ($bestFitness - 0.02)) {
                    $child = $this->polishKromosom($child, true, false);
                    $fitChild = $this->hitungFitness($child, false);
                }

                $nextGenPopulasi[] = [
                    'kromosom' => $child,
                    'fitness'  => $fitChild,
                ];

                if ($fitChild > $bestFitness) {
                    $detailPerubahan = $this->getPerubahanKromosomDetail($bestKromosom, $child);
                    $bestFitness = $fitChild;
                    $bestKromosom = $child;
                    $foundBetterInGen = true;
                    $newBestInBatch = true;

                    $this->catatLog('NEW_BEST', "Ditemukan jadwal lebih baik pada generasi $generasi", [
                        'generasi'         => $generasi,
                        'fitness_baru'     => round($bestFitness, 4),
                        'detail_perubahan' => $detailPerubahan
                    ]);
                }
            }

            usort($nextGenPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);

            if ($foundBetterInGen) {
                $stagnantGenerations = 0;
            } else {
                $stagnantGenerations++;
            }

            if ($stagnantGenerations > 0 && $stagnantGenerations % 10 === 0) {
                $isSuperStagnant = ($stagnantGenerations >= 20);
                $currentMutationRate = min(0.85, $baseMutationRate * ($isSuperStagnant ? 2.5 : 1.8));

                $this->catatLog('STAGNASI', "Stagnan $stagnantGenerations generasi. Menjalankan guided local search.", [
                    'generasi'      => $generasi,
                    'mutation_rate' => $currentMutationRate
                ]);

                for ($top = 0; $top < min(3, count($nextGenPopulasi)); $top++) {
                    $kroOpt = $this->polishKromosom($nextGenPopulasi[$top]['kromosom'], true, false);
                    $fitOpt = $this->hitungFitness($kroOpt, false);
                    [$kroOpt, $fitOpt] = $this->localSearchHillClimb($kroOpt, $fitOpt, $isSuperStagnant ? 75 : 45);

                    $nextGenPopulasi[$top] = ['kromosom' => $kroOpt, 'fitness' => $fitOpt];
                    if ($fitOpt > $bestFitness) {
                        $bestFitness = $fitOpt;
                        $bestKromosom = $kroOpt;
                        $stagnantGenerations = 0;
                        $newBestInBatch = true;
                    }
                }

                $jumlahImigrant = max(2, (int) ($this->populasi * 0.20));
                $populasiBaruImigrant = $this->inisialisasiPopulasi($jumlahImigrant);
                $popSize = count($nextGenPopulasi);

                for ($imm = 0; $imm < count($populasiBaruImigrant); $imm++) {
                    $targetIndex = $popSize - 1 - $imm;
                    if ($targetIndex >= $jumlahElitisme) {
                        $immKromosom = $this->polishKromosom($populasiBaruImigrant[$imm], false, false);
                        $nextGenPopulasi[$targetIndex] = [
                            'kromosom' => $immKromosom,
                            'fitness'  => $this->hitungFitness($immKromosom, false)
                        ];
                    }
                }

                usort($nextGenPopulasi, fn($a, $b) => $b['fitness'] <=> $a['fitness']);
            } else {
                $currentMutationRate = max($baseMutationRate, $currentMutationRate * 0.90);
            }

            $fitnessPopulasi = $nextGenPopulasi;
            $generasi++;

            if ($bestFitness >= 0.95 || ($bestFitness >= 0.88 && $stagnantGenerations >= 35)) {
                $isFinished = true;
                $stopReason = 'Solusi optimal bebas bentrok telah tercapai.';
                break;
            }
        }

        if ($generasi >= $this->maxGenerasi) {
            $isFinished = true;
            $stopReason = 'Mencapai generasi maksimal.';
        }

        $elapsedTotal = round($elapsedTotal + (microtime(true) - $startTime), 2);

        if ($isFinished) {
            if (!empty($bestKromosom)) {
                $kandidatFinal = $this->polishKromosom($bestKromosom, true, false);
                $fitnessFinal = $this->hitungFitness($kandidatFinal, false);
                [$kandidatFinal, $fitnessFinal] = $this->localSearchHillClimb($kandidatFinal, $fitnessFinal, 60);

                if ($fitnessFinal >= $bestFitness) {
                    $bestKromosom = $kandidatFinal;
                    $bestFitness = $fitnessFinal;
                    $newBestInBatch = true;
                }
            }

            $this->catatLog('FINISH', 'Proses algoritma genetika selesai.', [
                'generasi_terakhir' => $generasi,
                'fitness_terbaik'   => round($bestFitness, 4)
            ]);

            return [
                'is_finished'       => true,
                'stop_reason'       => $stopReason,
                'generasi'          => $generasi,
                'max_generasi'      => $this->maxGenerasi,
                'fitness_terbaik'   => round($bestFitness, 6),
                'elapsed_total'     => $elapsedTotal,
                'new_best_found'    => $newBestInBatch,
                'best_kromosom'     => $bestKromosom,
                'jadwal'            => $this->formatFinalJadwal($bestKromosom),
                'logs'              => $this->evolutionLogs,
                'state'             => null,
            ];
        }

        return [
            'is_finished'       => false,
            'stop_reason'       => null,
            'generasi'          => $generasi,
            'max_generasi'      => $this->maxGenerasi,
            'fitness_terbaik'   => round($bestFitness, 6),
            'elapsed_total'     => $elapsedTotal,
            'new_best_found'    => $newBestInBatch,
            'best_kromosom'     => $newBestInBatch ? $bestKromosom : null,
            'jadwal'            => null,
            'logs'              => $this->evolutionLogs,
            'state'             => [
                'fitness_populasi'      => $fitnessPopulasi,
                'generasi'              => $generasi,
                'best_kromosom'         => $bestKromosom,
                'best_fitness'          => $bestFitness,
                'stagnant_generations'  => $stagnantGenerations,
                'current_mutation_rate' => $currentMutationRate,
                'elapsed_total'         => $elapsedTotal,
            ],
        ];
    }
}
