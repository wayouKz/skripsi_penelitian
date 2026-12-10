import React, { useRef, useState } from "react";
import Select from "react-select";
import ProsesViewJadwal from "./component/ProsesViewJadwal";
import { AlertCircle, Library, Play, Search, Sun } from "lucide-react";
import SlotWaktu from "./grid/SlotWaktu";
import AppSelect from "@/Components/AppSelect";

export default function Configurasi({
    tahunAjaranList,
    selectedTahunAjaran,
    setSelectedTahunAjaran,
    selectedNamaTahunAjaran,
    setSelectedNamaTahunAjaran,
    selectedPrioritas,
    setSelectedPrioritas,
    searchQuery,
    setSearchQuery,
    listMapelGuru,
    historyJadwal,
    progress,
    setProgress,
    setIsGenerating,
    isGenerating,
    setActiveTab,
    activeTab,
    setGeneration,
    setFitness,
    setLogs,
    fetchDataAwal,
    openView,
    setOpenView,
    setNewKromosom,
    newKromosom,
}) {
    const [pop, setpop] = useState(50);
    const [gen, setgen] = useState(500);
    const [selectedMapelFilter, setSelectedMapelFilter] = useState(null);
    const isCancelledRef = useRef(false);

    const daftarHari = ["Senin", "Selasa", "Rabu", "Kamis", "Jumat"];

    const defaultSlots = [];
    const [slotsPerHari, setSlotsPerHari] = useState(() => {
        const initialState = {};
        daftarHari.forEach((hari) => {
            initialState[hari] = [...defaultSlots];
        });
        return initialState;
    });
    const [liveLogs, setLiveLogs] = useState([]);

    const togglePrioritasKelas = (mapel_id, nip, guru_id, kelas_id) => {
        const key = `${mapel_id}_${nip}_${guru_id}_${kelas_id}`;

        if (selectedPrioritas.includes(key)) {
            setSelectedPrioritas(
                selectedPrioritas.filter((item) => item !== key),
            );
        } else {
            setSelectedPrioritas([...selectedPrioritas, key]);
        }
    };

    const handlePilihMapel = (mapelId) => {
        if (selectedMapelFilter === mapelId) {
            setSelectedMapelFilter(null);
        } else {
            setSelectedMapelFilter(mapelId);
        }
    };

    const displayData = listMapelGuru
        .filter((mapel) => mapel.guru && mapel.guru.length > 0)
        .filter((mapel) => {
            return selectedMapelFilter
                ? mapel.id === selectedMapelFilter
                : true;
        })
        .map((mapel) => {
            const mapGuru = new Map();
            mapel.guru.forEach((g) => {
                if (!mapGuru.has(g.guru_id)) {
                    mapGuru.set(g.guru_id, {
                        ...g,
                        detail_kelas: g.kelas_id
                            ? [
                                  {
                                      kelas_id: g.kelas_id,
                                      nama_kelas: g.nama_kelas,
                                      beban_jam: Number(g.beban_jam) || 0,
                                  },
                              ]
                            : [],
                        total_jam: Number(g.beban_jam) || 0,
                    });
                } else {
                    const existing = mapGuru.get(g.guru_id);
                    if (
                        g.kelas_id &&
                        !existing.detail_kelas.find(
                            (k) => k.kelas_id === g.kelas_id,
                        )
                    ) {
                        existing.detail_kelas.push({
                            kelas_id: g.kelas_id,
                            nama_kelas: g.nama_kelas,
                            beban_jam: Number(g.beban_jam) || 0,
                        });
                    }
                    existing.total_jam += Number(g.beban_jam) || 0;
                }
            });

            const uniqueGuru = Array.from(mapGuru.values());

            const filteredGuru = uniqueGuru.filter(
                (g) =>
                    g.nama?.toLowerCase().includes(searchQuery.toLowerCase()) ||
                    g.nip?.includes(searchQuery) ||
                    g.detail_kelas.some((k) =>
                        k.nama_kelas
                            ?.toLowerCase()
                            .includes(searchQuery.toLowerCase()),
                    ) ||
                    mapel.mapel
                        ?.toLowerCase()
                        .includes(searchQuery.toLowerCase()),
            );

            return { ...mapel, guru: filteredGuru };
        })
        .filter((mapel) => mapel.guru.length > 0);

    const mapelList = listMapelGuru.filter(
        (mapel) => mapel.guru && mapel.guru.length > 0,
    );

    const handleStartGA = async () => {
        if (!selectedTahunAjaran) {
            alert("Harap pilih Tahun Ajaran terlebih dahulu sebelum memulai!");
            return;
        }

        const semuaSlotKosong = Object.values(slotsPerHari).every(
            (slots) => !slots || slots.length === 0,
        );
        if (semuaSlotKosong) {
            alert("Sesi waktu belajar tidak boleh kosong!");
            return;
        }

        const formatPrioritas = selectedPrioritas.map((item) => {
            const [mapel, nip, guru_id, kelas_id] = item.split("_");
            return {
                nip: nip,
                kelas_id: Number(kelas_id),
                mapel_id: Number(mapel),
                guru_id: Number(guru_id),
                hari: selectedHari[item]?.value || null,
            };
        });

        const initialPayload = {
            tahun_ajaran_id: Number(selectedTahunAjaran),
            prioritas_pagi: formatPrioritas,
            populasi: pop,
            max_generasi: gen,
            slot_waktu: slotsPerHari,
            batch_size: 5, // Jalankan 15 generasi per batch HTTP request
        };

        isCancelledRef.current = false;
        setProgress(0);
        setGeneration(0);
        setFitness(0);
        setLiveLogs([]);
        setLogs([
            "[Sistem] Menghubungkan ke server dan menginisialisasi populasi awal...",
        ]);
        setIsGenerating(true);
        setOpenView(true);

        const csrfToken = document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute("content");

        let currentBatchId = null;
        let isFinished = false;

        try {
            while (!isFinished && !isCancelledRef.current) {
                // Batch pertama kirim full payload; batch berikutnya cukup kirim batch_id
                const requestBody = currentBatchId
                    ? { batch_id: currentBatchId, batch_size: 5 }
                    : initialPayload;

                const response = await fetch(
                    route("master.generate-jadwal.store"),
                    {
                        method: "POST",
                        headers: {
                            "Content-Type": "application/json",
                            Accept: "application/json",
                            "X-CSRF-TOKEN": csrfToken,
                        },
                        credentials: "same-origin",
                        body: JSON.stringify(requestBody),
                    },
                );

                const parsedData = await response.json();

                if (!response.ok || parsedData.type === "error") {
                    throw new Error(
                        parsedData.message ||
                            `HTTP error! status: ${response.status}`,
                    );
                }

                currentBatchId = parsedData.batch_id;

                // 1. Update kromosom jika ada rekor baru di batch ini atau saat selesai
                const kromosomBaru =
                    parsedData.kromosom || parsedData.best_kromosom;
                if (kromosomBaru && Object.keys(kromosomBaru).length > 0) {
                    setNewKromosom(kromosomBaru);
                }

                // 2. Tangkap log evolusi dari batch ini
                if (
                    Array.isArray(parsedData.logs) &&
                    parsedData.logs.length > 0
                ) {
                    setLiveLogs((prevLogs) => [
                        ...prevLogs,
                        ...parsedData.logs,
                    ]);
                }

                // 3. Tangkap progress atau selesai
                if (parsedData.type === "progress") {
                    const maxGen = parsedData.max_generation || gen;
                    setGeneration(parsedData.generation);

                    if (parsedData.fitness !== undefined) {
                        setFitness(Number(parsedData.fitness).toFixed(3));
                    }

                    setProgress(
                        Math.min(
                            Math.round((parsedData.generation / maxGen) * 100),
                            98,
                        ),
                    );

                    if (parsedData.message) {
                        setLogs((prev) =>
                            [parsedData.message, ...prev].slice(0, 5),
                        );
                    }
                } else if (parsedData.type === "done") {
                    isFinished = true;
                    setProgress(100);
                    setGeneration(parsedData.generation ?? gen);

                    if (parsedData.fitness !== undefined) {
                        setFitness(Number(parsedData.fitness).toFixed(3));
                    }

                    if (parsedData.message) {
                        setLogs((prev) =>
                            [parsedData.message, ...prev].slice(0, 5),
                        );
                    }

                    setIsGenerating(false);
                    setTimeout(() => setActiveTab("hasil"), 1500);
                    fetchDataAwal();
                }
            }
        } catch (err) {
            setLogs((prev) =>
                [
                    `[Error Server] Terjadi kegagalan: ${err.message}`,
                    ...prev,
                ].slice(0, 5),
            );
            setIsGenerating(false);
        }
    };

    const customSelectStyles = {
        control: (base, state) => ({
            ...base,
            backgroundColor: state.isDisabled ? "#F3F4F6" : "#FFFFFF",
            borderColor: state.isFocused ? "#10B981" : "#E5E7EB",
            borderRadius: "0.5rem",
            padding: "0.05rem 0.1rem",
            minHeight: "32px",
            boxShadow: state.isFocused
                ? "0 0 0 3px rgba(16, 185, 129, 0.15)"
                : "none",
            cursor: state.isDisabled ? "not-allowed" : "pointer",
            "&:hover": {
                borderColor: state.isDisabled ? "#E5E7EB" : "#10B981",
            },
        }),
        valueContainer: (base) => ({
            ...base,
            padding: "0px 6px",
        }),
        placeholder: (base) => ({
            ...base,
            color: "#9CA3AF",
            fontSize: "11px",
            fontWeight: "normal",
        }),
        singleValue: (base) => ({
            ...base,
            color: "#1F2937",
            fontSize: "11px",
            fontWeight: "600",
        }),
        option: (base, state) => ({
            ...base,
            backgroundColor: state.isSelected
                ? "#10B981"
                : state.isFocused
                  ? "#ECFDF5"
                  : "white",
            color: state.isSelected ? "white" : "#1F2937",
            fontSize: "11px",
            fontWeight: "500",
            cursor: "pointer",
        }),
        menuPortal: (base) => ({
            ...base,
            zIndex: 9999,
        }),
    };

    const hari = [
        { label: "Senin", value: "Senin" },
        { label: "Selasa", value: "Selasa" },
        { label: "Rabu", value: "Rabu" },
        { label: "Kamis", value: "Kamis" },
        { label: "Jumat", value: "Jumat" },
    ];
    const [selectedHari, setSelectedHari] = useState({});

    const handleChangeHari = (keyPrioritas, value) => {
        setSelectedHari((prev) => ({
            ...prev,
            [keyPrioritas]: value,
        }));
    };

    return (
        <>
            <div className="space-y-4 animate-in fade-in slide-in-from-bottom-4 duration-500">
                {selectedTahunAjaran && historyJadwal?.length > 0 && (
                    <div className="flex items-center gap-2.5 p-3 bg-amber-50 border border-amber-200 rounded-xl shadow-sm">
                        <div className="p-1.5 bg-amber-100 rounded-lg shrink-0">
                            <AlertCircle size={16} className="text-amber-600" />
                        </div>
                        <p className="text-xs text-amber-800 font-medium">
                            <strong className="font-bold">Perhatian:</strong>{" "}
                            Tahun ajaran ini sudah memiliki jadwal aktif.
                            Menggenerate ulang akan menimpa jadwal sebelumnya.
                        </p>
                    </div>
                )}

                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <div className="space-y-4">
                        <div className="bg-white p-4 rounded-xl border border-gray-200 shadow-sm">
                            <SlotWaktu
                                daftarHari={daftarHari}
                                slotsPerHari={slotsPerHari}
                                setSlotsPerHari={setSlotsPerHari}
                            />
                        </div>
                    </div>

                    <div className="lg:col-span-2 bg-white p-4 rounded-xl border border-gray-200 shadow-sm flex flex-col">
                        <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 mb-3 border-b border-gray-100 pb-3">
                            <div className="flex items-center gap-2.5">
                                <div className="p-1.5 bg-amber-50 rounded-lg shrink-0">
                                    <Sun size={16} className="text-amber-500" />
                                </div>
                                <div>
                                    <h4 className="text-xs font-bold text-gray-800 uppercase tracking-wider">
                                        Prioritas Pagi
                                    </h4>
                                    <p className="text-[10px] text-gray-500">
                                        Pilih mata pelajaran & kelas yang
                                        diutamakan pagi hari.
                                    </p>
                                </div>
                            </div>
                            <span className="text-[10px] font-black tracking-wider bg-primary-100 text-primary-700 px-2.5 py-1 rounded-lg border border-primary-200 shrink-0">
                                {selectedPrioritas?.length || 0} KELAS DIPILIH
                            </span>
                        </div>

                        <div className="relative mb-3 flex-shrink-0">
                            <Search
                                className="absolute left-3 top-2.5 text-gray-400"
                                size={14}
                            />
                            <input
                                type="text"
                                placeholder="Cari Mata Pelajaran, Kelas, atau Guru..."
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                className="w-full pl-9 pr-3 py-2 text-xs rounded-xl border-gray-300 focus:ring-2 focus:ring-primary-500 bg-gray-50 font-medium placeholder:text-gray-400"
                            />

                            <div className="w-full flex items-center gap-2 mt-2">
                                <div className="flex-grow">
                                    <Select
                                        value={
                                            mapelList
                                                ?.map((m) => ({
                                                    value: m.id,
                                                    label: m.mapel,
                                                }))
                                                .find(
                                                    (opt) =>
                                                        opt.value ===
                                                        selectedMapelFilter,
                                                ) || null
                                        }
                                        onChange={(selectedOption) =>
                                            handlePilihMapel(
                                                selectedOption?.value || "",
                                            )
                                        }
                                        options={
                                            mapelList?.map((m) => ({
                                                value: m.id,
                                                label: m.mapel,
                                            })) || []
                                        }
                                        styles={customSelectStyles}
                                        placeholder="[Pilih Mata Pelajaran]"
                                        isClearable
                                    />
                                </div>
                                {selectedMapelFilter && (
                                    <button
                                        type="button"
                                        onClick={() => handlePilihMapel("")}
                                        className="px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-xl text-xs font-semibold transition-all flex-shrink-0"
                                    >
                                        <i className="fa-solid fa-arrow-rotate-left"></i>
                                    </button>
                                )}
                            </div>
                        </div>

                        <div className="flex-1 overflow-y-auto bg-gray-50/50 p-2 space-y-3 rounded-xl border border-gray-100 custom-scrollbar max-h-[500px]">
                            {displayData.length === 0 ? (
                                <div className="flex flex-col items-center justify-center h-full text-center p-4">
                                    <div className="w-10 h-10 bg-gray-100 rounded-full flex items-center justify-center mb-2">
                                        <Search
                                            className="text-gray-300"
                                            size={20}
                                        />
                                    </div>
                                    <p className="text-xs font-bold text-gray-500">
                                        Data tidak ditemukan
                                    </p>
                                    <p className="text-[10px] text-gray-400 mt-0.5">
                                        Sistem belum memuat data atau pencarian
                                        tidak cocok.
                                    </p>
                                </div>
                            ) : (
                                displayData.map((mapelObj) => (
                                    <div
                                        key={mapelObj.id}
                                        className="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden mb-3"
                                    >
                                        <div className="flex items-center gap-2 bg-primary-50/80 px-3 py-2 border-b border-primary-100">
                                            <Library
                                                size={14}
                                                className="text-white"
                                            />
                                            <span className="text-[11px] font-black text-white uppercase tracking-wider">
                                                {mapelObj.mapel}
                                            </span>
                                        </div>
                                        <div className="divide-y divide-gray-50">
                                            {mapelObj.guru.map((guru) => (
                                                <div
                                                    key={guru.nip}
                                                    className="flex flex-col p-3 hover:bg-gray-50 transition-colors"
                                                >
                                                    <div className="flex flex-col mb-2">
                                                        <span className="font-bold text-xs text-gray-800">
                                                            {guru.nama}
                                                        </span>
                                                        <span className="text-[10px] font-medium text-gray-400">
                                                            NIP: {guru.nip} •
                                                            Total:{" "}
                                                            {guru.total_jam} Jam
                                                        </span>
                                                    </div>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {guru.detail_kelas.map(
                                                            (kelas) => {
                                                                const mapelIdentifier =
                                                                    mapelObj.id;
                                                                const keyPrioritas = `${mapelIdentifier}_${guru.nip}_${guru.guru_id}_${kelas.kelas_id}`;

                                                                const isChecked =
                                                                    selectedPrioritas?.includes(
                                                                        keyPrioritas,
                                                                    );

                                                                return (
                                                                    <div
                                                                        key={
                                                                            keyPrioritas
                                                                        }
                                                                        className={`flex items-center gap-1.5 px-2 py-1 rounded-lg border text-[11px] transition-all ${
                                                                            isChecked
                                                                                ? "bg-primary-100 border-primary-300 text-primary-800 font-bold shadow-sm"
                                                                                : "bg-white border-gray-200 text-gray-600 hover:border-primary-300 hover:bg-primary-50/30"
                                                                        }`}
                                                                    >
                                                                        <label className="flex items-center gap-1.5 cursor-pointer">
                                                                            <input
                                                                                type="checkbox"
                                                                                className="w-3 h-3 text-primary-600 border-gray-300 rounded focus:ring-primary-500 cursor-pointer"
                                                                                checked={
                                                                                    isChecked ||
                                                                                    false
                                                                                }
                                                                                onChange={() =>
                                                                                    togglePrioritasKelas(
                                                                                        mapelObj.id,
                                                                                        guru.nip,
                                                                                        guru.guru_id,
                                                                                        kelas.kelas_id,
                                                                                    )
                                                                                }
                                                                            />
                                                                            <span>
                                                                                Kelas{" "}
                                                                                {
                                                                                    kelas.nama_kelas
                                                                                }{" "}
                                                                                <span className="opacity-60 text-[10px]">
                                                                                    (
                                                                                    {
                                                                                        kelas.beban_jam
                                                                                    }
                                                                                    j)
                                                                                </span>
                                                                            </span>
                                                                        </label>

                                                                        {isChecked && (
                                                                            <div
                                                                                className="ml-1 min-w-[110px]"
                                                                                onClick={(
                                                                                    e,
                                                                                ) =>
                                                                                    e.stopPropagation()
                                                                                }
                                                                            >
                                                                                <AppSelect
                                                                                    menuPortalTarget={
                                                                                        document.body
                                                                                    }
                                                                                    value={
                                                                                        selectedHari?.[
                                                                                            keyPrioritas
                                                                                        ] ||
                                                                                        null
                                                                                    }
                                                                                    onChange={(
                                                                                        selectedOption,
                                                                                    ) =>
                                                                                        handleChangeHari(
                                                                                            keyPrioritas,
                                                                                            selectedOption,
                                                                                        )
                                                                                    }
                                                                                    options={
                                                                                        hari
                                                                                    }
                                                                                    placeholder="[Pilih Hari]"
                                                                                    styles={
                                                                                        customSelectStyles
                                                                                    }
                                                                                />
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                );
                                                            },
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>
                        <div className="flex justify-end pt-4 border-t border-gray-100 mt-3">
                            <button
                                onClick={handleStartGA}
                                disabled={
                                    isGenerating ||
                                    listMapelGuru.length === 0 ||
                                    !selectedTahunAjaran
                                }
                                className={`flex items-center gap-1.5 font-black px-4 py-2 rounded-xl transition-all duration-300 text-xs shadow-sm ${
                                    isGenerating ||
                                    listMapelGuru.length === 0 ||
                                    !selectedTahunAjaran
                                        ? "bg-gray-200 text-gray-400 cursor-not-allowed shadow-none"
                                        : "bg-primary-600 hover:bg-primary-700 hover:-translate-y-0.5 hover:shadow-primary-200 text-white cursor-pointer"
                                }`}
                            >
                                <Play size={14} fill="currentColor" />
                                {isGenerating
                                    ? "SEDANG MEMPROSES..."
                                    : "MULAI PROSES ALGORITMA"}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <ProsesViewJadwal
                newKromosom={newKromosom}
                openView={openView}
                setOpenView={setOpenView}
                progress={progress}
                setActiveTab={setActiveTab}
                liveLogs={liveLogs}
            />
        </>
    );
}
