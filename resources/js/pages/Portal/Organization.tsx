import { BuildingsIcon } from '@phosphor-icons/react/Buildings';
import { IdentificationBadgeIcon } from '@phosphor-icons/react/IdentificationBadge';
import { MapPinIcon } from '@phosphor-icons/react/MapPin';
import { UsersThreeIcon } from '@phosphor-icons/react/UsersThree';
import PortalLayout, { panelClass, PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, PreviewStats, StatusBadge } from '../../PortalPreview';

const departments = [
    { name: 'Human Resources', code: 'HR', description: 'Pengelolaan dan pengembangan karyawan', members: 1 },
    { name: 'Keuangan', code: 'FIN', description: 'Keuangan dan administrasi perusahaan', members: 1 },
    { name: 'Operasional', code: 'OPS', description: 'Pelaksanaan operasional sehari-hari', members: 2 },
];

export default function Organization(props: PortalPageProps) {
    return <PortalLayout {...props} active="organization" title="Organisasi">
        <PageHeading eyebrow="Struktur perusahaan" title="Organisasi" description="Lihat gambaran departemen, jabatan, dan struktur perusahaan." />
        <PreviewNotice>Struktur, jumlah, dan informasi organisasi berikut merupakan data contoh, bukan data perusahaan Anda.</PreviewNotice>
        <PreviewStats items={[
            { label: 'Departemen', value: 3, detail: 'Departemen contoh', icon: BuildingsIcon },
            { label: 'Jabatan', value: 3, detail: 'Jabatan contoh', icon: IdentificationBadgeIcon },
            { label: 'Anggota Tim', value: 4, detail: 'Karyawan contoh', icon: UsersThreeIcon },
            { label: 'Lokasi Kerja', value: 1, detail: 'Lokasi contoh', icon: MapPinIcon },
        ]} />
        <div className="mt-4 grid gap-4 xl:grid-cols-[1.4fr_1fr]">
            <section className={panelClass}>
                <div className="flex items-start justify-between gap-3"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Departemen</h2><p className="mt-1 text-xs text-[#9aa79e]">Gambaran unit dalam organisasi</p></div><span className="rounded-full bg-[#edf6ee] px-3 py-1 text-[10px] font-semibold text-[#568061]">3 contoh</span></div>
                <div className="mt-4 divide-y divide-[#f0f3ef]">{departments.map((department) => <div key={department.code} className="flex items-center gap-3 py-4"><span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#edf7ed] text-xs font-bold text-[#40835b]">{department.code}</span><div className="min-w-0 flex-1"><h3 className="text-sm font-bold text-[#34473b]">{department.name}</h3><p className="mt-1 text-xs text-[#9aa79e]">{department.description}</p></div><span className="whitespace-nowrap text-xs font-semibold text-[#718379]">{department.members} orang</span></div>)}</div>
            </section>
            <section className={panelClass}>
                <div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Struktur Organisasi</h2><p className="mt-1 text-xs text-[#9aa79e]">Contoh susunan tim perusahaan</p></div>
                <div className="mt-5 rounded-xl border border-[#e3eee4] bg-[#f7fbf6] p-4"><div className="flex items-center gap-3"><span className="flex h-10 w-10 items-center justify-center rounded-xl bg-[#deefe1] text-[#367b50]"><BuildingsIcon size={21} /></span><div><p className="text-sm font-bold text-[#24543a]">Perusahaan Contoh</p><p className="mt-1 text-[11px] text-[#8b9f90]">Organisasi utama</p></div></div></div>
                <div className="ml-5 border-l border-[#dfeae0] pl-5">{departments.map((department) => <div key={department.code} className="relative flex items-center justify-between gap-2 border-b border-[#f0f3ef] py-3 last:border-0"><span aria-hidden="true" className="absolute -left-5 w-3 border-t border-[#dfeae0]" /><span className="text-xs font-semibold text-[#52665a]">{department.name}</span><StatusBadge>{department.members} orang</StatusBadge></div>)}</div>
            </section>
            <section className={`${panelClass} xl:col-span-2`}>
                <div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Jabatan</h2><p className="mt-1 text-xs text-[#9aa79e]">Contoh jabatan pada setiap departemen</p></div>
                <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[460px] text-left text-xs"><thead className="bg-[#f8faf8] text-[10px] tracking-wider text-[#91a095] uppercase"><tr><th scope="col" className="px-4 py-3">Nama jabatan</th><th scope="col" className="px-4 py-3">Departemen</th><th scope="col" className="px-4 py-3">Status</th></tr></thead><tbody className="divide-y divide-[#f0f3ef]">{[['HR Manager', 'Human Resources'], ['Staff Keuangan', 'Keuangan'], ['Staf Operasional', 'Operasional']].map(([position, department]) => <tr key={position}><td className="px-4 py-4 font-semibold text-[#34473b]">{position}</td><td className="px-4 py-4 text-[#74847a]">{department}</td><td className="px-4 py-4"><StatusBadge>Aktif</StatusBadge></td></tr>)}</tbody></table></div>
            </section>
        </div>
    </PortalLayout>;
}
