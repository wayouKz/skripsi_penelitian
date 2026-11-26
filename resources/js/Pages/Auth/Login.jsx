import { useState } from "react";
import Checkbox from "@/Components/Checkbox";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import { Head, Link, router, useForm } from "@inertiajs/react";
import TextInput from "@/Components/TextInput";
import { useAlert } from "@/Components/AlertContext";
export default function Login({ status, canResetPassword, config }) {
    const [captchaKey, setCaptchaKey] = useState(Date.now());
    const [isCaptchaLoading, setIsCaptchaLoading] = useState(true);
    const [showPassword, setShowPassword] = useState(false); // State untuk Toggle Password
    const { showCenterAlert } = useAlert();
    const [loading, setLoading] = useState(false);

    const {
        data,
        setData,
        post,
        processing,
        errors,
        reset,
        clearErrors,
        setError,
    } = useForm({
        username: "",
        password: "",
        remember: false,
        captcha: "",
    });

    const currentYear = new Date().getFullYear();

    const submit = async (e) => {
        e.preventDefault();
        if (loading) return;

        setLoading(true);
        clearErrors();

        try {
            const res = await axios.post(route("login"), data);

            // Tujuan redirect dari server (mis. /dashboard)
            const target = res.request?.responseURL || route("dashboard");

            showCenterAlert("Login berhasil", "success", {
                showConfirmButton: false,
                timer: 1500,
                allowOutsideClick: false,
                onClose: () => router.visit(target),
            });
        } catch (err) {
            if (err.response?.status === 422) {
                // Ubah format error Laravel -> format useForm
                const errors = Object.fromEntries(
                    Object.entries(err.response.data.errors ?? {}).map(
                        ([field, msgs]) => [field, msgs[0]],
                    ),
                );
                setError(errors);
            } else if (err.response?.status === 419) {
                showCenterAlert("Sesi habis, muat ulang halaman", "error", 300);
            } else {
                showCenterAlert("Terjadi kesalahan, coba lagi", "error", 300);
            }

            setCaptchaKey(Date.now());
            reset("captcha");
            setLoading(false);
        }
    };
    const refreshCaptcha = () => {
        setIsCaptchaLoading(true);
        setCaptchaKey(Date.now());
    };

    return (
        <>
            <Head title="Log in" />

            {/* CONTAINER UTAMA: Latar belakang full layar */}
            <div
                className="min-h-screen w-full relative bg-cover bg-center flex flex-col justify-between"
                style={{
                    backgroundImage: `url(${
                        config?.sampul_instansi
                            ? `/storage/public/sampul_instansi/${config.sampul_instansi}`
                            : "/img/sampul-default.jpg"
                    })`,
                }}
            >
                {/* OVERLAY: Warna biru semi transparan menutupi seluruh gambar */}
                <div className="absolute inset-0 bg-primary-500/70 mix-blend-multiply"></div>

                {/* AREA TENGAH: Teks Kiri & Form Kanan */}
                <div className="relative z-10 flex-1 flex flex-col lg:flex-row items-center justify-center container mx-auto px-6 lg:px-16 gap-10 lg:gap-24 py-12">
                    {/* BAGIAN KIRI: Teks Instansi */}
                    <div className="w-full lg:w-1/2 text-white text-center lg:text-left mt-10 lg:mt-0">
                        <h1 className="text-5xl lg:text-6xl font-bold mb-4 drop-shadow-lg tracking-tight">
                            {config?.nama_instansi || null}
                        </h1>
                        {/* <p className="text-xl lg:text-2xl font-semibold mb-2 drop-shadow-md">

                        </p> */}

                        <p className="text-sm lg:text-base text-white font-light leading-relaxed c mx-auto lg:mx-0">
                            {config?.alamat_instansi || null}
                            <br className="hidden lg:block" />
                            {config?.email_instansi || null}
                        </p>
                    </div>

                    {/* BAGIAN KANAN: Card Form Login */}
                    <div className="w-full max-w-[420px] bg-white rounded-[32px] shadow-2xl p-8 sm:p-10">
                        {/* 1. Barisan Logo (Sesuaikan src dengan logo instansi Anda) */}
                        <div className="flex justify-center items-center gap-6 mb-6">
                            <img
                                src={
                                    config?.logo_instansi
                                        ? `/storage/public/logo/${config.logo_instansi}`
                                        : "/img/logo-default.png" // Pastikan letak gambar default kamu ada di folder public/img/
                                }
                                alt="Logo Utama"
                                className="h-14 w-auto object-contain"
                            />
                        </div>

                        {/* 2. Judul Form */}
                        <div className="text-center mb-8">
                            <h2 className="text-3xl font-extrabold text-primary-600 tracking-tight">
                                {config?.nama_instansi ||
                                    "SISTEM INFORMASI NAMA SEKOLAH"}
                            </h2>
                        </div>

                        {/* 3. Notifikasi Error / Status */}
                        {status && (
                            <div className="mb-4 text-sm font-medium text-primary-600 bg-primary-50 p-3 rounded-lg text-center">
                                {status}
                            </div>
                        )}

                        {/* 4. Form Input */}
                        <form onSubmit={submit} className="space-y-4">
                            {/* Input Username */}
                            <div>
                                <TextInput
                                    id="username"
                                    type="text"
                                    icon="at"
                                    name="username"
                                    value={data.username}
                                    placeholder="Ketik Nama Pengguna"
                                    className="w-full border border-gray-200 rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500 transition-colors"
                                    autoComplete="username"
                                    onChange={(e) =>
                                        setData("username", e.target.value)
                                    }
                                />
                                <InputError
                                    message={errors.username}
                                    className="mt-1.5 ml-1"
                                />
                            </div>

                            {/* Input Password dengan Toggle Mata */}
                            <div className="relative">
                                <TextInput
                                    id="password"
                                    type={showPassword ? "text" : "password"}
                                    name="password"
                                    value={data.password}
                                    placeholder="Ketik Password"
                                    className="w-full border border-gray-200 rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500 transition-colors pr-10"
                                    autoComplete="current-password"
                                    onChange={(e) =>
                                        setData("password", e.target.value)
                                    }
                                />
                                {/* <button
                                    type="button"
                                    onClick={() =>
                                        setShowPassword(!showPassword)
                                    }
                                    className="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600"
                                > */}
                                {/* <i
                                        className={`fa ${showPassword ? "fa-eye-slash" : "fa-eye"}`}
                                    ></i> */}
                                {/* </button> */}
                                <InputError
                                    message={errors.password}
                                    className="mt-1.5 ml-1"
                                />
                            </div>

                            {/* Input Captcha Inline dengan Gambar */}
                            <div className="w-full">
                                <div className="flex flex-col sm:flex-row items-stretch gap-3">
                                    {/* Input Captcha */}
                                    <div className="w-full flex-1 min-w-0">
                                        <TextInput
                                            id="captcha"
                                            type="text"
                                            icon="shield-alt"
                                            value={data.captcha}
                                            placeholder="Captcha"
                                            className="w-full h-[44px] border border-gray-200 rounded-xl px-4 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500 transition-colors"
                                            onChange={(e) =>
                                                setData(
                                                    "captcha",
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>

                                    {/* Gambar Captcha */}
                                    <div
                                        className="relative w-full max-w-[240px] sm:w-[198px] sm:max-w-[198px] h-[44px] flex-shrink-0 bg-white rounded-xl overflow-hidden cursor-pointer border border-gray-200 group"
                                        onClick={refreshCaptcha}
                                        title="Klik untuk menyegarkan kode"
                                    >
                                        <img
                                            src={`/captcha/flat?${captchaKey}`}
                                            alt="Captcha"
                                            className={`w-full h-full object-fill transition-opacity duration-300 ${
                                                isCaptchaLoading
                                                    ? "opacity-0"
                                                    : "opacity-100 group-hover:opacity-80"
                                            }`}
                                            onLoad={() =>
                                                setIsCaptchaLoading(false)
                                            }
                                        />

                                        {/* Loading */}
                                        {isCaptchaLoading && (
                                            <div className="absolute inset-0 flex items-center justify-center bg-gray-50">
                                                <i className="fa fa-spinner fa-spin text-gray-400"></i>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* Error */}
                                <InputError
                                    message={errors.captcha}
                                    className="mt-1.5 ml-1"
                                />
                            </div>

                            {/* Tombol Submit */}
                            <div className="pt-2">
                                <PrimaryButton
                                    className="w-full justify-center py-3.5 text-sm font-bold bg-primary-600 hover:bg-primary-700 active:bg-primary-800 rounded-xl tracking-wide shadow-md transition-all"
                                    disabled={loading}
                                >
                                    {loading ? (
                                        <i className="fa fa-spinner fa-spin mr-2"></i>
                                    ) : null}
                                    MASUK
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>

                {/* BAGIAN BAWAH: Footer Copyright */}
                <div className="relative z-10 py-6 text-center text-white text-xs font-medium tracking-wide">
                    &copy; {currentYear} Aplikasi by INFORMATIKA UNG
                </div>
            </div>
        </>
    );
}
