import { cn } from '@/lib/utils';
import type { BlockDataMap } from '@/types/website';
import { Download } from 'lucide-react';
import { useState, type PointerEvent } from 'react';
import { BlockShell } from '../block-shell';
import { FOCUS_RING } from '../links';
import { BlockIntro } from './intro';
import type { BlockProps } from './types';

type Chart = BlockDataMap['record_chart'];

/** Round numbers from at or below the lowest value to at or above the highest, always with zero. */
function ticksFor(values: number[], whole: boolean): number[] {
    const low = Math.min(0, ...values);
    const high = Math.max(0, ...values);
    const rough = (high - low || 1) / 4;
    const power = 10 ** Math.floor(Math.log10(rough));
    const nice = ([1, 2, 5, 10].find((step) => step * power >= rough) ?? 10) * power;
    const step = whole ? Math.max(1, Math.ceil(nice)) : nice;
    const first = Math.floor(low / step);
    const last = Math.max(first + 1, Math.ceil(high / step));

    return Array.from({ length: last - first + 1 }, (_, index) => Number(((first + index) * step).toPrecision(12)));
}

function tickText(value: number, currency: string | null, compact: boolean): string {
    return new Intl.NumberFormat('en', {
        ...(currency && { style: 'currency', currency, minimumFractionDigits: 0 }),
        ...(compact && { notation: 'compact' }),
        maximumFractionDigits: 2,
    }).format(value);
}

/** A file with the numbers on the screen, so the two can never differ. */
function csvOf({ rows, total, group_label, measure_label, currency }: Chart): string {
    const cell = (value: string | number | null) => {
        // A spreadsheet would run a name that starts like a formula.
        const text = typeof value === 'string' && /^[=+\-@\t\r]/.test(value) ? `'${value}` : String(value ?? '');

        return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
    };

    return [
        [group_label, currency ? `${measure_label} (${currency})` : measure_label],
        ...rows.map((row) => [row.label, row.value]),
        [total.label, total.value],
    ]
        .map((row) => row.map(cell).join(',') + '\r\n')
        .join('');
}

function DownloadButton({ chart, name }: { chart: Chart; name: string }) {
    const save = () => {
        const url = URL.createObjectURL(new Blob(['\uFEFF', csvOf(chart)], { type: 'text/csv;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `${name}.csv`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    };

    return (
        <button
            type="button"
            onClick={save}
            className={cn('text-site-primary inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold hover:underline', FOCUS_RING)}
        >
            <Download className="size-4" aria-hidden="true" />
            Download as CSV
        </button>
    );
}

/**
 * The numbers as a table, which is also the chart of statuses and choices:
 * each row then has a bar next to its number.
 */
function NumbersTable({ chart, bars, className }: { chart: Chart; bars: boolean; className?: string }) {
    const { rows, total, group_label, measure_label } = chart;
    const values = rows.map((row) => row.value ?? 0);
    const low = Math.min(0, ...values);
    const span = Math.max(0, ...values) - low || 1;
    const cell = 'py-2.5 align-middle';

    return (
        <table className={cn('w-full border-collapse text-left', className)}>
            <thead>
                <tr className="border-site-border text-site-text-muted border-b text-sm">
                    <th scope="col" className={cn(cell, 'pr-4 font-semibold')}>
                        {group_label}
                    </th>
                    <th scope="col" className={cn(cell, 'font-semibold', !bars && 'text-right')}>
                        {measure_label}
                    </th>
                </tr>
            </thead>
            <tbody>
                {rows.map((row, index) => (
                    <tr key={index} className={cn(!bars && 'border-site-border border-b')}>
                        <th scope="row" className={cn(cell, 'pr-4 font-medium break-words', bars && 'w-2/5 sm:w-1/4')}>
                            {row.label}
                        </th>
                        {bars ? (
                            <td className={cell}>
                                <div className="flex items-center gap-2">
                                    <div aria-hidden="true" className="relative h-5 min-w-0 flex-1">
                                        {row.value !== null && row.value !== 0 && (
                                            <div
                                                className={cn('bg-site-primary absolute inset-y-0', row.value < 0 ? 'rounded-l' : 'rounded-r')}
                                                style={{
                                                    left: `${((Math.min(0, row.value) - low) / span) * 100}%`,
                                                    width: `max(2px, ${(Math.abs(row.value) / span) * 100}%)`,
                                                }}
                                            />
                                        )}
                                    </div>
                                    <span className="min-w-12 shrink-0 text-right tabular-nums">{row.text}</span>
                                </div>
                            </td>
                        ) : (
                            <td className={cn(cell, 'text-right tabular-nums')}>{row.text}</td>
                        )}
                    </tr>
                ))}
            </tbody>
            <tfoot>
                <tr className={cn('font-semibold', bars && 'border-site-border border-t')}>
                    <th scope="row" className={cn(cell, 'pr-4')}>
                        {total.label}
                    </th>
                    <td className={cn(cell, 'text-right tabular-nums')}>{total.text}</td>
                </tr>
            </tfoot>
        </table>
    );
}

/** Columns or a line over time. The table below it has the same numbers. */
function TimePlot({ chart }: { chart: Chart }) {
    const { rows, variant, currency, measure_label, group_label } = chart;
    const [active, setActive] = useState<number | null>(null);
    const values = rows.flatMap((row) => (row.value === null ? [] : [row.value]));
    const ticks = ticksFor(
        values,
        values.every((value) => Number.isInteger(value)),
    );
    const low = ticks[0];
    const high = ticks[ticks.length - 1];
    const compact = Math.max(Math.abs(low), Math.abs(high)) >= 10000;
    const top = (value: number) => ((high - value) / (high - low)) * 100;
    const middle = (index: number) => ((index + 0.5) / rows.length) * 100;
    const last = rows.findLastIndex((row) => row.value !== null);
    const every = Math.ceil(rows.length / 6);
    const shown = active === null ? null : rows[active];

    const point = (event: PointerEvent<HTMLDivElement>) => {
        const box = event.currentTarget.getBoundingClientRect();
        setActive(Math.max(0, Math.min(rows.length - 1, Math.floor(((event.clientX - box.left) / box.width) * rows.length))));
    };

    // The line stops where there is nothing to measure, rather than running through it.
    const path = rows
        .map((row, index) =>
            row.value === null ? '' : `${index > 0 && rows[index - 1].value !== null ? 'L' : 'M'}${middle(index)} ${top(row.value)}`,
        )
        .join(' ');
    const alone = (index: number) => rows[index - 1]?.value == null && rows[index + 1]?.value == null;

    return (
        <div role="img" aria-label={`${measure_label}, ${group_label.toLowerCase()}. The numbers are in the table below.`} className="flex gap-3">
            <div className="text-site-text-muted relative h-56 shrink-0 text-right text-xs tabular-nums">
                {/* Takes the width of the widest label. */}
                {ticks.map((tick) => (
                    <div key={tick} className="invisible h-0 overflow-hidden">
                        {tickText(tick, currency, compact)}
                    </div>
                ))}
                {ticks.map((tick) => (
                    <div key={tick} className="absolute right-0 -translate-y-1/2 whitespace-nowrap" style={{ top: `${top(tick)}%` }}>
                        {tickText(tick, currency, compact)}
                    </div>
                ))}
            </div>
            <div className="min-w-0 flex-1">
                <div className="relative h-56 touch-pan-y" onPointerMove={point} onPointerDown={point} onPointerLeave={() => setActive(null)}>
                    {ticks.map((tick) => (
                        <div
                            key={tick}
                            className={cn('absolute inset-x-0 border-t', tick === 0 ? 'border-site-text-muted/50' : 'border-site-border')}
                            style={{ top: `${top(tick)}%` }}
                        />
                    ))}

                    {variant === 'line' ? (
                        <>
                            {active !== null && (
                                <div className="border-site-text-muted/60 absolute inset-y-0 border-l" style={{ left: `${middle(active)}%` }} />
                            )}
                            <svg
                                viewBox="0 0 100 100"
                                preserveAspectRatio="none"
                                className="text-site-primary absolute inset-0 size-full overflow-visible"
                            >
                                <path
                                    d={path}
                                    fill="none"
                                    stroke="currentColor"
                                    strokeWidth="2"
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    vectorEffect="non-scaling-stroke"
                                />
                            </svg>
                            {rows.map(
                                (row, index) =>
                                    row.value !== null &&
                                    (index === last || index === active || alone(index)) && (
                                        <span
                                            key={index}
                                            className="bg-site-primary ring-site-background absolute size-2 -translate-1/2 rounded-full ring-2"
                                            style={{ left: `${middle(index)}%`, top: `${top(row.value)}%` }}
                                        />
                                    ),
                            )}
                        </>
                    ) : (
                        rows.map(
                            (row, index) =>
                                row.value !== null &&
                                row.value !== 0 && (
                                    <div
                                        key={index}
                                        className="absolute flex justify-center px-px"
                                        style={{
                                            left: `${(index / rows.length) * 100}%`,
                                            width: `${100 / rows.length}%`,
                                            top: `${top(Math.max(0, row.value))}%`,
                                            height: `${top(Math.min(0, row.value)) - top(Math.max(0, row.value))}%`,
                                        }}
                                    >
                                        <div
                                            className={cn(
                                                'bg-site-primary h-full w-full max-w-6 transition-opacity',
                                                row.value < 0 ? 'rounded-b' : 'rounded-t',
                                                active !== null && active !== index && 'opacity-50',
                                            )}
                                        />
                                    </div>
                                ),
                        )
                    )}

                    {shown && active !== null && (
                        <div
                            className={cn(
                                'border-site-border bg-site-background text-site-text shadow-site pointer-events-none absolute -top-2 z-10 rounded-md border px-3 py-2 text-sm whitespace-nowrap',
                                middle(active) > 50 ? '-translate-x-full' : '',
                            )}
                            style={{ left: `calc(${middle(active)}% ${middle(active) > 50 ? '- 0.75rem' : '+ 0.75rem'})` }}
                        >
                            <span className="block font-semibold">{shown.text}</span>
                            <span className="text-site-text-muted block text-xs">{shown.label}</span>
                        </div>
                    )}
                </div>
                <div className="text-site-text-muted relative mt-2 h-5 text-xs">
                    {rows.map((row, index) => {
                        // Counted from the newest, with half as many on a phone.
                        const place = rows.length - 1 - index;
                        if (place % every !== 0) return null;

                        return (
                            <span
                                key={index}
                                className={cn(
                                    'absolute whitespace-nowrap',
                                    middle(index) > 92 ? '-translate-x-full' : middle(index) < 8 ? '' : '-translate-x-1/2',
                                    (place / every) % 2 === 1 && rows.length > 3 && 'hidden sm:inline',
                                )}
                                style={{
                                    left: `${middle(index) > 92 ? 100 : middle(index) < 8 ? 0 : middle(index)}%`,
                                }}
                            >
                                {row.short}
                            </span>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

/** Records counted or added up for each status, choice or stretch of time. */
export default function RecordChartBlock({ block, nested }: BlockProps<'record_chart'>) {
    const chart = block.data;
    const { variant, heading, intro, dates, empty, empty_text, download } = chart;
    const plotted = dates && variant !== 'table';

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} />

            {empty ? (
                <p className="text-site-text-muted border-site-border rounded-site border border-dashed px-6 py-12 text-center">{empty_text}</p>
            ) : (
                <div className="space-y-4 text-left">
                    {plotted ? (
                        <>
                            <p className="text-site-text-muted text-sm">
                                {chart.measure_label} · {chart.total.label}: <span className="text-site-text font-semibold">{chart.total.text}</span>
                            </p>
                            <TimePlot chart={chart} />
                            <details>
                                <summary className={cn('text-site-primary w-fit cursor-pointer rounded-sm text-sm font-semibold', FOCUS_RING)}>
                                    Show the numbers
                                </summary>
                                <NumbersTable chart={chart} bars={false} className="mt-2" />
                            </details>
                        </>
                    ) : (
                        <NumbersTable chart={chart} bars={variant !== 'table'} />
                    )}
                    {download && <DownloadButton chart={chart} name={download} />}
                </div>
            )}
        </BlockShell>
    );
}
