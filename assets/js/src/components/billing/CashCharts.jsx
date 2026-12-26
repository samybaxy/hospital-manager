import React, { useState } from 'react';
import { money } from './billingUtils';

// Categorical slots in fixed order, one per payment method (validated reference palette).
// Colour follows the method, never its rank, so Cash is always blue.
const METHOD_COLORS = { cash: '#257de0', pos: '#f47230', transfer: '#00b894', hmo: '#f2a600' };
const SERIES = '#257de0';

const shortMoney = (n) => {
  if (n >= 1e6) return `₦${(n / 1e6).toFixed(n >= 1e7 ? 0 : 1)}m`;
  if (n >= 1e3) return `₦${(n / 1e3).toFixed(n >= 1e4 ? 0 : 1)}k`;
  return `₦${Math.round(n)}`;
};
const dayName = (d) => new Date(`${d}T12:00:00`).toLocaleDateString(undefined, { weekday: 'short' });
const longDay = (d) => new Date(`${d}T12:00:00`).toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'short' });

/** Money collected per day: one bar per day, today last. Hover a day for its figures. */
export const DailyBars = ({ daily }) => {
  const [hover, setHover] = useState(null);
  const max = Math.max(...daily.map((d) => d.amount), 0);
  const last = daily.length - 1;
  return (
    <div>
      <div className="relative h-44 border-b border-gray-200">
        {/* Recessive guide: the top of the scale */}
        {max > 0 && (
          <div className="absolute inset-x-0 top-0 border-t border-dashed border-gray-200">
            <span className="absolute -top-2 left-0 bg-white pr-1 text-[10px] text-gray-400">{shortMoney(max)}</span>
          </div>
        )}
        <div className="absolute inset-0 flex items-end gap-1.5 pt-3 sm:gap-3">
          {daily.map((d, i) => {
            const pct = max > 0 ? (d.amount / max) * 100 : 0;
            return (
              <div
                key={d.date}
                className="relative flex h-full flex-1 cursor-default items-end justify-center"
                onMouseEnter={() => setHover(i)}
                onMouseLeave={() => setHover(null)}
                onFocus={() => setHover(i)}
                onBlur={() => setHover(null)}
                tabIndex={0}
                aria-label={`${longDay(d.date)}: ${money(d.amount)}, ${d.receipts} receipts`}
              >
                {i === last && d.amount > 0 && hover === null && (
                  <span className="absolute text-[11px] font-semibold text-gray-700" style={{ bottom: `calc(${pct}% + 4px)` }}>{shortMoney(d.amount)}</span>
                )}
                <div
                  className="w-full max-w-10 rounded-t transition-opacity"
                  style={{ height: d.amount > 0 ? `max(${pct}%, 3px)` : 0, background: SERIES, opacity: hover === null || hover === i ? 1 : 0.45 }}
                />
                {hover === i && (
                  <div className="pointer-events-none absolute bottom-full z-10 mb-1 whitespace-nowrap rounded-md bg-gray-900 px-2 py-1 text-xs text-white shadow-lg">
                    <span className="block font-medium">{longDay(d.date)}</span>
                    <span className="block">{money(d.amount)} · {d.receipts} receipt{d.receipts === 1 ? '' : 's'}</span>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      </div>
      <div className="flex gap-1.5 pt-1 sm:gap-3">
        {daily.map((d, i) => (
          <span key={d.date} className={`flex-1 text-center text-[11px] ${i === last ? 'font-semibold text-gray-800' : 'text-gray-500'}`}>
            {i === last ? 'Today' : dayName(d.date)}
          </span>
        ))}
      </div>
      <table className="sr-only">
        <caption>Money collected per day</caption>
        <thead><tr><th>Day</th><th>Collected</th><th>Receipts</th></tr></thead>
        <tbody>{daily.map((d) => <tr key={d.date}><td>{longDay(d.date)}</td><td>{money(d.amount)}</td><td>{d.receipts}</td></tr>)}</tbody>
      </table>
    </div>
  );
};

/** How patients paid: a donut by method with a legend carrying each amount and share. */
export const MethodDonut = ({ byMethod }) => {
  const [hover, setHover] = useState(null);
  const entries = Object.entries(byMethod);
  const total = entries.reduce((sum, [, m]) => sum + m.amount, 0);
  const r = 42;
  const c = 2 * Math.PI * r;
  const shown = entries.filter(([, m]) => m.amount > 0);
  const gap = shown.length > 1 ? 1.5 : 0; // surface gap between segments
  let offset = 0;
  const focus = hover ? byMethod[hover] : null;

  return (
    <div className="flex flex-col items-center gap-4 sm:flex-row lg:flex-col xl:flex-row">
      <div className="relative h-36 w-36 shrink-0">
        <svg viewBox="0 0 100 100" className="h-full w-full -rotate-90" role="img" aria-label="Payments by method">
          <circle cx="50" cy="50" r={r} fill="none" stroke="#f3f4f6" strokeWidth="12" />
          {total > 0 && shown.map(([key, m]) => {
            const len = (m.amount / total) * c;
            const seg = (
              <circle
                key={key}
                cx="50" cy="50" r={r} fill="none"
                stroke={METHOD_COLORS[key]}
                strokeWidth={hover === key ? 14 : 12}
                strokeDasharray={`${Math.max(len - gap, 0.5)} ${c}`}
                strokeDashoffset={-offset}
                opacity={hover === null || hover === key ? 1 : 0.4}
                onMouseEnter={() => setHover(key)}
                onMouseLeave={() => setHover(null)}
                className="cursor-default transition-all"
              />
            );
            offset += len;
            return seg;
          })}
        </svg>
        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
          <span className="text-[11px] text-gray-500">{focus ? focus.label : 'Total'}</span>
          <span className="text-base font-bold text-gray-900">{shortMoney(focus ? focus.amount : total)}</span>
          {focus && total > 0 && <span className="text-[11px] text-gray-500">{Math.round((focus.amount / total) * 100)}%</span>}
        </div>
      </div>
      <ul className="w-full space-y-1.5 text-sm">
        {entries.map(([key, m]) => (
          <li
            key={key}
            className={`flex items-center gap-2 rounded px-1 ${hover === key ? 'bg-gray-50' : ''}`}
            onMouseEnter={() => setHover(key)}
            onMouseLeave={() => setHover(null)}
          >
            <span className="h-2.5 w-2.5 shrink-0 rounded-sm" style={{ background: METHOD_COLORS[key] }} aria-hidden="true" />
            <span className="flex-1 text-gray-700">{m.label}</span>
            <span className="font-medium text-gray-900">{money(m.amount)}</span>
            <span className="w-9 text-right text-xs text-gray-500">{total > 0 ? `${Math.round((m.amount / total) * 100)}%` : '–'}</span>
          </li>
        ))}
      </ul>
    </div>
  );
};

/** What was billed, by service: horizontal bars, largest first, values at the end. */
export const ServiceBars = ({ byService }) => {
  const rows = Object.values(byService).sort((a, b) => b.amount - a.amount);
  const max = Math.max(...rows.map((s) => s.amount), 0);
  return (
    <ul className="space-y-3">
      {rows.map((s) => (
        <li key={s.label} title={`${s.label}: ${money(s.amount)} from ${s.count} charge${s.count === 1 ? '' : 's'}`}>
          <div className="flex items-baseline justify-between text-sm">
            <span className="text-gray-700">{s.label} <span className="text-xs text-gray-400">· {s.count}</span></span>
            <span className="font-semibold text-gray-900">{money(s.amount)}</span>
          </div>
          <div className="mt-1 h-2.5 rounded-full bg-gray-100">
            <div className="h-full rounded-full" style={{ width: max > 0 && s.amount > 0 ? `max(${(s.amount / max) * 100}%, 4px)` : 0, background: SERIES }} />
          </div>
        </li>
      ))}
    </ul>
  );
};
