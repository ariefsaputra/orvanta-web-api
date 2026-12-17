import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { CheckCircleIcon } from '@phosphor-icons/react/CheckCircle';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import { useState } from 'react';
import PortalLayout, { PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, PreviewStats, PreviewTable, StatusBadge } from '../../PortalPreview';

const requests = [
    { id: 'LM-001', name: 'Citra Lestari', department: 'Operasional', date: '10 Des 2026', time: '17.00–19.00', duration: '2 jam', status: 'Menunggu' },
    { id: 'LM-002', name: 'Budi Santoso', department: 'Keuangan', date: '9 Des 2026', time: '17.00–20.00', duration: '3 jam', status: 'Disetujui' },
    { id: 'LM-003', name: 'Dimas Putra', department: 'Operasional', date: '8 Des 2026', time: '17.00–19.00', duration: '2 jam', status: 'Menunggu' },
];

export default function Overtime(props: PortalPageProps) {
    const [search, setSearch] = useState('');
    const filtered = requests.filter((request) => Object.values(request).some((value) => value.toLocaleLowerCase('id-ID').includes(search.trim().toLocaleLowerCase('id-ID'))));

    return <PortalLayout {...props} active="overtime" title="Lembur">
        <PageHeading eyebrow="Waktu kerja" title="Lembur" description="Pantau pengajuan dan waktu lembur karyawan." />
        <PreviewNotice>Seluruh pengajuan dan durasi berikut adalah data contoh. Persetujuan lembur belum tersedia.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Total Pengajuan', value: requests.length, detail: 'Dalam daftar contoh', icon: CalendarCheckIcon },
            { label: 'Menunggu', value: 2, detail: 'Contoh perlu ditinjau', icon: ClockIcon },
            { label: 'Disetujui', value: 1, detail: 'Contoh pengajuan disetujui', icon: CheckCircleIcon },
            { label: 'Karyawan', value: 3, detail: 'Pada daftar contoh', icon: UsersThreeIcon },
        ]} />
        <PreviewTable title="Daftar Lembur" total={requests.length} search={search} onSearch={setSearch} searchLabel="Cari nama, departemen, atau status" columns={['Karyawan', 'Tanggal', 'Waktu', 'Durasi', 'Status']} rows={filtered.map((request) => ({
            id: request.id,
            cells: [<div><p className="font-semibold text-[#34473b]">{request.name}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{request.id} · {request.department}</p></div>, request.date, request.time, request.duration, <StatusBadge tone={request.status === 'Disetujui' ? 'green' : 'amber'}>{request.status}</StatusBadge>],
        }))} />
    </PortalLayout>;
}
