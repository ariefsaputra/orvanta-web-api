import { router, useForm } from '@inertiajs/react';
import { BuildingsIcon } from '@phosphor-icons/react/Buildings';
import { ClockIcon } from '@phosphor-icons/react/Clock';
import { GearSixIcon } from '@phosphor-icons/react/GearSix';
import { ShieldCheckIcon } from '@phosphor-icons/react/ShieldCheck';
import { lazy, Suspense, useState, type FormEvent } from 'react';
import PortalLayout, { panelClass, PreviewNotice, type PortalPageProps } from '../../PortalLayout';
import { PageHeading, StatusBadge } from '../../PortalPreview';

const WorkLocationForm = lazy(() => import('./WorkLocationForm'));

const groups = [
    {
        title: 'Profil Perusahaan',
        description: 'Informasi dasar organisasi.',
        icon: BuildingsIcon,
        fields: [{ label: 'Nama perusahaan', value: 'Perusahaan Contoh' }, { label: 'Lokasi', value: 'Jakarta, Indonesia' }],
    },
    {
        title: 'Waktu & Kehadiran',
        description: 'Preferensi waktu kerja perusahaan.',
        icon: ClockIcon,
        fields: [{ label: 'Zona waktu', value: 'WIB (Asia/Jakarta)' }, { label: 'Hari kerja', value: 'Senin–Jumat' }],
    },
    {
        title: 'Akses & Keamanan',
        description: 'Pengaturan akses pengguna portal.',
        icon: ShieldCheckIcon,
        fields: [{ label: 'Metode masuk', value: 'Email dan kata sandi' }, { label: 'Akses portal', value: 'Administrator' }],
    },
    {
        title: 'Preferensi Umum',
        description: 'Tampilan dan preferensi portal.',
        icon: GearSixIcon,
        fields: [{ label: 'Bahasa', value: 'Bahasa Indonesia' }, { label: 'Format mata uang', value: 'Rupiah (IDR)' }],
    },
];

type DefaultVersion = { location: string; schedule: string; timezone: string; effective_from: string };
type Props = PortalPageProps & {
    tenants: { id: string; name: string; role: string }[];
    selectedTenantId: string | null;
    canManageDefaults: boolean;
    defaultOverview: { active: DefaultVersion | null; upcoming: DefaultVersion | null; next_effective_from: string | null } | null;
    defaultLocations: { id: string; name: string; timezone: string }[];
    defaultSchedules: { id: string; name: string; code: string }[];
    defaultUrl: string | null;
    workLocationUrl: string | null;
    reverseGeocodeUrl: string | null;
    mapsPublicKey: string | null;
    geocodingAvailable: boolean;
};

function AttendanceDefaults({ props }: { props: Props }) {
    const form = useForm({ work_location_id: '', work_schedule_id: '' });
    const [message, setMessage] = useState('');
    const { defaultOverview, defaultLocations, defaultSchedules, defaultUrl } = props;
    const inputClass = 'mt-1.5 w-full rounded-xl border border-[#dfe8df] bg-white px-3 py-2.5 text-sm text-[#34473b] outline-none focus:border-[#6b9b7c] focus:ring-4 focus:ring-[#edf5ec]';

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!defaultUrl) return;
        if (!window.confirm('Simpan versi default absensi baru? Perubahan dapat memengaruhi absensi aktual dan riwayat konfigurasi tidak dapat dihapus.')) return;
        setMessage('');
        form.post(defaultUrl, {
            preserveScroll: true,
            onSuccess: () => { form.reset(); setMessage('Konfigurasi default berhasil disimpan. Periksa tanggal berlakunya di bawah.'); },
        });
    }

    function version(title: string, value: DefaultVersion | null) {
        return <div className="rounded-xl bg-[#f7faf6] p-4"><h3 className="text-xs font-bold text-[#385a49]">{title}</h3>{value ? <dl className="mt-3 grid gap-3 text-xs sm:grid-cols-2 lg:grid-cols-4">{[['Lokasi', value.location], ['Jadwal', value.schedule], ['Zona waktu', value.timezone], ['Mulai berlaku', value.effective_from]].map(([label, text]) => <div key={label}><dt className="text-[#91a095]">{label}</dt><dd className="mt-1 break-words font-semibold text-[#52665a]">{text}</dd></div>)}</dl> : <p className="mt-2 text-xs text-[#8a9990]">Belum ada.</p>}</div>;
    }

    return <section className={`${panelClass} mt-5`} aria-labelledby="attendance-default-title">
        <div className="flex items-start gap-3"><span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#edf7ed] text-[#40835b]"><ClockIcon size={22} /></span><div><h2 id="attendance-default-title" className="font-heading text-base font-bold">Default Absensi Perusahaan</h2><p className="mt-1 text-xs leading-5 text-[#8a9990]">Pilih lokasi dan jadwal default dari konfigurasi perusahaan yang tersedia.</p></div></div>
        <div role="note" className="mt-4 rounded-xl border border-[#eadfbb] bg-[#fffbef] px-4 py-3 text-xs leading-5 text-[#856d35]"><strong>Tahap 1 — berlaku pada absensi aktual.</strong> Lokasi HR karyawan tetap didahulukan; default dipakai hanya jika penugasan HR yang berlaku tidak memiliki lokasi. Karyawan tanpa penugasan HR belum dapat absen menggunakan default. Lokasi tambahan di profil belum memengaruhi absensi. Aturan multilokasi yang disepakati belum diimplementasikan.</div>
        {message && <p role="status" className="mt-4 rounded-xl bg-[#eaf6ed] px-4 py-3 text-xs text-[#3d8056]">{message}</p>}
        {!props.selectedTenantId && <p className="mt-4 text-xs text-[#8a9990]">Pilih perusahaan untuk melihat konfigurasi.</p>}
        {props.selectedTenantId && !props.canManageDefaults && <p className="mt-4 text-xs text-[#8a9990]">Hanya owner yang dapat melihat dan mengubah default absensi.</p>}
        {defaultOverview && <>
            <div className="mt-4 grid gap-3">{version('Konfigurasi aktif', defaultOverview.active)}{version('Konfigurasi berikutnya', defaultOverview.upcoming)}</div>
            <p className="mt-3 text-xs leading-5 text-[#8a9990]">Versi pertama berlaku hari ini menurut zona waktu lokasi. Versi selanjutnya berlaku paling cepat hari setelah versi terakhir; beberapa versi dapat mengantre. Lokasi, zona waktu, jadwal, dan shift yang sudah digunakan tidak dapat diubah; buat konfigurasi baru untuk perubahan.</p>
            {defaultLocations.length > 0 && defaultSchedules.length > 0 ? <form onSubmit={submit} className="mt-5 border-t border-[#edf1ed] pt-5">
                <div className="grid gap-4 md:grid-cols-2">
                    <label className="text-xs font-semibold text-[#52665a]">Lokasi default *<select required value={form.data.work_location_id} onChange={(event) => form.setData('work_location_id', event.target.value)} aria-invalid={Boolean(form.errors.work_location_id)} className={inputClass}><option value="">Pilih lokasi</option>{defaultLocations.map((location) => <option key={location.id} value={location.id}>{location.name} ({location.timezone})</option>)}</select>{form.errors.work_location_id && <span role="alert" className="mt-1 block text-red-700">{form.errors.work_location_id}</span>}</label>
                    <label className="text-xs font-semibold text-[#52665a]">Jadwal default *<select required value={form.data.work_schedule_id} onChange={(event) => form.setData('work_schedule_id', event.target.value)} aria-invalid={Boolean(form.errors.work_schedule_id)} className={inputClass}><option value="">Pilih jadwal</option>{defaultSchedules.map((schedule) => <option key={schedule.id} value={schedule.id}>{schedule.name} ({schedule.code})</option>)}</select>{form.errors.work_schedule_id && <span role="alert" className="mt-1 block text-red-700">{form.errors.work_schedule_id}</span>}</label>
                </div>
                <button type="submit" disabled={form.processing} className="mt-4 rounded-xl bg-[#174e40] px-5 py-2.5 text-xs font-semibold text-white hover:bg-[#103d32] disabled:opacity-60">{form.processing ? 'Menyimpan...' : 'Simpan default absensi'}</button>
            </form> : <p className="mt-4 text-xs leading-5 text-[#8a9990]">Diperlukan lokasi aktif dengan geofence dan zona waktu serta jadwal aktif yang lengkap. Tambahkan lokasi melalui portal; konfigurasi jadwal tersedia melalui API administrasi.</p>}
        </>}
    </section>;
}

export default function Settings(props: Props) {
    const [creatingLocation, setCreatingLocation] = useState(false);
    const [locationMessage, setLocationMessage] = useState('');

    function changeTenant(tenant: string) {
        setCreatingLocation(false);
        setLocationMessage('');
        router.get(props.navigation.settings, tenant ? { tenant } : {});
    }

    return <PortalLayout {...props} active="settings" title="Pengaturan">
        {creatingLocation && props.workLocationUrl && props.reverseGeocodeUrl
            ? <Suspense fallback={<p role="status" className="mt-3 text-xs text-[#8a9990]">Memuat formulir lokasi...</p>}>
                <WorkLocationForm
                    key={props.selectedTenantId}
                    storeUrl={props.workLocationUrl}
                    reverseUrl={props.reverseGeocodeUrl}
                    mapsPublicKey={props.mapsPublicKey}
                    geocodingAvailable={props.geocodingAvailable}
                    onClose={() => setCreatingLocation(false)}
                    onSaved={() => {
                        setCreatingLocation(false);
                        setLocationMessage('Lokasi kerja berhasil dibuat. Pilih lokasi tersebut pada pengaturan default bila diperlukan.');
                    }}
                />
            </Suspense>
            : <>
                {creatingLocation && <p role="alert" className="mt-3 rounded-xl bg-[#fffbef] px-4 py-3 text-xs text-[#856d35]">Formulir lokasi tidak dapat dibuka untuk perusahaan ini.</p>}
                <PageHeading eyebrow="Preferensi portal" title="Pengaturan" description="Lihat gambaran pengaturan perusahaan dan preferensi portal." />
                <div className={`${panelClass} mt-6`}><label className="block text-xs font-semibold text-[#52665a]">Perusahaan<select value={props.selectedTenantId ?? ''} onChange={(event) => changeTenant(event.target.value)} className="mt-1.5 w-full max-w-md rounded-xl border border-[#dfe8df] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#6b9b7c]"><option value="">Pilih perusahaan</option>{props.tenants.map((tenant) => <option key={tenant.id} value={tenant.id}>{tenant.name} ({tenant.role === 'owner' ? 'Owner' : 'HR'})</option>)}</select></label></div>
                {props.workLocationUrl && props.reverseGeocodeUrl && <div className="mt-5"><button type="button" onClick={() => { setCreatingLocation(true); setLocationMessage(''); }} className="rounded-xl border border-[#dfe8df] bg-white px-4 py-2.5 text-xs font-semibold text-[#28744d]">Tambah lokasi kerja</button>{locationMessage && <p role="status" className="mt-3 rounded-xl bg-[#eaf6ed] px-4 py-3 text-xs text-[#3d8056]">{locationMessage}</p>}</div>}
                <AttendanceDefaults key={props.selectedTenantId ?? 'none'} props={props} />
                <PreviewNotice>Bagian contoh di bawah ini bukan konfigurasi aktif dan belum dapat diubah.</PreviewNotice>
                <div className="mt-5 grid gap-4 xl:grid-cols-2">{groups.map(({ title, description, icon: Icon, fields }) => <section key={title} className={panelClass}>
                    <div className="flex items-start gap-3"><span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#edf7ed] text-[#40835b]"><Icon size={22} /></span><div className="min-w-0 flex-1"><h2 className="font-heading text-base font-bold tracking-[-0.03em]">{title}</h2><p className="mt-1 text-xs leading-5 text-[#9aa79e]">{description}</p></div><StatusBadge tone="neutral">Contoh</StatusBadge></div>
                    <dl className="mt-5 divide-y divide-[#f0f3ef]">{fields.map((field) => <div key={field.label} className="flex flex-wrap items-center justify-between gap-2 py-3 text-xs"><dt className="text-[#91a095]">{field.label}</dt><dd className="font-semibold text-[#52665a]">{field.value}</dd></div>)}</dl>
                </section>)}</div>
            </>}
    </PortalLayout>;
}
