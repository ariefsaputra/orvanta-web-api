import { Link } from '@inertiajs/react';
import { AirplaneTiltIcon } from '@phosphor-icons/react/AirplaneTilt';
import { ArrowDownRightIcon } from '@phosphor-icons/react/ArrowDownRight';
import { ArrowUpRightIcon } from '@phosphor-icons/react/ArrowUpRight';
import { BuildingsIcon } from '@phosphor-icons/react/Buildings';
import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { ChartBarIcon } from '@phosphor-icons/react/ChartBar';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { MegaphoneIcon } from '@phosphor-icons/react/Megaphone';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import { WalletIcon } from '@phosphor-icons/react/Wallet';
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import PortalLayout, { panelClass, PreviewNotice, type PortalPageProps } from '../../PortalLayout';

type DashboardSummary = {
    active_employees: number;
    present_today: number;
    attendance_percentage: number;
    active_leave: number;
    pending_overtime: number;
};

const attendance = [
    { name: 'Hadir', value: 110, percent: '88,7%', color: '#08794f' },
    { name: 'Terlambat', value: 5, percent: '4,0%', color: '#f5c45c' },
    { name: 'Tidak Hadir', value: 9, percent: '7,3%', color: '#ed8c86' },
];

const trend = [
    { day: 'Kam', value: 87 },
    { day: 'Jum', value: 89 },
    { day: 'Sab', value: 91 },
    { day: 'Min', value: 87 },
    { day: 'Sen', value: 91 },
    { day: 'Sel', value: 88 },
    { day: 'Rab', value: 90 },
];

const requests = [
    { title: 'Cuti Tahunan', subtitle: 'Contoh pengajuan karyawan', status: 'Menunggu', icon: AirplaneTiltIcon },
    { title: 'Cuti Sakit', subtitle: 'Contoh pengajuan karyawan', status: 'Menunggu', icon: AirplaneTiltIcon },
    { title: 'Lembur', subtitle: 'Contoh pengajuan karyawan', status: 'Disetujui', icon: ClockIcon },
    { title: 'Koreksi Absensi', subtitle: 'Contoh pengajuan karyawan', status: 'Menunggu', icon: CalendarCheckIcon },
];

const agenda = [
    { title: 'Batas Pengajuan Cuti', subtitle: 'Contoh pengingat pengajuan', icon: CalendarCheckIcon },
    { title: 'Proses Payroll', subtitle: 'Contoh jadwal pemrosesan', icon: WalletIcon },
    { title: 'Evaluasi Kinerja', subtitle: 'Contoh agenda tim HR', icon: ChartBarIcon },
];

export default function Dashboard(props: PortalPageProps & { dashboard: DashboardSummary }) {
    const { name, navigation, dashboard } = props;
    const today = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());
    const statistics = [
        { label: 'Total Karyawan', value: String(dashboard.active_employees), detail: `${dashboard.active_employees} karyawan aktif`, icon: UsersThreeIcon, tint: 'bg-[#e6f4ee] text-[#08734b]', card: 'from-[#f6fcf9] to-white', destination: 'employees' },
        { label: 'Hadir Hari Ini', value: String(dashboard.present_today), detail: `${dashboard.attendance_percentage.toLocaleString('id-ID')}% dari total karyawan`, icon: CalendarCheckIcon, tint: 'bg-[#e8f6e8] text-[#25834a]', card: 'from-[#f7fcf5] to-white', destination: 'attendance' },
        { label: 'Cuti Aktif', value: String(dashboard.active_leave), detail: `${dashboard.active_leave} karyawan cuti`, icon: AirplaneTiltIcon, tint: 'bg-[#fff4dc] text-[#a66b09]', card: 'from-[#fffbf3] to-white', destination: 'leave' },
        { label: 'Lembur Pending', value: String(dashboard.pending_overtime), detail: 'Perlu persetujuan', icon: ClockIcon, tint: 'bg-[#f0eafa] text-[#7051a6]', card: 'from-[#faf8fe] to-white', destination: 'overtime' },
    ] as const;

    return (
        <PortalLayout {...props} active="dashboard" title="Dashboard">
                        <div className="flex flex-wrap items-end justify-between gap-4">
                            <div>
                                <p className="mb-2 text-xs font-bold tracking-[0.12em] text-[#6b9b7c] uppercase">Ringkasan aktivitas</p>
                                <h1 className="font-heading text-2xl font-bold tracking-[-0.045em] text-[#142b20] sm:text-[30px]">Selamat datang, {name} <span aria-hidden="true">👋</span></h1>
                                <p className="mt-2 text-sm leading-6 text-[#829189]">Pantau aktivitas tim dan operasional karyawan dalam satu tempat.</p>
                            </div>
                            <div className="flex items-center gap-2 rounded-xl border border-[#e5ebe5] bg-white px-4 py-2.5 text-xs font-semibold text-[#52675a]"><CalendarCheckIcon size={17} className="text-[#438063]" /><time>{today}</time></div>
                        </div>

                        <PreviewNotice>Kartu ringkasan menggunakan data perusahaan. Grafik, pengajuan, dan agenda lainnya masih berupa data contoh.</PreviewNotice>

                        <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            {statistics.map(({ label, value, detail, icon: Icon, tint, card, destination }) => (
                                <Link key={label} href={navigation[destination]} aria-label={`Buka halaman ${label}`} className={`group rounded-2xl border border-[#e5ebe5] bg-gradient-to-br p-4 shadow-[0_2px_8px_rgba(27,52,40,0.025)] transition hover:-translate-y-0.5 hover:border-[#bcd1c1] hover:shadow-[0_6px_18px_rgba(27,52,40,0.08)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#176748] ${card}`}>
                                    <div className="flex items-start gap-3.5">
                                        <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ${tint}`}><Icon size={23} weight="duotone" /></span>
                                        <div className="min-w-0"><h2 className="text-xs font-semibold text-[#52645a]">{label}</h2><p className="mt-1.5 font-heading text-[27px] leading-none font-bold tracking-[-0.05em] text-[#172d21]">{value}</p><p className="mt-2 text-[11px] leading-4 text-[#8a9990]">{detail}</p></div>
                                    </div>
                                </Link>
                            ))}
                        </div>

                        <div className="mt-4 grid gap-4 xl:grid-cols-2">
                            <section className={panelClass}>
                                <div className="flex items-center justify-between gap-3"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Kehadiran Hari Ini</h2><p className="mt-1 text-xs text-[#9aa79e]">Ringkasan kehadiran tim</p></div><span className="rounded-full bg-[#edf6ee] px-3 py-1 text-[10px] font-semibold text-[#568061]">Contoh</span></div>
                                <div className="mt-5 flex flex-wrap items-center justify-center gap-4 sm:justify-around">
                                    <div className="relative h-[154px] w-[154px]" role="img" aria-label="Contoh kehadiran: 110 hadir, 5 terlambat, 9 tidak hadir">
                                        <ResponsiveContainer width="100%" height="100%"><PieChart><Pie data={attendance} dataKey="value" innerRadius={52} outerRadius={72} paddingAngle={1} stroke="none" startAngle={90} endAngle={-270}>{attendance.map((item) => <Cell key={item.name} fill={item.color} />)}</Pie></PieChart></ResponsiveContainer>
                                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center"><span className="font-heading text-xl font-bold tracking-[-0.05em]">88,7%</span><span className="mt-1 text-[11px] text-[#8b9b90]">Hadir</span></div>
                                    </div>
                                    <div className="w-full max-w-[230px] space-y-4">{attendance.map((item) => <div key={item.name} className="flex items-center gap-2.5 text-xs"><span className="h-2.5 w-2.5 rounded-full" style={{ backgroundColor: item.color }} /><span className="flex-1 text-[#728177]">{item.name}</span><span className="font-bold text-[#2c3c31]">{item.value} <span className="font-normal text-[#9ba99f]">({item.percent})</span></span></div>)}</div>
                                </div>
                            </section>

                            <section className={panelClass}>
                                <div className="flex items-start justify-between gap-3"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Tren Kehadiran</h2><p className="mt-1 text-xs text-[#9aa79e]">7 hari terakhir</p></div><span className="whitespace-nowrap rounded-full bg-[#edf6ee] px-3 py-1 text-[10px] font-semibold text-[#568061]">Rata-rata 89%</span></div>
                                <div className="mt-6 h-[160px] w-full" role="img" aria-label="Contoh tren kehadiran tujuh hari: 87, 89, 91, 87, 91, 88, dan 90 persen">
                                    <ResponsiveContainer width="100%" height="100%"><AreaChart data={trend} margin={{ top: 5, right: 8, left: -25, bottom: 0 }}><defs><linearGradient id="attendance-gradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stopColor="#0d8051" stopOpacity={0.22} /><stop offset="100%" stopColor="#0d8051" stopOpacity={0.01} /></linearGradient></defs><CartesianGrid vertical={false} stroke="#edf1ed" /><XAxis dataKey="day" tickLine={false} axisLine={false} tick={{ fontSize: 10, fill: '#8b9a90' }} tickMargin={10} /><YAxis domain={[70, 100]} ticks={[70, 80, 90, 100]} tickFormatter={(value: number) => `${value}%`} tickLine={false} axisLine={false} tick={{ fontSize: 10, fill: '#a2aea5' }} /><Tooltip formatter={(value) => [`${value}%`, 'Kehadiran contoh']} /><Area type="monotone" dataKey="value" stroke="#08794f" strokeWidth={2} fill="url(#attendance-gradient)" dot={{ r: 3, fill: '#fff', strokeWidth: 2 }} activeDot={{ r: 4 }} /></AreaChart></ResponsiveContainer>
                                </div>
                            </section>

                            <section className={panelClass}>
                                <div className="flex items-center justify-between gap-3"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Pengajuan Terbaru</h2><p className="mt-1 text-xs text-[#9aa79e]">Aktivitas pengajuan karyawan</p></div><span className="text-[10px] font-semibold text-[#8da093]">Contoh</span></div>
                                <div className="mt-4 divide-y divide-[#f0f3ef]">{requests.map(({ title, subtitle, status, icon: Icon }) => <div key={title} className="flex items-center gap-3 py-3"><span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#f5f7f4] text-[#60766a]"><Icon size={18} /></span><div className="min-w-0 flex-1"><p className="truncate text-xs font-bold text-[#34473b]">{title}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{subtitle}</p></div><span className={`rounded-full px-2.5 py-1 text-[10px] font-semibold ${status === 'Disetujui' ? 'bg-[#eaf6e9] text-[#428351]' : 'bg-[#fff4d8] text-[#a17522]'}`}>{status}</span></div>)}</div>
                            </section>

                            <section className={panelClass}>
                                <div className="flex items-center gap-2.5"><MegaphoneIcon size={21} className="text-[#488565]" /><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Agenda & Informasi HR</h2><p className="mt-1 text-xs text-[#9aa79e]">Pengingat untuk tim Anda</p></div></div>
                                <div className="mt-4 divide-y divide-[#f0f3ef]">{agenda.map(({ title, subtitle, icon: Icon }, index) => <div key={title} className="flex items-center gap-3 py-3"><span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#edf7ed] text-[#40835b]"><Icon size={18} /></span><div className="min-w-0 flex-1"><p className="text-xs font-bold text-[#34473b]">{title}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{subtitle}</p></div>{index === 0 ? <ArrowUpRightIcon size={16} className="text-[#b8c5bb]" /> : <ArrowDownRightIcon size={16} className="text-[#b8c5bb]" />}</div>)}</div>
                                <div className="mt-3 flex items-center gap-2 rounded-xl bg-[#f6f9f5] px-3 py-2.5 text-[11px] text-[#8b9d8e]"><BuildingsIcon size={15} /> Agenda perusahaan akan tampil setelah integrasi.</div>
                            </section>
                        </div>
        </PortalLayout>
    );
}
