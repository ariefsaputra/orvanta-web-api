import { Head, Link, router } from '@inertiajs/react';
import { AirplaneTiltIcon } from '@phosphor-icons/react/AirplaneTilt';
import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { ChartBarIcon } from '@phosphor-icons/react/ChartBar';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { GearSixIcon } from '@phosphor-icons/react/GearSix';
import { HouseIcon } from '@phosphor-icons/react/House';
import { InfoIcon } from '@phosphor-icons/react/Info';
import { SignOutIcon } from '@phosphor-icons/react/SignOut';
import { SparkleIcon } from '@phosphor-icons/react/Sparkle';
import { SquaresFourIcon } from '@phosphor-icons/react/SquaresFour';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import { WalletIcon } from '@phosphor-icons/react/Wallet';
import type { ReactNode } from 'react';

export type PortalPageProps = {
    name: string;
    logoutUrl: string;
    navigation: Record<'dashboard' | 'employees' | 'organization' | 'attendance' | 'leave' | 'overtime' | 'payroll' | 'reports' | 'settings', string>;
};

type PageKey = keyof PortalPageProps['navigation'];

export const panelClass = 'min-w-0 rounded-2xl border border-[#e6e9e5] bg-white p-5 shadow-[0_2px_8px_rgba(27,52,40,0.025)]';

export function PreviewNotice({ children }: { children: ReactNode }) {
    return <div role="note" className="mt-6 flex items-start gap-2.5 rounded-xl border border-[#eadfbb] bg-[#fffbef] px-4 py-3 text-xs leading-5 text-[#856d35]"><InfoIcon size={17} className="mt-0.5 shrink-0" /><p><strong>Pratinjau.</strong> {children}</p></div>;
}

export default function PortalLayout({ name, logoutUrl, navigation, active, title, children }: PortalPageProps & { active: PageKey; title: string; children: ReactNode }) {
    const initials = name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();
    const menu: { label: string; icon: typeof HouseIcon; key: PageKey }[] = [
        { label: 'Dashboard', icon: HouseIcon, key: 'dashboard' },
        { label: 'Karyawan', icon: UsersThreeIcon, key: 'employees' },
        { label: 'Organisasi', icon: SquaresFourIcon, key: 'organization' },
        { label: 'Absensi', icon: CalendarCheckIcon, key: 'attendance' },
        { label: 'Cuti & Perizinan', icon: AirplaneTiltIcon, key: 'leave' },
        { label: 'Lembur', icon: ClockIcon, key: 'overtime' },
        { label: 'Penggajian', icon: WalletIcon, key: 'payroll' },
        { label: 'Laporan', icon: ChartBarIcon, key: 'reports' },
        { label: 'Pengaturan', icon: GearSixIcon, key: 'settings' },
    ];

    return (
        <>
            <Head title={`${title} | Orvanta`} />
            <div className="min-h-screen bg-[#f8f9f7] text-[#1d2925] lg:flex">
                <aside className="border-b border-[#e9ede8] bg-white lg:fixed lg:inset-y-0 lg:left-0 lg:z-10 lg:flex lg:w-[230px] lg:flex-col lg:overflow-y-auto lg:border-r lg:border-b-0">
                    <div className="flex items-center justify-between px-5 py-5 lg:px-6 lg:py-7">
                        <div className="flex items-center gap-3">
                            <span className="flex h-11 w-11 items-center justify-center rounded-2xl bg-[#116646] text-[#dcebbf]"><SparkleIcon size={25} weight="fill" /></span>
                            <span className="font-heading text-xl leading-[1.05] font-extrabold tracking-[-0.05em] text-[#12563d]">orvanta<span className="text-[#d6ab49]">.</span><span className="mt-1 block text-[10px] font-bold tracking-[0.18em] text-[#a78436]">HRIS</span></span>
                        </div>
                        <button type="button" onClick={() => router.post(logoutUrl)} aria-label="Keluar dari portal" className="rounded-lg p-2 text-[#64736b] hover:bg-[#f1f5f0] focus-visible:outline-2 focus-visible:outline-[#176748] lg:hidden"><SignOutIcon size={21} /></button>
                    </div>
                    <div className="hidden px-7 pt-3 pb-3 text-[10px] font-bold tracking-[0.15em] text-[#9ba9a0] uppercase lg:block">Menu utama</div>
                    <nav aria-label="Navigasi portal" className="flex gap-1 overflow-x-auto px-4 pb-4 lg:flex-col lg:overflow-visible lg:px-3">
                        {menu.map(({ label, icon: Icon, key }) => (
                            <Link key={label} href={navigation[key]} aria-current={key === active ? 'page' : undefined} className={`flex shrink-0 items-center gap-3 rounded-xl px-4 py-3 text-sm focus-visible:outline-2 focus-visible:outline-[#176748] ${key === active ? 'bg-[#f6f0df] font-bold text-[#145b3e]' : 'font-medium text-[#52675a] hover:bg-[#f1f5f0]'}`}><Icon size={19} weight={key === active ? 'duotone' : 'regular'} />{label}</Link>
                        ))}
                    </nav>
                    <div className="mt-auto hidden px-6 pb-7 lg:block">
                        <div className="rounded-2xl bg-[#f1f7f1] p-4"><p className="text-xs font-bold text-[#225c42]">Tumbuh bersama.</p><p className="mt-1.5 text-xs leading-5 text-[#7b9080]">Kelola tim lebih mudah bersama Orvanta.</p></div>
                        <p className="mt-5 text-[10px] text-[#a8b3ab]">© {new Date().getFullYear()} Orvanta HRIS</p>
                    </div>
                </aside>
                <div className="min-w-0 flex-1 lg:ml-[230px]">
                    <header className="flex h-[72px] items-center justify-between border-b border-[#e9ede8] bg-white px-5 sm:px-8">
                        <div><p className="text-xs font-semibold tracking-wide text-[#9aa9a0]">PORTAL ADMINISTRATOR</p><p className="mt-1 text-sm font-semibold text-[#385a49]">{title}</p></div>
                        <div className="flex items-center gap-3 sm:gap-5">
                            <div className="flex items-center gap-2.5"><span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-full bg-[#dceee0] text-xs font-bold text-[#246848]">{initials}</span><div className="hidden min-w-0 sm:block"><p className="max-w-[160px] truncate text-sm font-semibold">{name}</p><p className="mt-0.5 text-xs text-[#99a69d]">Administrator</p></div></div>
                            <button type="button" onClick={() => router.post(logoutUrl)} className="hidden items-center gap-2 rounded-lg border border-[#e5ebe5] px-3 py-2 text-xs font-semibold text-[#60766a] transition hover:bg-[#f3f7f2] focus-visible:outline-2 focus-visible:outline-[#176748] lg:flex"><SignOutIcon size={16} /> Keluar</button>
                        </div>
                    </header>
                    <main className="mx-auto max-w-[1500px] px-5 py-7 sm:px-8 lg:px-9">
                        {children}
                        <p className="mt-6 text-center text-[11px] text-[#abb7ae]">Orvanta HRIS · Bersama, bekerja lebih baik.</p>
                    </main>
                </div>
            </div>
        </>
    );
}
