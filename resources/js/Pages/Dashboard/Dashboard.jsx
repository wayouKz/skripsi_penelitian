import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { useState } from "react";
import { usePage } from "@inertiajs/react";
import GuruDashboard from "./Page/GuruDashboard";
import SuperAdmin from "./Page/SuperAdmin";

export default function Dashboard() {
    function HeroSection({ user, tglStr, peran }) {
        return (
            <div className="relative bg-gradient-to-r from-primary-700 to-primary-900 rounded-2xl p-6 md:p-8 text-white overflow-hidden shadow-xl">
                <div className="absolute top-0 right-0 w-64 h-64 bg-white/5 rounded-full -mr-16 -mt-16 pointer-events-none" />

                <div className="relative flex flex-col md:flex-row justify-between items-start md:items-end gap-6 z-10">
                    <div>
                        <p className="text-white text-sm md:text-base font-medium mb-2 tracking-wide uppercase">
                            Selamat datang kembali 👋
                        </p>

                        <h1 className="text-3xl md:text-2xl font-extrabold mb-4 tracking-tight">
                            {user?.name || "-"}
                        </h1>
                    </div>

                    <div className="bg-white/10 backdrop-blur-md px-5 py-3 rounded-2xl border border-white/20">
                        <div className="text-sm text-white mb-1">
                            Tanggal Hari Ini
                        </div>

                        <div className="text-lg md:text-xl font-bold tabular-nums">
                            {tglStr}
                        </div>
                    </div>
                </div>
            </div>
        );
    }
    const role = usePage().props.auth.user.role.nama_roles;
    const user = usePage().props.auth.user;
    const guruPengganti = usePage().props.GuruPergantian;
    console.log(guruPengganti);
    const now = new Date();
    const total = usePage().props.total;
    const tglStr = new Intl.DateTimeFormat("id-ID", {
        weekday: "long",
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(now);
    return (
        <AuthenticatedLayout header="Dashboard">
            <div className="p-1 space-y-9 max-w-7xl mx-auto">
                {role === "Super Admin" || role === "Developer" ? (
                    <SuperAdmin user={user} tglStr={tglStr} total={total} />
                ) : role === "Guru" ? (
                    <GuruDashboard
                        user={user}
                        tglStr={tglStr}
                        guruPengganti={guruPengganti}
                    />
                ) : (
                    <HeroSection user={user} />
                )}
            </div>
        </AuthenticatedLayout>
    );
}
