import { useForm } from '@inertiajs/react';
import { ArrowLeftIcon } from '@phosphor-icons/react/ArrowLeft';
import { CrosshairIcon } from '@phosphor-icons/react/Crosshair';
import { InfoIcon } from '@phosphor-icons/react/Info';
import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { useEffect, useRef, useState, type FormEvent } from 'react';

type Props = {
    storeUrl: string;
    reverseUrl: string;
    mapsPublicKey: string | null;
    geocodingAvailable: boolean;
    onClose: () => void;
    onSaved: () => void;
};

const inputClass = 'mt-1.5 w-full rounded-lg border border-[#d6ddd8] bg-white px-3 py-2.5 text-[13px] text-[#26332e] outline-none focus:border-[#4c83d6] focus:ring-4 focus:ring-[#eaf1ff]';
const labelClass = 'block text-xs font-semibold text-[#25312d]';

function coordinates(latitude: string, longitude: string): [number, number] | null {
    if (latitude.trim() === '' || longitude.trim() === '') {
        return null;
    }

    const lat = Number(latitude);
    const lon = Number(longitude);

    return Number.isFinite(lat) && Number.isFinite(lon) && lat >= -90 && lat <= 90 && lon >= -180 && lon <= 180
        ? [lon, lat]
        : null;
}

function circlePolygon([longitude, latitude]: [number, number], radius: number): number[][] {
    const earthRadius = 6371008.8;
    const angularRadius = radius / earthRadius;
    const latitudeRadians = latitude * Math.PI / 180;
    const longitudeRadians = longitude * Math.PI / 180;
    const points: number[][] = [];

    for (let bearing = 0; bearing <= 360; bearing += 6) {
        const bearingRadians = bearing * Math.PI / 180;
        const destinationLatitude = Math.asin(
            Math.sin(latitudeRadians) * Math.cos(angularRadius)
            + Math.cos(latitudeRadians) * Math.sin(angularRadius) * Math.cos(bearingRadians),
        );
        const destinationLongitude = longitudeRadians + Math.atan2(
            Math.sin(bearingRadians) * Math.sin(angularRadius) * Math.cos(latitudeRadians),
            Math.cos(angularRadius) - Math.sin(latitudeRadians) * Math.sin(destinationLatitude),
        );
        points.push([destinationLongitude * 180 / Math.PI, destinationLatitude * 180 / Math.PI]);
    }

    return points;
}

function LocationMap({
    mapsPublicKey,
    latitude,
    longitude,
    radius,
    onPick,
}: {
    mapsPublicKey: string;
    latitude: string;
    longitude: string;
    radius: string;
    onPick: (lat: number, lon: number) => void;
}) {
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);
    const markerRef = useRef<maplibregl.Marker | null>(null);
    const onPickRef = useRef(onPick);
    const hasCenteredRef = useRef(false);
    const [error, setError] = useState('');
    const [mapReady, setMapReady] = useState(false);
    onPickRef.current = onPick;

    useEffect(() => {
        if (!container.current) {
            return;
        }

        let map: maplibregl.Map;
        try {
            maplibregl.setWorkerUrl(workerUrl);
            map = new maplibregl.Map({
                container: container.current,
                style: `https://api.overpass.ch/v1/${encodeURIComponent(mapsPublicKey)}/maps/styles/light.json?lang=en`,
                center: [106.8272, -6.1754],
                zoom: 12,
            });
        } catch (error) {
            if (!(error instanceof maplibregl.GPUInitializationError)) {
                throw error;
            }
            setError('Peta tidak didukung oleh browser ini. Masukkan koordinat secara manual.');

            return;
        }

        mapRef.current = map;
        setMapReady(false);
        map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
        map.on('click', (event) => {
            const point = event.lngLat.wrap();
            onPickRef.current(point.lat, point.lng);
        });
        map.on('load', () => {
            map.addSource('attendance-geofence', {
                type: 'geojson',
                data: { type: 'FeatureCollection', features: [] },
            });
            map.addLayer({
                id: 'attendance-geofence-fill',
                type: 'fill',
                source: 'attendance-geofence',
                paint: { 'fill-color': '#35b8d5', 'fill-opacity': 0.24 },
            });
            map.addLayer({
                id: 'attendance-geofence-outline',
                type: 'line',
                source: 'attendance-geofence',
                paint: { 'line-color': '#1599b8', 'line-width': 2, 'line-dasharray': [2, 1.5] },
            });
            setMapReady(true);
        });
        map.on('error', () => setError('Peta tidak dapat dimuat sepenuhnya. Periksa kunci peta, izin referer, dan koneksi.'));

        return () => {
            markerRef.current?.remove();
            markerRef.current = null;
            map.remove();
            mapRef.current = null;
            hasCenteredRef.current = false;
        };
    }, [mapsPublicKey]);

    useEffect(() => {
        const point = coordinates(latitude, longitude);
        const map = mapRef.current;
        if (!map || !point) {
            markerRef.current?.remove();
            markerRef.current = null;
            hasCenteredRef.current = false;

            return;
        }

        if (!markerRef.current) {
            markerRef.current = new maplibregl.Marker({ color: '#d94f42' }).setLngLat(point).addTo(map);
        } else {
            markerRef.current.setLngLat(point);
        }

        if (!hasCenteredRef.current) {
            map.flyTo({ center: point, zoom: Math.max(map.getZoom(), 15), duration: 500 });
            hasCenteredRef.current = true;
        }
    }, [latitude, longitude, mapsPublicKey]);

    useEffect(() => {
        const map = mapRef.current;
        const point = coordinates(latitude, longitude);
        const radiusInMeters = Number(radius);
        if (!mapReady || !map || !map.isStyleLoaded() || !map.getSource('attendance-geofence')) {
            return;
        }

        const source = map.getSource('attendance-geofence') as maplibregl.GeoJSONSource;
        if (!point || !Number.isFinite(radiusInMeters) || radiusInMeters <= 0) {
            source.setData({ type: 'FeatureCollection', features: [] });

            return;
        }

        source.setData({
            type: 'Feature',
            properties: {},
            geometry: { type: 'Polygon', coordinates: [circlePolygon(point, radiusInMeters)] },
        });
    }, [latitude, longitude, radius, mapsPublicKey, mapReady]);

    function centerOnPin() {
        const point = coordinates(latitude, longitude);
        if (point) {
            mapRef.current?.flyTo({ center: point, zoom: Math.max(mapRef.current.getZoom(), 15) });
        }
    }

    return <div className="relative h-[440px] w-full overflow-hidden bg-[#e8eef0] xl:h-full xl:min-h-[680px]">
        <div className="absolute inset-0">
            <div ref={container} aria-label="Peta lokasi kerja" className="h-full w-full" />
        </div>
        {error && <p role="alert" className="absolute bottom-16 left-4 right-4 z-10 rounded-lg bg-white/95 p-3 text-xs text-red-700 shadow">{error}</p>}
        {coordinates(latitude, longitude) && Number(radius) > 0 && <span className="absolute top-5 left-5 z-10 rounded-md bg-white/95 px-2.5 py-1.5 text-[11px] font-medium text-[#27332e] shadow-sm">Radius: {radius} m</span>}
        <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer" className="absolute bottom-1 left-2 z-10 rounded bg-white/80 px-1.5 py-0.5 text-[9px] text-[#52615a]">© Kontributor OpenStreetMap</a>
        <button type="button" disabled={!coordinates(latitude, longitude)} onClick={centerOnPin} className="absolute right-4 bottom-4 z-10 inline-flex items-center gap-2 rounded-lg border border-[#d9dfdc] bg-white px-3 py-2.5 text-xs font-semibold text-[#26332e] shadow-sm hover:bg-[#f8faf9] disabled:cursor-not-allowed disabled:opacity-50">
            <CrosshairIcon size={16} /> Pusatkan ke Pin
        </button>
    </div>;
}

export default function WorkLocationForm({ storeUrl, reverseUrl, mapsPublicKey, geocodingAvailable, onClose, onSaved }: Props) {
    const form = useForm({ code: '', name: '', address: '', latitude: '', longitude: '', geofence_radius_meters: '', timezone: '' });
    const [suggestion, setSuggestion] = useState<string | null>(null);
    const [geocodeError, setGeocodeError] = useState('');
    const [searching, setSearching] = useState(false);
    const controller = useRef<AbortController | null>(null);
    const point = coordinates(form.data.latitude, form.data.longitude);
    const radiusValue = Number(form.data.geofence_radius_meters);

    useEffect(() => {
        controller.current?.abort();
        controller.current = null;
        setSuggestion(null);
        setGeocodeError('');
        setSearching(false);
    }, [form.data.latitude, form.data.longitude]);

    useEffect(() => () => controller.current?.abort(), []);

    async function findAddress() {
        if (!point) {
            return;
        }

        const token = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
        if (!token) {
            setGeocodeError('Sesi keamanan tidak tersedia. Muat ulang halaman.');

            return;
        }

        controller.current?.abort();
        const current = new AbortController();
        controller.current = current;
        setSearching(true);
        setSuggestion(null);
        setGeocodeError('');

        try {
            const response = await fetch(reverseUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) },
                body: JSON.stringify({ latitude: point[1], longitude: point[0] }),
                signal: current.signal,
            });
            const body: { address?: string | null; message?: string } = await response.json();
            if (!response.ok) {
                throw new Error(body.message || 'Pencarian alamat gagal.');
            }
            if (controller.current !== current) {
                return;
            }
            if (typeof body.address === 'string' && body.address.length > 10000) {
                setGeocodeError('Alamat terlalu panjang. Masukkan alamat secara manual.');
            } else if (typeof body.address === 'string' && body.address.trim()) {
                setSuggestion(body.address);
            } else {
                setGeocodeError('Alamat tidak ditemukan. Masukkan alamat secara manual.');
            }
        } catch (error) {
            if (current.signal.aborted) {
                return;
            }
            setGeocodeError(error instanceof Error ? error.message : 'Pencarian alamat gagal.');
        } finally {
            if (controller.current === current) {
                controller.current = null;
                setSearching(false);
            }
        }
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(storeUrl, { preserveScroll: true, onSuccess: onSaved });
    }

    return <section className="mt-5 grid overflow-hidden rounded-2xl border border-[#e1e6e3] bg-white shadow-sm xl:min-h-[680px] xl:grid-cols-[410px_minmax(0,1fr)]" aria-labelledby="create-location-title">
        <div className="flex min-h-0 flex-col">
            <div className="border-b border-[#e8ece9] px-5 py-4">
                <button type="button" disabled={form.processing} onClick={onClose} className="inline-flex items-center gap-2 text-xs font-medium text-[#52615a] hover:text-[#1d2925] disabled:opacity-50">
                    <ArrowLeftIcon size={15} /> Kembali ke Pengaturan
                </button>
            </div>
            <div className="min-h-0 flex-1 px-5 py-5 xl:overflow-y-auto">
                <h2 id="create-location-title" className="font-heading text-lg font-bold tracking-[-0.03em] text-[#17221e]">Pengaturan Lokasi Kantor</h2>
                <p className="mt-1 text-xs leading-5 text-[#65716b]">Kelola titik koordinat dan radius wilayah absensi karyawan.</p>
                <form id="work-location-form" onSubmit={submit} className="mt-5 space-y-4">
                    <label className={labelClass}>Nama Lokasi *
                        <input required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} aria-invalid={Boolean(form.errors.name)} className={inputClass} />
                        {form.errors.name && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.name}</span>}
                    </label>
                    <label className={labelClass}>Kode Lokasi *
                        <input required maxLength={50} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} aria-invalid={Boolean(form.errors.code)} className={inputClass} />
                        {form.errors.code && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.code}</span>}
                    </label>
                    <label className={labelClass}>Alamat Lengkap <span className="font-normal text-[#758079]">(opsional)</span>
                        <textarea rows={3} maxLength={10000} value={form.data.address} onChange={(event) => form.setData('address', event.target.value)} aria-invalid={Boolean(form.errors.address)} className={inputClass} />
                        {form.errors.address && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.address}</span>}
                    </label>
                    <div className="grid grid-cols-2 gap-3">
                        <label className={labelClass}>Latitude *
                            <input type="number" step="any" min="-90" max="90" required value={form.data.latitude} onChange={(event) => form.setData('latitude', event.target.value)} aria-invalid={Boolean(form.errors.latitude)} className={inputClass} />
                            {form.errors.latitude && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.latitude}</span>}
                        </label>
                        <label className={labelClass}>Longitude *
                            <input type="number" step="any" min="-180" max="180" required value={form.data.longitude} onChange={(event) => form.setData('longitude', event.target.value)} aria-invalid={Boolean(form.errors.longitude)} className={inputClass} />
                            {form.errors.longitude && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.longitude}</span>}
                        </label>
                    </div>
                    <div>
                        <div className="flex items-center justify-between gap-3">
                            <label htmlFor="work-location-radius" className={labelClass}>Radius Absensi (meter) *</label>
                            <div className="flex items-center rounded-lg border border-[#d6ddd8] bg-white">
                                <input id="work-location-radius" type="number" min="1" max="100000" step="1" required value={form.data.geofence_radius_meters} onChange={(event) => form.setData('geofence_radius_meters', event.target.value)} aria-invalid={Boolean(form.errors.geofence_radius_meters)} aria-label="Radius absensi dalam meter" className="w-16 border-0 bg-transparent py-2 pr-0 pl-2 text-right text-xs outline-none" />
                                <span className="px-2 text-xs text-[#68746d]">m</span>
                            </div>
                        </div>
                        <input type="range" min="1" max="1000" step="1" value={Number.isFinite(radiusValue) && radiusValue > 0 ? Math.min(radiusValue, 1000) : 1} onChange={(event) => form.setData('geofence_radius_meters', event.target.value)} aria-label="Atur radius hingga 1.000 meter" className="mt-3 h-1.5 w-full cursor-pointer accent-[#3672d8]" />
                        {form.errors.geofence_radius_meters && <span role="alert" className="mt-1 block text-xs font-normal text-red-700">{form.errors.geofence_radius_meters}</span>}
                        <div role="note" className="mt-2 flex items-start gap-2 rounded-lg bg-[#f7f9f8] px-3 py-2.5 text-[11px] leading-4 text-[#65716b]">
                            <InfoIcon size={15} className="mt-0.5 shrink-0" />
                            <span>Geser untuk radius hingga 1.000 m. Nilai yang lebih besar dapat dimasukkan pada kolom angka.</span>
                        </div>
                    </div>
                    <label className={labelClass}>Zona Waktu *
                        <input required list="work-location-timezones" placeholder="Asia/Jakarta" value={form.data.timezone} onChange={(event) => form.setData('timezone', event.target.value)} aria-invalid={Boolean(form.errors.timezone)} className={inputClass} />
                        <datalist id="work-location-timezones"><option value="Asia/Jakarta" /><option value="Asia/Makassar" /><option value="Asia/Jayapura" /></datalist>
                        {form.errors.timezone && <span role="alert" className="mt-1 block font-normal text-red-700">{form.errors.timezone}</span>}
                    </label>
                    <div>
                        <button type="button" onClick={findAddress} disabled={!point || !geocodingAvailable || searching} className="text-xs font-semibold text-[#2868c8] disabled:cursor-not-allowed disabled:opacity-50">
                            {searching ? 'Mencari alamat...' : 'Cari alamat dari koordinat'}
                        </button>
                        {!geocodingAvailable && <p className="mt-1 text-[11px] leading-4 text-[#856d35]">Pencarian alamat belum dikonfigurasi; alamat dapat diisi manual.</p>}
                        {geocodeError && <p role="alert" className="mt-1 text-xs text-red-700">{geocodeError}</p>}
                        {suggestion && <div role="status" className="mt-2 rounded-lg bg-[#f7faf6] p-3 text-xs leading-5 text-[#52665a]">
                            <p>Perkiraan alamat: {suggestion}</p>
                            <button type="button" onClick={() => { form.setData('address', suggestion); setSuggestion(null); }} className="mt-1 font-semibold text-[#2868c8]">Gunakan alamat ini</button>
                        </div>}
                    </div>
                </form>
            </div>
            <div className="flex gap-3 border-t border-[#e8ece9] bg-white px-5 py-4">
                <button type="button" disabled={form.processing} onClick={onClose} className="rounded-lg border border-[#d6ddd8] px-4 py-2.5 text-xs font-semibold text-[#52615a] hover:bg-[#f7f9f8] disabled:opacity-50">Batal</button>
                <button type="submit" form="work-location-form" disabled={form.processing} className="rounded-lg bg-[#2868d8] px-4 py-2.5 text-xs font-semibold text-white hover:bg-[#1e57bb] disabled:opacity-60">{form.processing ? 'Menyimpan...' : 'Simpan Lokasi'}</button>
            </div>
        </div>
        <div className="border-t border-[#e8ece9] xl:border-t-0 xl:border-l">
            {mapsPublicKey
                ? <LocationMap
                    mapsPublicKey={mapsPublicKey}
                    latitude={form.data.latitude}
                    longitude={form.data.longitude}
                    radius={form.data.geofence_radius_meters}
                    onPick={(latitude, longitude) => form.setData((data) => ({ ...data, latitude: latitude.toFixed(7), longitude: longitude.toFixed(7) }))}
                />
                : <div className="flex min-h-[440px] items-center justify-center bg-[#f5f7f6] px-6 text-center xl:min-h-[680px]">
                    <p role="alert" className="max-w-sm rounded-xl border border-[#eadfbb] bg-[#fffbef] px-4 py-4 text-xs leading-5 text-[#856d35]">Kunci peta belum dikonfigurasi. Isi OVERPASS_MAPS_PUBLIC_KEY atau masukkan koordinat secara manual.</p>
                </div>}
        </div>
    </section>;
}
