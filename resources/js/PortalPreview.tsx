import { MagnifyingGlassIcon } from '@phosphor-icons/react/MagnifyingGlass';
import type { ComponentType, ReactNode } from 'react';
import { panelClass } from './PortalLayout';

export function PageHeading({ eyebrow, title, description }: { eyebrow: string; title: string; description: string }) {
    return <div><p className="mb-2 text-xs font-bold tracking-[0.12em] text-[#6b9b7c] uppercase">{eyebrow}</p><h1 className="font-heading text-2xl font-bold tracking-[-0.045em] text-[#142b20] sm:text-[30px]">{title}</h1><p className="mt-2 text-sm leading-6 text-[#829189]">{description}</p></div>;
}

export function PreviewStats({ items }: { items: { label: string; value: string | number; detail: string; icon: ComponentType<{ size?: number; className?: string }> }[] }) {
    return <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{items.map(({ label, value, detail, icon: Icon }) => <section key={label} className="rounded-2xl border border-[#e5ebe5] bg-gradient-to-br from-[#f6fcf9] to-white p-4 shadow-[0_2px_8px_rgba(27,52,40,0.025)]"><div className="flex items-start gap-3.5"><span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#e6f4ee] text-[#08734b]"><Icon size={22} /></span><div><h2 className="text-xs font-semibold text-[#52645a]">{label}</h2><p className="mt-1.5 font-heading text-[27px] leading-none font-bold tracking-[-0.05em] text-[#172d21]">{value}</p><p className="mt-2 text-[11px] leading-4 text-[#8a9990]">{detail}</p></div></div></section>)}</div>;
}

export function SearchField({ value, onChange, label }: { value: string; onChange: (value: string) => void; label: string }) {
    return <label className="relative block w-full sm:max-w-xs"><span className="sr-only">{label}</span><MagnifyingGlassIcon size={17} className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-[#97a79c]" /><input value={value} onChange={(event) => onChange(event.target.value)} placeholder={label} className="h-10 w-full rounded-xl border border-[#e4eae4] bg-white pr-4 pl-10 text-xs text-[#34473b] outline-none placeholder:text-[#a3b0a7] focus:border-[#6b9b7c] focus:ring-4 focus:ring-[#edf5ec]" /></label>;
}

export function StatusBadge({ children, tone = 'green' }: { children: ReactNode; tone?: 'green' | 'amber' | 'red' | 'neutral' }) {
    const colors = { green: 'bg-[#eaf6ed] text-[#3d8056]', amber: 'bg-[#fff4dc] text-[#a2782b]', red: 'bg-[#fceceb] text-[#ba655e]', neutral: 'bg-[#f0f3f0] text-[#75867a]' };
    return <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[10px] font-semibold ${colors[tone]}`}>{children}</span>;
}

export function EmptyResults() {
    return <p className="px-5 py-10 text-center text-sm text-[#8a9990]">Tidak ada data contoh yang cocok dengan pencarian.</p>;
}

export function PreviewTable({ title, total, search, onSearch, searchLabel, columns, rows }: {
    title: string;
    total: number;
    search: string;
    onSearch: (value: string) => void;
    searchLabel: string;
    columns: string[];
    rows: { id: string; cells: ReactNode[] }[];
}) {
    return <section className={`${panelClass} mt-4 !p-0`}>
        <div className="flex flex-wrap items-center justify-between gap-4 border-b border-[#edf1ed] p-5"><div><h2 className="font-heading text-base font-bold tracking-[-0.03em]">{title}</h2><p className="mt-1 text-xs text-[#9aa79e]">{rows.length} dari {total} data contoh</p></div><SearchField value={search} onChange={onSearch} label={searchLabel} /></div>
        <div className="overflow-x-auto"><table className="w-full min-w-[700px] text-left text-xs"><thead className="bg-[#f8faf8] text-[10px] font-semibold tracking-wider text-[#91a095] uppercase"><tr>{columns.map((column) => <th key={column} scope="col" className="px-5 py-3">{column}</th>)}</tr></thead><tbody className="divide-y divide-[#f0f3ef]">{rows.map((row) => <tr key={row.id} className="text-[#74847a] hover:bg-[#fafcf9]">{row.cells.map((cell, index) => <td key={columns[index]} className="px-5 py-4">{cell}</td>)}</tr>)}</tbody></table></div>
        {rows.length === 0 && <EmptyResults />}
    </section>;
}
