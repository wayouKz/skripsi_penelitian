import { useState, useEffect } from "react";
import Modal from "./Modal";

// Perangkat yang umumnya tidak bisa menampilkan PDF di dalam <iframe>
// (iOS/iPadOS Safari & Android). Dicek lewat perangkat, bukan lebar layar,
// karena tablet lebar pun tetap gagal menampilkan PDF di iframe.
function useCannotEmbedPdf() {
    const [cannotEmbed, setCannotEmbed] = useState(false);

    useEffect(() => {
        if (typeof navigator === "undefined") return;

        const ua = navigator.userAgent || "";
        const isIOS = /iPhone|iPad|iPod/i.test(ua);
        const isAndroid = /Android/i.test(ua);
        // iPadOS 13+ mengaku sebagai Mac, bedakan lewat layar sentuh
        const isIPadOS =
            navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1;

        setCannotEmbed(isIOS || isAndroid || isIPadOS);
    }, []);

    return cannotEmbed;
}

export default function ModalPdf({ isOpen, onClose, pdfUrl, title }) {
    const [isLoading, setIsLoading] = useState(true);
    const detectedCannotEmbed = useCannotEmbedPdf();
    // Pengguna bisa memaksa pratinjau jika deteksi perangkat keliru
    const [forceEmbed, setForceEmbed] = useState(false);
    const cannotEmbed = detectedCannotEmbed && !forceEmbed;

    useEffect(() => {
        if (isOpen) {
            setIsLoading(true);
        }
    }, [isOpen, pdfUrl]);

    return (
        <Modal show={isOpen} onClose={onClose} maxWidth="2xl">
            <div
                className={`flex flex-col w-full p-3 bg-white rounded-lg ${
                    cannotEmbed ? "" : "h-[75vh]"
                }`}
            >
                {/* Header Modal */}
                <div className="flex items-center justify-between pb-2 border-b border-gray-200">
                    <h4 className="text-xs font-bold text-gray-800 flex items-center truncate">
                        <i className="fas fa-print text-red-500 mr-2 text-lg"></i>
                        <span className="truncate">
                            {title || "Dokumen PDF"}
                        </span>
                    </h4>

                    <div className="flex items-center gap-2 flex-shrink-0">
                        {pdfUrl && !cannotEmbed && (
                            <a
                                href={pdfUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="text-xs font-medium text-primary-600 hover:text-primary-800 bg-primary-50 hover:bg-primary-100 px-2.5 py-1 rounded-md transition-colors flex items-center gap-1"
                                title="Buka di tab baru"
                            >
                                <i className="fas fa-external-link-alt text-[10px]"></i>
                            </a>
                        )}

                        <button
                            onClick={onClose}
                            className="text-gray-400 hover:text-gray-600 bg-gray-100 hover:bg-gray-200 p-1.5 rounded-full transition-colors"
                            aria-label="Tutup"
                        >
                            <i className="fas fa-times text-sm"></i>
                        </button>
                    </div>
                </div>

                {/* Body */}
                {!pdfUrl ? (
                    <div className="flex-1 flex items-center justify-center py-10 text-gray-500 text-sm">
                        <p>File PDF tidak tersedia.</p>
                    </div>
                ) : cannotEmbed ? (
                    /* MOBILE: iframe tidak andal, arahkan ke viewer bawaan browser */
                    <div className="mt-3 flex flex-col items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-8 text-center">
                        <i className="fa fa-file-pdf text-4xl text-red-500"></i>
                        <div>
                            <p className="text-xs font-semibold text-gray-800">
                                PDF siap dibuka
                            </p>
                            <p className="mt-1 text-[11px] text-gray-500">
                                Pratinjau di dalam halaman tidak didukung di
                                perangkat ini. Buka PDF di tab baru untuk
                                melihat, mencetak, atau menyimpannya.
                            </p>
                        </div>

                        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                            <a
                                href={pdfUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="flex items-center justify-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-xs font-bold text-white transition-colors hover:bg-red-700"
                            >
                                <i className="fas fa-external-link-alt text-[10px]"></i>
                                Buka PDF
                            </a>
                            <button
                                type="button"
                                onClick={() => {
                                    setIsLoading(true);
                                    setForceEmbed(true);
                                }}
                                className="rounded-lg border border-gray-200 bg-white px-4 py-2 text-xs font-semibold text-gray-600 transition-colors hover:bg-gray-100"
                            >
                                Coba pratinjau
                            </button>
                            <button
                                type="button"
                                onClick={onClose}
                                className="rounded-lg border border-gray-200 bg-white px-4 py-2 text-xs font-semibold text-gray-600 transition-colors hover:bg-gray-100"
                            >
                                Tutup
                            </button>
                        </div>
                    </div>
                ) : (
                    /* DESKTOP: tampilkan lewat iframe */
                    <div className="flex-1 w-full h-full mt-3 bg-gray-100 rounded-lg overflow-hidden border border-gray-200 relative">
                        {isLoading && (
                            <div className="absolute inset-0 flex items-center justify-center bg-white/80 z-10 backdrop-blur-xs">
                                <div className="flex flex-col items-center gap-1.5">
                                    <div className="w-6 h-6 border-3 border-primary-500 border-t-transparent rounded-full animate-spin"></div>
                                    <p className="text-xs text-primary-600 font-medium">
                                        <i className="fa fa-spinner animate-spin"></i>{" "}
                                        Memuat PDF...
                                    </p>
                                </div>
                            </div>
                        )}

                        <iframe
                            src={`${pdfUrl}#view=FitH`}
                            title={title || "PDF Viewer"}
                            className="w-full h-full border-0"
                            onLoad={() => setIsLoading(false)}
                        ></iframe>
                    </div>
                )}
            </div>
        </Modal>
    );
}
