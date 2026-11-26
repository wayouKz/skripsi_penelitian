import { useState } from "react";

export default function Menu({ menu, setMenu, menus }) {
    const [open, setOpen] = useState(false);

    const activeItem = menus.find((item) => item.value === menu);

    const handleSelect = (value) => {
        setMenu(value);
        setOpen(false); // tutup accordion setelah memilih (mobile)
    };

    return (
        <div className="w-full md:w-52 shrink-0 bg-white border border-gray-200/80 rounded-xl shadow-xs overflow-hidden mt-6">
            {/* Header Accordion (Mobile Only) */}
            <button
                type="button"
                onClick={() => setOpen((prev) => !prev)}
                aria-expanded={open}
                className="md:hidden w-full flex items-center justify-between px-3.5 py-3 text-left"
            >
                <div className="flex flex-col">
                    <span className="text-[10px] font-bold text-gray-400 uppercase tracking-widest">
                        Menu
                    </span>
                    <span className="text-sm font-semibold text-primary-700">
                        {activeItem?.nama_menu ?? "Pilih menu"}
                    </span>
                </div>

                <svg
                    className={`w-4 h-4 text-gray-500 transition-transform duration-200 ${
                        open ? "rotate-180" : ""
                    }`}
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="2"
                    viewBox="0 0 24 24"
                >
                    <path
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        d="M19 9l-7 7-7-7"
                    />
                </svg>
            </button>

            {/* Header Menu (Desktop Only) */}
            <div className="hidden md:block px-3.5 py-2.5 border-b border-gray-100 bg-gray-50/50">
                <h2 className="text-[10px] font-bold text-gray-400 uppercase tracking-widest">
                    Menu
                </h2>
            </div>

            {/* Daftar Menu: collapsible di mobile, selalu tampil di desktop */}
            <div
                className={`grid transition-all duration-200 ease-in-out md:block ${
                    open
                        ? "grid-rows-[1fr] border-t border-gray-100"
                        : "grid-rows-[0fr]"
                } md:border-t-0`}
            >
                <div className="overflow-hidden md:overflow-visible">
                    <div className="p-1.5 md:p-2">
                        <ul className="flex flex-col gap-1">
                            {menus.map((item, index) => {
                                const isActive = menu === item.value;
                                return (
                                    <li key={index}>
                                        <button
                                            onClick={() =>
                                                handleSelect(item.value)
                                            }
                                            type="button"
                                            className={`w-full text-left flex items-center justify-between px-3 py-2 rounded-lg transition-all duration-200 ease-in-out whitespace-nowrap ${
                                                isActive
                                                    ? "bg-primary-50 text-primary-700 font-semibold shadow-xs ring-1 ring-primary-500/20"
                                                    : "text-gray-900 hover:bg-primary-50 hover:text-primary-900"
                                            }`}
                                        >
                                            <span className="text-xs">
                                                {item.nama_menu}
                                            </span>

                                            {isActive && (
                                                <span className="w-1.5 h-1.5 rounded-full bg-primary-600 shadow-xs"></span>
                                            )}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    );
}
