import React, { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import Card from '../components/Card';
import Button from '../components/Button';
import { api } from '../services/apiService';
import { money, BillStatus, QueueBill, dateTime, timeOnly, inputClass } from '../components/billing/billingUtils';
import VerifyReceipt from '../components/billing/VerifyReceipt';

const TABS = [
  { value: 'outstanding', label: 'Waiting to pay' },
  { value: 'takings', label: 'Takings' },
  { value: 'payments', label: 'Receipts' },
  { value: 'settled', label: 'Bills settled' },
  { value: 'all', label: 'All bills' },
  { value: 'verify', label: 'Check a receipt' },
];

const today = () => new Date().toLocaleDateString('en-CA');

/** One receipt: who paid, how, the slip number and proof count. */
const PaymentRow = ({ p }) => (
  <li>
    <Link to={`/billing/receipts/${p.id}`} className="flex items-center gap-3 py-3 hover:bg-gray-50 rounded px-1">
      <span className="min-w-0 flex-1">
        <span className={`block font-medium ${p.status === 'void' ? 'line-through text-gray-400' : 'text-gray-900'}`}>
          {p.patient_name} <span className="text-xs font-normal text-gray-500">#{p.patient_id}</span>
          {p.status === 'void' && <span className="ml-2 rounded bg-gray-100 px-1.5 text-xs text-gray-600">Voided</span>}
        </span>
        <span className="block text-xs text-gray-500">
          {p.receipt_number} · {p.bill_number} · {p.method_label}{p.reference ? ` (${p.reference})` : ''} · {timeOnly(p.received_at)}
          {p.received_by_name ? ` · by ${p.received_by_name}` : ''}
          {p.proof_count > 0 && ` · 📎 ${p.proof_count}`}
        </span>
        {p.method !== 'hmo' && !p.reference && (p.method === 'cash' || !p.proof_count) && p.status === 'valid' && (
          <span className="block text-xs font-medium text-amber-700">{p.method === 'cash' ? 'No hospital receipt number' : 'No receipt number or proof'}</span>
        )}
      </span>
      <span className={`shrink-0 font-bold ${p.status === 'void' ? 'line-through text-gray-400' : 'text-gray-900'}`}>{money(p.amount)}</span>
    </Link>
  </li>
);

/** One bill: patient, status, charges, total and anything still due. */
const BillRow = ({ b }) => (
  <li>
    <Link to={`/billing/bills/${b.id}`} className="flex items-center gap-3 py-3 hover:bg-gray-50 rounded px-1">
      <span className="min-w-0 flex-1">
        <span className="flex flex-wrap items-center gap-2 font-medium text-gray-900">
          {b.patient_name} <span className="text-xs font-normal text-gray-500">#{b.patient_id}</span>
          <BillStatus status={b.status} />
        </span>
        <span className="block text-xs text-gray-500 truncate">{b.items_summary || 'No charges'}</span>
        <span className="block text-xs text-gray-400">{b.bill_number} · {dateTime(b.created_at)}</span>
      </span>
      <span className="shrink-0 text-right">
        <span className="block font-bold text-gray-900">{money(b.total)}</span>
        {b.balance > 0 && <span className="block text-xs text-red-700">{money(b.balance)} due</span>}
      </span>
    </Link>
  </li>
);

const Loading = () => <p className="py-6 text-center text-gray-500">Loading…</p>;
const Empty = ({ children }) => <p className="py-6 text-center text-gray-500">{children}</p>;

/**
 * Billing: bills waiting to be paid, the day's payments (receipts), and every bill
 * with search. Cashiers and administrators.
 */
const Billing = () => {
  const [params, setParams] = useSearchParams();
  const tab = TABS.some((t) => t.value === params.get('tab')) ? params.get('tab') : 'outstanding';
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [date, setDate] = useState(today());
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    const id = setTimeout(() => { setQuery(search.trim()); setPage(1); }, 300);
    return () => clearTimeout(id);
  }, [search]);

  const load = useCallback(() => {
    if (tab === 'verify') return;
    setError(null);
    const request = tab === 'payments' || tab === 'takings'
      ? api.get('/billing/payments', { date })
      : tab === 'settled'
        ? api.get('/billing/bills', { settled_on: date, page, per_page: 50 })
        : api.get('/billing/bills', { status: tab, search: query, page, per_page: 25 });
    request.then(({ data: body }) => setData({ tab, ...body }))
      .catch(() => setError('Could not load billing. Please refresh.'));
  }, [tab, query, page, date]);

  useEffect(() => {
    setData(null);
    load();
    const id = setInterval(() => document.visibilityState === 'visible' && load(), 30000);
    window.addEventListener('hm:new-notifications', load);
    return () => {
      clearInterval(id);
      window.removeEventListener('hm:new-notifications', load);
    };
  }, [load]);

  const ready = data && data.tab === tab;
  const isToday = date === today();
  const dayLabel = isToday ? 'today' : `on ${new Date(`${date}T12:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })}`;

  const dayPicker = (summary) => (
    <div className="flex flex-wrap items-end gap-3 pb-3">
      <label className="text-sm">
        <span className="block text-gray-600 mb-1">Day</span>
        <input type="date" value={date} max={today()} onChange={(e) => { setDate(e.target.value || today()); setPage(1); }} className={inputClass} />
      </label>
      {ready && <p className="ml-auto text-sm text-gray-600">{summary}</p>}
    </div>
  );

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-gray-900">Billing</h1>
          <p className="text-sm text-gray-500">Take payments, print receipts and look up bills.</p>
        </div>
        <Link to="/billing/new"><Button>New Bill</Button></Link>
      </div>

      <div className="flex flex-wrap gap-2" role="tablist">
        {TABS.map((t) => (
          <button
            key={t.value}
            type="button"
            role="tab"
            aria-selected={tab === t.value}
            onClick={() => { setParams(t.value === 'outstanding' ? {} : { tab: t.value }); setPage(1); }}
            className={`min-h-11 sm:min-h-9 rounded-full px-4 text-sm font-medium ${tab === t.value ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 shadow-sm hover:bg-gray-100'}`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      {tab === 'verify' ? (
        <VerifyReceipt />
      ) : tab === 'takings' ? (
        <Card title={`Total collected ${dayLabel}`}>
          {dayPicker(ready && <>{data.count} receipt{data.count === 1 ? '' : 's'}</>)}
          {!ready ? <Loading /> : (
            <div className="space-y-6">
              <dl className="divide-y divide-gray-100 rounded border border-gray-200">
                {Object.entries(data.by_method).map(([key, m]) => (
                  <div key={key} className="flex items-center justify-between px-3 py-2 text-sm">
                    <dt className="text-gray-600">{m.label} <span className="text-gray-400">· {m.count} receipt{m.count === 1 ? '' : 's'}</span></dt>
                    <dd className="font-semibold text-gray-900">{money(m.amount)}</dd>
                  </div>
                ))}
                <div className="flex items-center justify-between bg-emerald-50 px-3 py-3">
                  <dt className="font-semibold text-gray-900">Total collected</dt>
                  <dd className="text-xl font-bold text-emerald-700">{money(data.total)}</dd>
                </div>
              </dl>
              {Object.entries(data.by_method).filter(([, m]) => m.count > 0).map(([key, m]) => (
                <div key={key}>
                  <h3 className="flex items-center justify-between border-b border-gray-200 pb-1 text-sm font-semibold text-gray-700">
                    <span>{m.label}</span><span>{money(m.amount)}</span>
                  </h3>
                  <ul className="divide-y divide-gray-100">
                    {data.payments.filter((p) => p.method === key && p.status === 'valid').map((p) => <PaymentRow key={p.id} p={p} />)}
                  </ul>
                </div>
              ))}
              {data.count === 0 && <Empty>Nothing collected {dayLabel}.</Empty>}
            </div>
          )}
        </Card>
      ) : tab === 'payments' ? (
        <Card title={`Receipts issued ${dayLabel}`}>
          {dayPicker(ready && <>{data.count} receipt{data.count === 1 ? '' : 's'} · <span className="font-bold text-emerald-700">{money(data.total)}</span></>)}
          {!ready ? <Loading /> : data.payments.length === 0 ? <Empty>No receipts issued {dayLabel}.</Empty> : (
            <ul className="divide-y divide-gray-100">{data.payments.map((p) => <PaymentRow key={p.id} p={p} />)}</ul>
          )}
        </Card>
      ) : tab === 'settled' ? (
        <Card title={`Bills settled ${dayLabel}`}>
          {dayPicker(ready && <>{data.total} bill{data.total === 1 ? '' : 's'} paid in full · <span className="font-bold text-emerald-700">{money(data.bills.reduce((sum, b) => sum + Number(b.total), 0))}</span></>)}
          {!ready ? <Loading /> : data.bills.length === 0 ? <Empty>No bills settled {dayLabel}.</Empty> : (
            <ul className="divide-y divide-gray-100">{data.bills.map((b) => <BillRow key={b.id} b={b} />)}</ul>
          )}
          {ready && data.pages > 1 && (
            <div className="flex items-center justify-between pt-3 text-sm">
              <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((n) => n - 1)}>Previous</Button>
              <span className="text-gray-500">Page {data.page} of {data.pages}</span>
              <Button variant="outline" size="sm" disabled={page >= data.pages} onClick={() => setPage((n) => n + 1)}>Next</Button>
            </div>
          )}
        </Card>
      ) : (
        <Card title={tab === 'outstanding' ? 'Waiting to pay' : 'All bills'}>
          <div className="pb-3">
            <input
              type="search"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search by patient name, phone, patient number or bill number"
              className={inputClass}
              aria-label="Search bills"
            />
          </div>
          {!ready ? (
            <p className="py-6 text-center text-gray-500">Loading…</p>
          ) : data.bills.length === 0 ? (
            <p className="py-6 text-center text-gray-500">{query ? 'No bills match your search.' : tab === 'outstanding' ? 'Nobody is waiting to pay.' : 'No bills yet.'}</p>
          ) : tab === 'outstanding' ? (
            <ul className="divide-y divide-gray-100">{data.bills.map((b) => <QueueBill key={b.id} b={b} />)}</ul>
          ) : (
            <ul className="divide-y divide-gray-100">{data.bills.map((b) => <BillRow key={b.id} b={b} />)}</ul>
          )}
          {ready && data.pages > 1 && (
            <div className="flex items-center justify-between pt-3 text-sm">
              <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Previous</Button>
              <span className="text-gray-500">Page {data.page} of {data.pages}</span>
              <Button variant="outline" size="sm" disabled={page >= data.pages} onClick={() => setPage((p) => p + 1)}>Next</Button>
            </div>
          )}
        </Card>
      )}
    </div>
  );
};

export default Billing;
