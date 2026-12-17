import { AirplaneTiltIcon } from '@phosphor-icons/react/AirplaneTilt';
import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { CheckCircleIcon } from '@phosphor-icons/react/CheckCircle';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { useState } from 'react';
import PortalLayout, { PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, PreviewStats, PreviewTable, StatusBadge } from '../../PortalPreview';

const requests = [
    { id: 'CT-001', name: 'Dimas Putra', department: 'Operasional', type: 'Cuti Tahunan', date: '12–13 Des 2026', duration: '2 hari', status: 'Disetujui' },
    { id: 'CT-002', name: 'Ayu Pratama', department: 'Human Resources', type: 'Cuti Tahunan', date: '18 Des 2026', duration: '1 hari', status: 'Menunggu' },
    { id: 'CT-003', name: 'Budi Santoso', department: 'Keuangan', type: 'Izin Pribadi', date: '21 Des 2026', duration: '1 hari', status: 'Menunggu' },
];

export default function Leave(props: PortalPageProps) {
    const [search, setSearch] = useState('');
    const filtered = requests.filter((request) => Object.values(request).some((value) => value.toLocaleLowerCase('id-ID').includes(search.trim().toLocaleLowerCase('id-ID'))));

    return <PortalLayout {...props} active="leave" title="Cuti & Perizinan">
        <PageHeading eyebrow="Pengelolaan waktu" title="Cuti & Perizinan" description="Pantau pengajuan cuti dan izin karyawan dengan lebih mudah." />
        <PreviewNotice>Ringkasan dan pengajuan berikut adalah data contoh. Persetujuan dan perubahan data belum tersedia.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Total Pengajuan', value: requests.length, detail: 'Dalam daftar contoh', icon: AirplaneTiltIcon },
            { label: 'Menunggu', value: 2, detail: 'Contoh perlu ditinjau', icon: ClockIcon },
            { label: 'Disetujui', value: 1, detail: 'Contoh pengajuan disetujui', icon: CheckCircleIcon },
            { label: 'Hari Cuti', value: 4, detail: 'Total hari pada contoh', icon: CalendarCheckIcon },
        ]} />
        <PreviewTable title="Daftar Pengajuan" total={requests.length} search={search} onSearch={setSearch} searchLabel="Cari nama, jenis, atau status" columns={['Karyawan', 'Jenis', 'Tanggal', 'Durasi', 'Status']} rows={filtered.map((request) => ({
            id: request.id,
            cells: [<div><p className="font-semibold text-[#34473b]">{request.name}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{request.id} · {request.department}</p></div>, request.type, request.date, request.duration, <StatusBadge tone={request.status === 'Disetujui' ? 'green' : 'amber'}>{request.status}</StatusBadge>],
        }))} />
    </PortalLayout>;
}
