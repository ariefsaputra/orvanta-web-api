import { Head, useForm } from '@inertiajs/react';
import { ArrowRightIcon } from '@phosphor-icons/react/ArrowRight';
import { BuildingsIcon } from '@phosphor-icons/react/Buildings';
import { CheckCircleIcon } from '@phosphor-icons/react/CheckCircle';
import { EyeIcon } from '@phosphor-icons/react/Eye';
import { EyeSlashIcon } from '@phosphor-icons/react/EyeSlash';
import { LockKeyIcon } from '@phosphor-icons/react/LockKey';
import { ShieldCheckIcon } from '@phosphor-icons/react/ShieldCheck';
import { SparkleIcon } from '@phosphor-icons/react/Sparkle';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import { useState, type FormEvent } from 'react';

export default function Login({ loginUrl }: { loginUrl: string }) {
    const [showPassword, setShowPassword] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        post(loginUrl, { onFinish: () => reset('password') });
    }

    return (
        <>
            <Head title="Masuk ke Portal | Orvanta" />
            <main className="min-h-screen bg-[#f7f8f5] text-[#21372e] lg:grid lg:grid-cols-[minmax(0,1.05fr)_minmax(0,0.95fr)]">
                <section className="relative hidden min-h-screen overflow-hidden bg-[#174e40] px-[10%] py-12 text-white lg:flex lg:flex-col">
                    <div aria-hidden="true" className="absolute -right-36 -top-40 h-[460px] w-[460px] rounded-full border border-white/10" />
                    <div aria-hidden="true" className="absolute -right-16 -top-20 h-[360px] w-[360px] rounded-full border border-white/10" />
                    <div className="relative flex items-center gap-3">
                        <div className="flex h-11 w-11 items-center justify-center rounded-2xl bg-[#d6e5bb] text-[#174e40]"><SparkleIcon size={25} weight="fill" /></div>
                        <span className="font-heading text-2xl font-bold tracking-[-0.06em]">orvanta<span className="text-[#d6e5bb]">.</span></span>
                    </div>
                    <div className="relative my-auto max-w-[560px] py-16">
                        <div className="mb-7 inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-4 py-2 text-xs font-semibold tracking-wide text-[#dcebcf]">
                            <span className="h-1.5 w-1.5 rounded-full bg-[#c4e1a3]" /> PORTAL ADMINISTRATOR
                        </div>
                        <h1 className="font-heading text-[clamp(2.6rem,4vw,4.2rem)] font-semibold leading-[1.13] tracking-[-0.055em]">Kelola tim lebih mudah, <span className="text-[#d4e5bb]">bertumbuh bersama.</span></h1>
                        <p className="mt-6 max-w-md text-base leading-7 text-white/70">Satu tempat untuk mendukung pengelolaan tim dan aktivitas kerja Anda setiap hari.</p>
                        <div className="mt-12 grid max-w-md gap-4">
                            <div className="flex items-center gap-4"><div className="rounded-xl bg-white/10 p-3"><UsersThreeIcon size={22} /></div><div><p className="text-sm font-semibold">Terhubung dengan tim</p><p className="mt-1 text-xs text-white/60">Kelola kebutuhan tim dalam satu portal</p></div></div>
                            <div className="flex items-center gap-4"><div className="rounded-xl bg-white/10 p-3"><ShieldCheckIcon size={22} /></div><div><p className="text-sm font-semibold">Akses yang terjaga</p><p className="mt-1 text-xs text-white/60">Dirancang untuk pengguna yang berwenang</p></div></div>
                        </div>
                    </div>
                    <p className="relative text-xs text-white/50">© {new Date().getFullYear()} Orvanta. Tumbuh bersama, setiap hari.</p>
                </section>

                <section className="flex min-h-screen flex-col px-6 py-8 sm:px-12 lg:px-[13%]">
                    <div className="flex items-center gap-2.5 lg:hidden"><div className="flex h-10 w-10 items-center justify-center rounded-xl bg-[#174e40] text-[#d6e5bb]"><SparkleIcon size={23} weight="fill" /></div><span className="font-heading text-2xl font-bold tracking-[-0.06em]">orvanta<span className="text-[#8ba977]">.</span></span></div>
                    <div className="mx-auto flex w-full max-w-[400px] flex-1 flex-col justify-center py-16">
                        <div className="mb-7 flex h-14 w-14 items-center justify-center rounded-2xl border border-[#dce7dc] bg-[#edf4eb] text-[#174e40]"><BuildingsIcon size={27} weight="duotone" /></div>
                        <p className="mb-3 text-xs font-bold uppercase tracking-[0.16em] text-[#73917b]">Selamat datang kembali</p>
                        <h2 className="font-heading text-[2rem] font-bold tracking-[-0.05em] text-[#183d31] sm:text-[2.4rem]">Masuk ke portal</h2>
                        <p className="mt-3 text-sm leading-6 text-[#78877d]">Masukkan detail akun Anda untuk melanjutkan ke portal administrator.</p>
                        <form onSubmit={submit} className="mt-9 space-y-5">
                            <div>
                                <label htmlFor="email" className="mb-2 block text-sm font-semibold">Email</label>
                                <input id="email" type="email" autoComplete="username" required value={data.email} onChange={(event) => setData('email', event.target.value)} placeholder="nama@perusahaan.com" aria-invalid={Boolean(errors.email)} aria-describedby={errors.email ? 'email-error' : undefined} className="h-12 w-full rounded-xl border border-[#dbe3da] bg-white px-4 text-sm outline-none transition placeholder:text-[#a7b3a9] focus:border-[#3e7d63] focus:ring-4 focus:ring-[#e3eee2]" />
                                {errors.email && <p id="email-error" role="alert" className="mt-2 text-sm text-red-700">{errors.email}</p>}
                            </div>
                            <div>
                                <label htmlFor="password" className="mb-2 block text-sm font-semibold">Kata sandi</label>
                                <div className="relative">
                                    <input id="password" type={showPassword ? 'text' : 'password'} autoComplete="current-password" required value={data.password} onChange={(event) => setData('password', event.target.value)} placeholder="Masukkan kata sandi" aria-invalid={Boolean(errors.password)} aria-describedby={errors.password ? 'password-error' : undefined} className="h-12 w-full rounded-xl border border-[#dbe3da] bg-white px-4 pr-12 text-sm outline-none transition placeholder:text-[#a7b3a9] focus:border-[#3e7d63] focus:ring-4 focus:ring-[#e3eee2]" />
                                    <button type="button" onClick={() => setShowPassword(!showPassword)} aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'} aria-pressed={showPassword} className="absolute inset-y-0 right-0 flex w-12 items-center justify-center text-[#87978c] hover:text-[#174e40]">{showPassword ? <EyeSlashIcon size={20} /> : <EyeIcon size={20} />}</button>
                                </div>
                                {errors.password && <p id="password-error" role="alert" className="mt-2 text-sm text-red-700">{errors.password}</p>}
                            </div>
                            <label className="flex cursor-pointer items-center gap-3 text-sm text-[#607267]">
                                <input type="checkbox" name="remember" checked={data.remember} onChange={(event) => setData('remember', event.target.checked)} className="h-4 w-4 rounded border-[#bac8be] text-[#174e40] focus:ring-[#174e40]" />
                                Ingat saya
                            </label>
                            <button type="submit" disabled={processing} className="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#174e40] text-sm font-semibold text-white transition hover:bg-[#103d32] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#174e40] disabled:cursor-wait disabled:opacity-70">{processing ? 'Sedang masuk...' : 'Masuk ke portal'} <ArrowRightIcon size={17} /></button>
                        </form>
                        <div className="mt-8 flex items-start gap-3 rounded-xl border border-[#e4ebe1] bg-[#f0f5ed] p-4 text-xs leading-5 text-[#6e8272]"><LockKeyIcon size={18} className="mt-0.5 shrink-0 text-[#6c9273]" /><p>Portal ini khusus untuk administrator. Gunakan akun yang telah terverifikasi dan memiliki akses.</p></div>
                    </div>
                    <div className="flex items-center justify-center gap-1.5 text-xs text-[#9aa79d]"><CheckCircleIcon size={15} /> Portal administrator Orvanta</div>
                </section>
            </main>
        </>
    );
}
