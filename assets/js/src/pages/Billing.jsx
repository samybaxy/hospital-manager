import React, { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import Card from '../components/Card';
import Button from '../components/Button';
import { api } from '../services/apiService';
import { money, BillStatus, QueueBill, dateTime, timeOnly, inputClass } from '../components/billing/billingUtils';
import VerifyReceipt from '../components/billing/VerifyReceipt';

const TABS = [
  { value: 'outstanding', label: 'Waiting to pay' },
  { value: 'payments', label: 'Payments' },
  { value: 'all', label: 'All bills' },
  { value: 'verify', label: 'Check a receipt' },
];

const today = () => new Date().toLocaleDateString('en-CA');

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
    const request = tab === 'payments'
      ? api.get('/billing/payments', { date })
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
      ) : tab === 'payments' ? (
        <Card title="Payments received">
          <div className="flex flex-wrap items-end gap-3 pb-3">
            <label className="text-sm">
              <span className="block text-gray-600 mb-1">Day</span>
              <input type="date" value={date} max={today()} onChange={(e) => setDate(e.target.value || today())} className={inputClass} />
            </label>
            {ready && (
              <p className="ml-auto text-sm text-gray-600">
                {data.count} receipt{data.count === 1 ? '' : 's'} · <span className="font-bold text-emerald-700">{money(data.total)}</span>
              </p>
            )}
          </div>
          {!ready ? (
            <p className="py-6 text-center text-gray-500">Loading…</p>
          ) : data.payments.length === 0 ? (
            <p className="py-6 text-center text-gray-500">No payments on this day.</p>
          ) : (
            <ul className="divide-y divide-gray-100">
              {data.payments.map((p) => (
                <li key={p.id}>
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
              ))}
            </ul>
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
            <ul className="divide-y divide-gray-100">
              {data.bills.map((b) => (
                <li key={b.id}>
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
              ))}
            </ul>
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
