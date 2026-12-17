import { CalendarCheckIcon } from '@phosphor-icons/react/CalendarCheck';
import { CheckCircleIcon } from '@phosphor-icons/react/CheckCircle';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { WalletIcon } from '@phosphor-icons/react/Wallet';
import { useState } from 'react';
import PortalLayout, { PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, PreviewStats, PreviewTable, StatusBadge } from '../../PortalPreview';

const payslips = [
    { id: 'SL-001', name: 'Ayu Pratama', department: 'Human Resources', period: 'November 2026', amount: 'Rp 8.000.000', status: 'Diterbitkan' },
    { id: 'SL-002', name: 'Budi Santoso', department: 'Keuangan', period: 'November 2026', amount: 'Rp 6.000.000', status: 'Diterbitkan' },
    { id: 'SL-003', name: 'Citra Lestari', department: 'Operasional', period: 'Desember 2026', amount: 'Rp 5.000.000', status: 'Draf' },
];

export default function Payroll(props: PortalPageProps) {
    const [search, setSearch] = useState('');
    const filtered = payslips.filter((payslip) => Object.values(payslip).some((value) => value.toLocaleLowerCase('id-ID').includes(search.trim().toLocaleLowerCase('id-ID'))));

    return <PortalLayout {...props} active="payroll" title="Penggajian">
        <PageHeading eyebrow="Administrasi payroll" title="Penggajian" description="Lihat gambaran periode penggajian dan daftar slip karyawan." />
        <PreviewNotice>Nama, nominal, periode, dan slip di halaman ini fiktif. Proses penggajian dan penerbitan slip belum tersedia.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Total Slip', value: payslips.length, detail: 'Dalam daftar contoh', icon: WalletIcon },
            { label: 'Diterbitkan', value: 2, detail: 'Contoh slip diterbitkan', icon: CheckCircleIcon },
            { label: 'Draf', value: 1, detail: 'Contoh slip draf', icon: ClockIcon },
            { label: 'Periode', value: 2, detail: 'Periode pada contoh', icon: CalendarCheckIcon },
        ]} />
        <PreviewTable title="Daftar Slip Gaji" total={payslips.length} search={search} onSearch={setSearch} searchLabel="Cari nama, periode, atau status" columns={['Karyawan', 'Periode', 'Gaji bersih', 'Status']} rows={filtered.map((payslip) => ({
            id: payslip.id,
            cells: [<div><p className="font-semibold text-[#34473b]">{payslip.name}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{payslip.id} · {payslip.department}</p></div>, payslip.period, <span className="font-semibold text-[#34473b]">{payslip.amount}</span>, <StatusBadge tone={payslip.status === 'Diterbitkan' ? 'green' : 'neutral'}>{payslip.status}</StatusBadge>],
        }))} />
    </PortalLayout>;
}
