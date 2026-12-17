import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { UserCheckIcon } from '@phosphor-icons/react/UserCheck';
import { UserMinusIcon } from '@phosphor-icons/react/UserMinus';
import { useState } from 'react';
import PortalLayout, { panelClass, PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { EmptyResults, PageHeading, PreviewStats, SearchField, StatusBadge } from '../../PortalPreview';

const records = [
    { id: 'KRY-001', name: 'Ayu Pratama', department: 'Human Resources', checkIn: '08.00', checkOut: '17.00', status: 'Hadir' },
    { id: 'KRY-002', name: 'Budi Santoso', department: 'Keuangan', checkIn: '08.17', checkOut: '17.10', status: 'Terlambat' },
    { id: 'KRY-003', name: 'Citra Lestari', department: 'Operasional', checkIn: '07.55', checkOut: '17.01', status: 'Hadir' },
    { id: 'KRY-004', name: 'Dimas Putra', department: 'Operasional', checkIn: '—', checkOut: '—', status: 'Cuti' },
];

export default function Attendance(props: PortalPageProps) {
    const [search, setSearch] = useState('');
    const filtered = records.filter((record) => Object.values(record).some((value) => value.toLocaleLowerCase('id-ID').includes(search.trim().toLocaleLowerCase('id-ID'))));

    return <PortalLayout {...props} active="attendance" title="Absensi">
        <PageHeading eyebrow="Kehadiran tim" title="Absensi" description="Pantau ringkasan kehadiran dan catatan absensi karyawan." />
        <PreviewNotice>Ringkasan dan catatan absensi berikut adalah data contoh, belum terhubung ke data kehadiran perusahaan.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Total Karyawan', value: records.length, detail: 'Dalam catatan contoh', icon: CalendarCheckIcon },
            { label: 'Hadir', value: 2, detail: 'Tepat waktu', icon: UserCheckIcon },
            { label: 'Terlambat', value: 1, detail: 'Contoh kedatangan terlambat', icon: ClockIcon },
            { label: 'Cuti', value: 1, detail: 'Contoh karyawan cuti', icon: UserMinusIcon },
        ]} />
        <section className={`${panelClass} mt-4 !p-0`}>
            <div className="flex flex-wrap items-center justify-between gap-4 border-b border-[#edf1ed] p-5"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Catatan Kehadiran</h2><p className="mt-1 text-xs text-[#9aa79e]">{filtered.length} dari {records.length} catatan contoh</p></div><SearchField value={search} onChange={setSearch} label="Cari nama, ID, atau departemen" /></div>
            <div className="overflow-x-auto"><table className="w-full min-w-[680px] text-left text-xs"><thead className="bg-[#f8faf8] text-[10px] font-semibold tracking-wider text-[#91a095] uppercase"><tr><th scope="col" className="px-5 py-3">Karyawan</th><th scope="col" className="px-5 py-3">Departemen</th><th scope="col" className="px-5 py-3">Jam masuk</th><th scope="col" className="px-5 py-3">Jam pulang</th><th scope="col" className="px-5 py-3">Status</th></tr></thead><tbody className="divide-y divide-[#f0f3ef]">{filtered.map((record) => <tr key={record.id} className="hover:bg-[#fafcf9]"><td className="px-5 py-4"><div className="flex items-center gap-3"><span aria-hidden="true" className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#eaf4ea] text-[11px] font-bold text-[#3d8056]">{record.name.split(' ').map((part) => part[0]).join('')}</span><div><p className="font-semibold text-[#34473b]">{record.name}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{record.id}</p></div></div></td><td className="px-5 py-4 text-[#74847a]">{record.department}</td><td className="px-5 py-4 text-[#74847a]">{record.checkIn}</td><td className="px-5 py-4 text-[#74847a]">{record.checkOut}</td><td className="px-5 py-4"><StatusBadge tone={record.status === 'Hadir' ? 'green' : record.status === 'Terlambat' ? 'amber' : 'neutral'}>{record.status}</StatusBadge></td></tr>)}</tbody></table></div>
            {filtered.length === 0 && <EmptyResults />}
        </section>
    </PortalLayout>;
}
