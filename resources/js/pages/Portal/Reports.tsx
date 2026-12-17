import { AirplaneTiltIcon } from '@phosphor-icons/react/AirplaneTilt';
import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { ChartBarIcon } from '@phosphor-icons/react/ChartBar';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import { WalletIcon } from '@phosphor-icons/react/Wallet';
import PortalLayout, { panelClass, PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, PreviewStats, StatusBadge } from '../../PortalPreview';

const reports = [
    { title: 'Laporan Karyawan', description: 'Ringkasan data dan distribusi karyawan', icon: UsersThreeIcon },
    { title: 'Laporan Kehadiran', description: 'Ringkasan kehadiran dan keterlambatan', icon: CalendarCheckIcon },
    { title: 'Laporan Cuti & Izin', description: 'Ringkasan pengajuan dan status cuti', icon: AirplaneTiltIcon },
    { title: 'Laporan Penggajian', description: 'Ringkasan periode dan slip gaji', icon: WalletIcon },
];

const attendance = [
    { label: 'Hadir', value: 75, color: 'bg-[#27845a]' },
    { label: 'Terlambat', value: 15, color: 'bg-[#e6b74e]' },
    { label: 'Tidak hadir', value: 10, color: 'bg-[#e69087]' },
];

export default function Reports(props: PortalPageProps) {
    return <PortalLayout {...props} active="reports" title="Laporan">
        <PageHeading eyebrow="Analisis & ringkasan" title="Laporan" description="Lihat gambaran laporan untuk membantu memahami aktivitas tim." />
        <PreviewNotice>Semua ringkasan, persentase, dan jenis laporan berikut merupakan contoh. Data aktual dan ekspor laporan belum tersedia.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Karyawan', value: 4, detail: 'Jumlah contoh', icon: UsersThreeIcon },
            { label: 'Kehadiran', value: '75%', detail: 'Persentase contoh', icon: CalendarCheckIcon },
            { label: 'Pengajuan Cuti', value: 3, detail: 'Jumlah contoh', icon: AirplaneTiltIcon },
            { label: 'Slip Gaji', value: 3, detail: 'Jumlah contoh', icon: WalletIcon },
        ]} />
        <div className="mt-4 grid gap-4 xl:grid-cols-2">
            <section className={panelClass}>
                <div className="flex items-start justify-between gap-3"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Jenis Laporan</h2><p className="mt-1 text-xs text-[#9aa79e]">Gambaran laporan yang direncanakan</p></div><StatusBadge tone="neutral">Pratinjau</StatusBadge></div>
                <div className="mt-4 divide-y divide-[#f0f3ef]">{reports.map(({ title, description, icon: Icon }) => <div key={title} className="flex items-center gap-3 py-4"><span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#edf7ed] text-[#40835b]"><Icon size={20} /></span><div className="min-w-0 flex-1"><h3 className="text-sm font-bold text-[#34473b]">{title}</h3><p className="mt-1 text-xs leading-5 text-[#9aa79e]">{description}</p></div></div>)}</div>
            </section>
            <section className={panelClass}>
                <div className="flex items-center gap-2.5"><ChartBarIcon size={21} className="text-[#488565]" /><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Ringkasan Kehadiran</h2><p className="mt-1 text-xs text-[#9aa79e]">Contoh distribusi kehadiran</p></div></div>
                <div className="mt-8 space-y-6">{attendance.map((item) => <div key={item.label}><div className="mb-2 flex items-center justify-between text-xs"><span className="font-semibold text-[#52665a]">{item.label}</span><span className="font-bold text-[#34473b]">{item.value}%</span></div><div className="h-2 overflow-hidden rounded-full bg-[#eef3ee]"><div className={`h-full rounded-full ${item.color}`} style={{ width: `${item.value}%` }} /></div></div>)}</div>
                <div className="mt-8 rounded-xl bg-[#f6f9f5] p-4 text-xs leading-5 text-[#8b9d8e]">Grafik ini hanya ilustrasi dan tidak menggambarkan kehadiran perusahaan Anda.</div>
            </section>
        </div>
    </PortalLayout>;
}
