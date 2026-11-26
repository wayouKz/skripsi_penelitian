import { useEffect } from "react";
import DangerButton from "./DangerButton";

/**
 * Offcanvas responsif
 * - Mobile  (< md): bottom sheet, naik dari bawah, lebar penuh
 * - Desktop (>= md): offcanvas dari sisi kiri/kanan (prop `position`)
 *
 * `width` diambil dari props dan berlaku di desktop (di mobile selalu lebar penuh).
 * Tulis seperti biasa tanpa awalan: "w-80", "w-96", "w-[480px]"
 */
export default function Offcanvas({
    open,
    onClose,
    title = "Menu",
    children,
    position = "right",
    width = "w-80",
    icon,
    staticBackdrop = false,
    closeOnEsc = true,
    showBackdrop = true,
    bodyClassName = "overflow-y-auto p-4",
}) {
    useEffect(() => {
        if (!closeOnEsc) return;

        const handleEsc = (e) => {
            if (e.key === "Escape" && open) {
                onClose();
            }
        };

        window.addEventListener("keydown", handleEsc);
        return () => window.removeEventListener("keydown", handleEsc);
    }, [closeOnEsc, open, onClose]);

    // Kunci scroll halaman saat terbuka
    useEffect(() => {
        if (!open) return;
        const prev = document.body.style.overflow;
        document.body.style.overflow = "hidden";
        return () => {
            document.body.style.overflow = prev;
        };
    }, [open]);

    const handleBackdropClick = () => {
        if (staticBackdrop) return;
        onClose();
    };

    const isRight = position === "right";

    return (
        <>
            {/* BACKDROP */}
            {showBackdrop && (
                <div
                    onClick={handleBackdropClick}
                    aria-hidden="true"
                    className={`fixed inset-0 z-40 bg-black/40 backdrop-blur-xs transition-all duration-300 ${
                        open ? "visible opacity-100" : "invisible opacity-0"
                    }`}
                />
            )}

            {/* PANEL */}
            <div
                role="dialog"
                aria-modal="true"
                aria-hidden={!open}
                className={`fixed z-50 flex flex-col bg-white shadow-xl transition-all duration-300
                    inset-x-0 bottom-0 h-[85dvh] max-md:w-full rounded-t-2xl
                    md:inset-x-auto md:bottom-auto md:top-0 md:h-screen md:rounded-none ${width}
                    ${isRight ? "md:right-0" : "md:left-0"}
                    ${
                        open
                            ? "visible translate-y-0 md:translate-x-0"
                            : `invisible translate-y-full md:translate-y-0 ${
                                  isRight
                                      ? "md:translate-x-full"
                                      : "md:-translate-x-full"
                              }`
                    }
                `}
            >
                {/* HANDLE (mobile only) */}
                <div className="flex justify-center pt-2 md:hidden">
                    <span className="h-1 w-10 rounded-full bg-gray-300" />
                </div>

                {/* HEADER */}
                <div className="flex shrink-0 items-center justify-between border-b border-gray-100 px-4 py-3">
                    <h2 className="text-sm font-semibold text-primary-800 flex items-center gap-1.5 truncate">
                        {icon} <span className="truncate">{title}</span>
                    </h2>

                    {/* CLOSE BUTTON */}
                    <DangerButton
                        onClick={onClose}
                        className="flex h-7 w-7 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-100 p-0"
                    >
                        <i className="fa fa-times text-xs"></i>
                    </DangerButton>
                </div>

                {/* BODY */}
                <div className={`min-h-0 flex-1 ${bodyClassName}`}>
                    {children}
                </div>
            </div>
        </>
    );
}
