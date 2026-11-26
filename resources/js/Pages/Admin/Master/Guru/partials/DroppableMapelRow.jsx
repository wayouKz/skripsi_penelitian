import React from "react";
import GuruChip from "./GuruChip";
import { useDroppable } from "@dnd-kit/core";

function DroppableMapelRow({
    mapel,
    index,
    kelasList,
    removeGuru,
    handleGuruDataChange,
}) {
    const { setNodeRef, isOver } = useDroppable({ id: String(mapel.id) });

    // Mengumpulkan ID Kelas yang sudah terpakai di mata pelajaran ini
    const takenKelasIds = mapel.guru
        .map((g) => String(g.kelas_id))
        .filter((id) => id !== "");

    return (
        // Mobile: block (nama mapel di atas, zona drop di bawah)
        // Desktop: kembali jadi baris tabel dua kolom
        <tr
            className={`block transition-colors md:table-row ${isOver ? "bg-primary-50/40" : "hover:bg-gray-50/50"}`}
        >
            <td className="block w-full px-3 pb-1 pt-3 align-top md:table-cell md:w-56 md:px-5 md:py-3.5">
                <div className="flex items-start gap-2.5">
                    <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded bg-gray-100 text-[10px] text-gray-500">
                        {index + 1}
                    </span>
                    <span className="min-w-0 break-words text-sm font-medium text-gray-800">
                        {mapel.mapel || mapel.nama_mapel}
                    </span>
                </div>
            </td>
            <td className="block px-3 pb-3 pt-1 md:table-cell md:px-5 md:py-3">
                <div
                    ref={setNodeRef}
                    className={`flex min-h-[56px] flex-col items-stretch gap-2 rounded-lg border-2 px-2 py-2 transition-all md:min-h-[48px] md:flex-row md:flex-wrap md:items-center md:px-2.5 ${isOver ? "border-dashed border-primary-400 bg-primary-50" : "border-transparent max-md:border-dashed max-md:border-gray-200"}`}
                >
                    {mapel.guru.map((guru) => (
                        <GuruChip
                            key={guru.unique_id}
                            guru={guru}
                            mapelId={mapel.id}
                            kelasList={kelasList}
                            takenKelasIds={takenKelasIds}
                            onRemove={removeGuru}
                            onChangeData={handleGuruDataChange}
                        />
                    ))}
                    {mapel.guru.length === 0 && (
                        <p
                            className={`w-full py-2 text-center text-xs ${isOver ? "font-medium text-primary-500" : "text-gray-400"}`}
                        >
                            {isOver
                                ? "↓ Lepaskan di sini"
                                : "Tarik guru ke sini"}
                        </p>
                    )}
                </div>
            </td>
        </tr>
    );
}

// Gunakan React.memo dengan fungsi pembanding agar baris lain tidak ikut re-render
export default React.memo(DroppableMapelRow, (prevProps, nextProps) => {
    return (
        prevProps.mapel === nextProps.mapel &&
        prevProps.index === nextProps.index &&
        prevProps.kelasList === nextProps.kelasList
    );
});

/* ================================================================== */
/* TAMBAHAN: Filter mapel (khusus mobile)                              */
/* ================================================================== */
export function MapelFilter({ value, onChange }) {
    return (
        <tr className="block border-b border-gray-100 bg-white md:hidden">
            <td colSpan={2} className="block px-3 py-2">
                <div className="relative">
                    <input
                        type="search"
                        value={value}
                        onChange={(e) => onChange(e.target.value)}
                        placeholder="Cari mata pelajaran..."
                        className="w-full rounded-lg border border-gray-200 bg-gray-50 py-2 pl-3 pr-8 text-sm text-gray-800 placeholder:text-gray-400 focus:border-primary-400 focus:outline-none focus:ring-1 focus:ring-primary-400"
                    />
                    {value && (
                        <button
                            type="button"
                            onClick={() => onChange("")}
                            className="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                            aria-label="Hapus pencarian"
                        >
                            ✕
                        </button>
                    )}
                </div>
            </td>
        </tr>
    );
}

const MemoRow = React.memo(DroppableMapelRow, (prevProps, nextProps) => {
    return (
        prevProps.mapel === nextProps.mapel &&
        prevProps.index === nextProps.index &&
        prevProps.kelasList === nextProps.kelasList
    );
});

// Hanya mengembalikan <tr>, jadi taruh DI DALAM <tbody> yang sudah ada
export function MapelTable({
    mapelList,
    kelasList,
    removeGuru,
    handleGuruDataChange,
}) {
    const [mapelFilter, setMapelFilter] = React.useState("");

    const filteredMapel = React.useMemo(() => {
        const q = mapelFilter.trim().toLowerCase();
        const withIndex = mapelList.map((m, i) => ({ m, i }));
        if (!q) return withIndex;
        return withIndex.filter(({ m }) =>
            (m.mapel || m.nama_mapel || "").toLowerCase().includes(q),
        );
    }, [mapelList, mapelFilter]);

    return (
        <>
            <MapelFilter value={mapelFilter} onChange={setMapelFilter} />

            {filteredMapel.map(({ m, i }) => (
                <MemoRow
                    key={m.id}
                    mapel={m}
                    index={i}
                    kelasList={kelasList}
                    removeGuru={removeGuru}
                    handleGuruDataChange={handleGuruDataChange}
                />
            ))}

            {filteredMapel.length === 0 && (
                <tr className="block md:table-row">
                    <td
                        colSpan={2}
                        className="block px-3 py-6 text-center text-sm text-gray-400 md:table-cell"
                    >
                        Mapel tidak ditemukan
                    </td>
                </tr>
            )}
        </>
    );
}
