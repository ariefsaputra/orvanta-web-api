import { Link, router, useForm } from '@inertiajs/react';
import { PlusIcon } from '@phosphor-icons/react/Plus';
import { useState, type FormEvent } from 'react';
import PortalLayout, { panelClass, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, SearchField, StatusBadge } from '../../PortalPreview';

type Employee = {
    id: string;
    employee_number: string;
    first_name: string;
    last_name: string | null;
    display_name: string | null;
    email: string | null;
    phone: string | null;
    birth_date: string | null;
    gender: string | null;
    address: string | null;
    join_date: string;
    status: string;
    department: string | null;
    position: string | null;
    profile_url: string;
    update_url: string;
    status_url: string;
    destroy_url: string;
};

type Props = PortalPageProps & {
    tenants: { id: string; name: string; role: string }[];
    selectedTenantId: string | null;
    canEdit: boolean;
    createUrl: string | null;
    employees: { data: Employee[]; total: number; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null } | null;
    search: string;
};

const statuses: Record<string, string> = {
    active: 'Aktif',
    inactive: 'Tidak aktif',
    suspended: 'Ditangguhkan',
    resigned: 'Mengundurkan diri',
    terminated: 'Diberhentikan',
};

function EmployeeForm({ employee, createUrl, onClose, onSaved }: { employee: Employee | null; createUrl: string; onClose: () => void; onSaved: () => void }) {
    const form = useForm({
        employee_number: employee?.employee_number ?? '',
        first_name: employee?.first_name ?? '',
        last_name: employee?.last_name ?? '',
        display_name: employee?.display_name ?? '',
        email: employee?.email ?? '',
        phone: employee?.phone ?? '',
        birth_date: employee?.birth_date ?? '',
        gender: employee?.gender ?? '',
        address: employee?.address ?? '',
        join_date: employee?.join_date ?? '',
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onSaved };
        if (employee) {
            form.patch(employee.update_url, options);
        } else {
            form.post(createUrl, options);
        }
    }

    const inputClass = 'mt-1.5 w-full rounded-xl border border-[#dfe8df] bg-white px-3 py-2.5 text-sm text-[#34473b] outline-none focus:border-[#6b9b7c] focus:ring-4 focus:ring-[#edf5ec]';
    const fields = [
        { key: 'employee_number' as const, label: 'Nomor karyawan', required: true },
        { key: 'first_name' as const, label: 'Nama depan', required: true },
        { key: 'last_name' as const, label: 'Nama belakang' },
        { key: 'display_name' as const, label: 'Nama tampilan' },
        { key: 'email' as const, label: 'Email', type: 'email' },
        { key: 'phone' as const, label: 'Nomor telepon', type: 'tel' },
        { key: 'join_date' as const, label: 'Tanggal bergabung', type: 'date', required: true },
        { key: 'birth_date' as const, label: 'Tanggal lahir', type: 'date' },
    ];

    return <section className={`${panelClass} mt-4`} aria-labelledby="employee-form-title">
        <div className="flex flex-wrap items-start justify-between gap-3"><div><h2 id="employee-form-title" className="font-heading text-base font-bold">{employee ? 'Ubah Karyawan' : 'Tambah Karyawan'}</h2><p className="mt-1 text-xs text-[#8a9990]">Kolom bertanda * wajib diisi.</p></div><button type="button" onClick={onClose} disabled={form.processing} className="text-xs font-semibold text-[#60766a] hover:text-[#174e40]">Tutup</button></div>
        <form onSubmit={submit} className="mt-5">
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {fields.map((field) => <label key={field.key} className="text-xs font-semibold text-[#52665a]">{field.label}{field.required && ' *'}<input type={field.type ?? 'text'} required={field.required} value={form.data[field.key]} onChange={(event) => form.setData(field.key, event.target.value)} aria-invalid={Boolean(form.errors[field.key])} className={inputClass} />{form.errors[field.key] && <span role="alert" className="mt-1 block text-xs text-red-700">{form.errors[field.key]}</span>}</label>)}
                <label className="text-xs font-semibold text-[#52665a]">Jenis kelamin<select value={form.data.gender} onChange={(event) => form.setData('gender', event.target.value)} aria-invalid={Boolean(form.errors.gender)} className={inputClass}><option value="">Tidak dipilih</option><option value="female">Perempuan</option><option value="male">Laki-laki</option><option value="non_binary">Nonbiner</option><option value="prefer_not_to_say">Tidak ingin menyebutkan</option></select>{form.errors.gender && <span role="alert" className="mt-1 block text-xs text-red-700">{form.errors.gender}</span>}</label>
                <label className="text-xs font-semibold text-[#52665a] sm:col-span-2">Alamat<textarea rows={2} value={form.data.address} onChange={(event) => form.setData('address', event.target.value)} aria-invalid={Boolean(form.errors.address)} className={inputClass} />{form.errors.address && <span role="alert" className="mt-1 block text-xs text-red-700">{form.errors.address}</span>}</label>
            </div>
            <div className="mt-5 flex items-center gap-3"><button type="submit" disabled={form.processing} className="rounded-xl bg-[#174e40] px-5 py-2.5 text-xs font-semibold text-white hover:bg-[#103d32] disabled:opacity-60">{form.processing ? 'Menyimpan...' : 'Simpan'}</button><button type="button" disabled={form.processing} onClick={onClose} className="rounded-xl border border-[#dfe8df] px-5 py-2.5 text-xs font-semibold text-[#60766a]">Batal</button></div>
        </form>
    </section>;
}

export default function Employees(props: Props) {
    const { tenants, selectedTenantId, canEdit, createUrl, employees } = props;
    const [search, setSearch] = useState(props.search);
    const [editing, setEditing] = useState<Employee | 'new' | null>(null);
    const [details, setDetails] = useState<Employee | null>(null);
    const [message, setMessage] = useState('');
    const [actionError, setActionError] = useState('');
    const [busy, setBusy] = useState(false);

    function changeTenant(tenant: string) {
        setEditing(null);
        setDetails(null);
        setSearch('');
        setMessage('');
        setActionError('');
        router.get(props.navigation.employees, tenant ? { tenant } : {});
    }

    function searchEmployees(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(props.navigation.employees, { tenant: selectedTenantId, search }, { preserveState: true });
    }

    function showErrors(errors: Record<string, string>) {
        setActionError(Object.values(errors).join(' '));
    }

    function changeStatus(employee: Employee, status: string) {
        if (status === employee.status) return;
        const terminal = status === 'resigned' || status === 'terminated';
        const prompt = terminal
            ? `Ubah status ${employee.first_name} menjadi ${statuses[status]}? Status ini tidak dapat diubah kembali.`
            : `Ubah status ${employee.first_name} menjadi ${statuses[status]}?`;
        if (!window.confirm(prompt)) return;
        setActionError('');
        setMessage('');
        router.patch(employee.status_url, { status }, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: showErrors,
            onSuccess: () => { setSearch(''); setDetails(null); setMessage('Status karyawan berhasil diperbarui.'); },
        });
    }

    function archive(employee: Employee) {
        if (!window.confirm(`Arsipkan ${employee.first_name} ${employee.last_name ?? ''}? Data akan dihapus dari daftar aktif dan hanya dapat dipulihkan melalui proses administratif.`)) return;
        setActionError('');
        setMessage('');
        router.delete(employee.destroy_url, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: showErrors,
            onSuccess: () => { setSearch(''); setEditing(null); setDetails(null); setMessage('Karyawan berhasil diarsipkan.'); },
        });
    }

    return <PortalLayout {...props} active="employees" title="Karyawan">
        <div className="flex flex-wrap items-end justify-between gap-4"><PageHeading eyebrow="Manajemen SDM" title="Karyawan" description="Lihat dan kelola informasi karyawan perusahaan." />{createUrl && <button type="button" onClick={() => { setEditing('new'); setDetails(null); setMessage(''); }} className="flex items-center gap-2 rounded-xl bg-[#174e40] px-4 py-3 text-xs font-semibold text-white hover:bg-[#103d32]"><PlusIcon size={16} />Tambah Karyawan</button>}</div>
        <div className={`${panelClass} mt-6 flex flex-wrap items-end gap-4`}><label className="min-w-[220px] flex-1 text-xs font-semibold text-[#52665a]">Perusahaan<select value={selectedTenantId ?? ''} onChange={(event) => changeTenant(event.target.value)} disabled={busy} className="mt-1.5 w-full rounded-xl border border-[#dfe8df] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#6b9b7c]"><option value="">Pilih perusahaan</option>{tenants.map((tenant) => <option key={tenant.id} value={tenant.id}>{tenant.name} ({tenant.role === 'owner' ? 'Owner' : 'HR'})</option>)}</select></label><p className="pb-2 text-xs text-[#8a9990]">{selectedTenantId ? canEdit ? 'Owner dapat menambah, mengubah, dan mengarsipkan karyawan.' : 'HR dapat melihat dan menambah karyawan. Pengubahan dan arsip hanya untuk owner.' : 'Pilih perusahaan untuk melihat data karyawan.'}</p></div>
        {message && <p role="status" className="mt-4 rounded-xl bg-[#eaf6ed] px-4 py-3 text-xs text-[#3d8056]">{message}</p>}
        {actionError && <p role="alert" className="mt-4 rounded-xl bg-[#fceceb] px-4 py-3 text-xs text-[#a64942]">{actionError}</p>}
        {editing && createUrl && <EmployeeForm key={editing === 'new' ? 'new' : editing.id} employee={editing === 'new' ? null : editing} createUrl={createUrl} onClose={() => setEditing(null)} onSaved={() => { setSearch(''); setEditing(null); setMessage('Data karyawan berhasil disimpan.'); }} />}
        {details && <section className={`${panelClass} mt-4`} aria-labelledby="employee-detail-title"><div className="flex justify-between gap-3"><h2 id="employee-detail-title" className="font-heading text-base font-bold">Detail Karyawan</h2><button type="button" onClick={() => setDetails(null)} className="text-xs font-semibold text-[#60766a]">Tutup</button></div><dl className="mt-4 grid gap-4 text-xs sm:grid-cols-2 lg:grid-cols-3">{[
            ['Nomor karyawan', details.employee_number], ['Nama', `${details.first_name} ${details.last_name ?? ''}`], ['Nama tampilan', details.display_name], ['Email', details.email], ['Telepon', details.phone], ['Tanggal bergabung', details.join_date], ['Tanggal lahir', details.birth_date], ['Jenis kelamin', ({ female: 'Perempuan', male: 'Laki-laki', non_binary: 'Nonbiner', prefer_not_to_say: 'Tidak ingin menyebutkan' } as Record<string, string>)[details.gender ?? '']], ['Alamat', details.address], ['Departemen', details.department], ['Jabatan', details.position], ['Status', statuses[details.status] ?? details.status],
        ].map(([label, value]) => <div key={label}><dt className="text-[#91a095]">{label}</dt><dd className="mt-1 break-words font-semibold text-[#52665a]">{value || '—'}</dd></div>)}</dl></section>}
        {employees && <section className={`${panelClass} mt-4 !p-0`}>
            <div className="flex flex-wrap items-end justify-between gap-4 border-b border-[#edf1ed] p-5"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">Daftar Karyawan</h2><p className="mt-1 text-xs text-[#9aa79e]">{employees.total} karyawan · Halaman {employees.current_page} dari {employees.last_page}</p></div><form onSubmit={searchEmployees} className="flex w-full items-end gap-2 sm:w-auto"><SearchField value={search} onChange={setSearch} label="Cari nama, nomor, atau email" /><button type="submit" className="h-10 rounded-xl border border-[#dfe8df] px-4 text-xs font-semibold text-[#52665a] hover:bg-[#f5f8f4]">Cari</button></form></div>
            <div className="overflow-x-auto"><table className="w-full min-w-[800px] text-left text-xs"><thead className="bg-[#f8faf8] text-[10px] font-semibold tracking-wider text-[#91a095] uppercase"><tr><th scope="col" className="px-5 py-3">Karyawan</th><th scope="col" className="px-5 py-3">Nomor</th><th scope="col" className="px-5 py-3">Departemen</th><th scope="col" className="px-5 py-3">Jabatan</th><th scope="col" className="px-5 py-3">Status</th><th scope="col" className="px-5 py-3">Tindakan</th></tr></thead><tbody className="divide-y divide-[#f0f3ef]">{employees.data.map((employee) => <tr key={employee.id} className="hover:bg-[#fafcf9]"><td className="px-5 py-4"><p className="font-semibold text-[#34473b]">{employee.display_name || `${employee.first_name} ${employee.last_name ?? ''}`}</p><p className="mt-1 text-[11px] text-[#9aa79e]">{employee.email || '—'}</p></td><td className="px-5 py-4 text-[#74847a]">{employee.employee_number}</td><td className="px-5 py-4 text-[#74847a]">{employee.department || '—'}</td><td className="px-5 py-4 text-[#74847a]">{employee.position || '—'}</td><td className="px-5 py-4">{canEdit ? <select aria-label={`Status ${employee.first_name} ${employee.last_name ?? ''}`} disabled={busy || ['resigned', 'terminated'].includes(employee.status)} value={employee.status} onChange={(event) => changeStatus(employee, event.target.value)} className="rounded-lg border border-[#e4eae4] bg-white px-2 py-1.5 text-xs text-[#52665a] disabled:opacity-60">{Object.entries(statuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select> : <StatusBadge tone={employee.status === 'active' ? 'green' : 'neutral'}>{statuses[employee.status] ?? employee.status}</StatusBadge>}</td><td className="px-5 py-4"><div className="flex gap-3 whitespace-nowrap"><Link href={employee.profile_url} className="font-semibold text-[#28744d]">Profil</Link><button type="button" onClick={() => { setDetails(employee); setEditing(null); }} className="font-semibold text-[#28744d]">Detail</button>{canEdit && <><button type="button" onClick={() => { setEditing(employee); setDetails(null); setMessage(''); }} className="font-semibold text-[#28744d]">Ubah</button><button type="button" disabled={busy || !['resigned', 'terminated'].includes(employee.status)} title="Hanya karyawan mengundurkan diri atau diberhentikan yang dapat diarsipkan." onClick={() => archive(employee)} className="font-semibold text-[#ae514b] disabled:cursor-not-allowed disabled:opacity-40">Arsipkan</button></>}</div></td></tr>)}</tbody></table></div>
            {employees.data.length === 0 && <p className="px-5 py-10 text-center text-sm text-[#8a9990]">Tidak ada karyawan yang ditemukan.</p>}
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[#edf1ed] px-5 py-4 text-xs text-[#8a9990]"><p>Arsip hanya tersedia untuk karyawan yang mengundurkan diri atau diberhentikan dan tidak memiliki kontrak aktif.</p><div className="flex gap-3">{employees.prev_page_url && <Link href={employees.prev_page_url} className="font-semibold text-[#28744d]">Sebelumnya</Link>}{employees.next_page_url && <Link href={employees.next_page_url} className="font-semibold text-[#28744d]">Berikutnya</Link>}</div></div>
        </section>}
    </PortalLayout>;
}
