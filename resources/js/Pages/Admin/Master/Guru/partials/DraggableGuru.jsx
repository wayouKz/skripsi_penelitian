import React from "react";
import Avatar from "./Avatar";
import { useDraggable } from "@dnd-kit/core";

function DraggableGuru({ guru }) {
    const { attributes, listeners, setNodeRef, isDragging } = useDraggable({
        id: guru.value,
        data: guru,
    });

    return (
        <div
            ref={setNodeRef}
            {...listeners}
            {...attributes}
            title={guru.label}
            // min-w-0: wajib agar `truncate` bekerja di dalam grid 2 kolom (mobile)
            // touch-manipulation + callout none: cegah zoom ganda / menu salin
            // saat menahan jari di iOS, sehingga long-press langsung jadi drag
            className={`flex min-w-0 touch-manipulation items-center gap-2 rounded-lg border px-2 py-2 cursor-grab transition-all select-none [-webkit-touch-callout:none] md:gap-2.5 md:px-3 md:py-2.5
                ${isDragging ? "opacity-40 bg-gray-50" : "bg-white hover:border-primary-300 hover:bg-primary-50/30"}`}
        >
            <span className="shrink-0">
                <Avatar name={guru.label} size="sm" color="primary" />
            </span>
            <div className="min-w-0 flex-1">
                <p className="truncate text-xs font-medium text-gray-800 md:text-sm">
                    {guru.label}
                </p>
            </div>
        </div>
    );
}

// Gunakan React.memo agar tidak ikut re-render saat state tabel/parent berubah
export default React.memo(DraggableGuru);
