import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import Card from './Card';
import Button from './Button';
import { api } from '../services/apiService';
import { money, QueueBill, timeOnly } from './billing/billingUtils';

const Stat = ({ value, label, hint, to, tone = 'text-gray-900' }) => {
  const body = (
    <>
      <span className={`block text-xl sm:text-2xl font-bold truncate ${tone}`}>{value}</span>
      <span className="block text-xs sm:text-sm text-gray-500 truncate">{label}</span>
      {hint && <span className="block text-xs text-gray-400 truncate">{hint}</span>}
    </>
  );
  const className = 'block bg-white p-3 rounded shadow-sm text-center min-w-0';
  return to ? <Link to={to} className={`${className} hover:ring-2 hover:ring-primary-300`}>{body}</Link> : <div className={className}>{body}</div>;
};

/**
 * The cash desk: who is waiting to pay (consultations, lab tests, registration and
 * desk charges), today's takings by payment method, and the receipts issued today.
 * Refreshes every 30 seconds and when a notification arrives.
 */
const CashierDashboard = () => {
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [updatedAt, setUpdatedAt] = useState(null);

  const load = useCallback(() => {
    api.get('/billing/summary')
      .then(({ data: body }) => {
        setData(body);
        setError(null);
        setUpdatedAt(new Date());
      })
      .catch(() => setError('Could not load the cash desk. Please refresh.'));
  }, []);

  useEffect(() => {
    load();
    const id = setInterval(() => document.visibilityState === 'visible' && load(), 30000);
    window.addEventListener('hm:new-notifications', load);
    return () => {
      clearInterval(id);
      window.removeEventListener('hm:new-notifications', load);
    };
  }, [load]);

  const methods = data ? Object.entries(data.by_method) : [];

  return (
    <div className="space-y-6">
      <div className="bg-gradient-to-r from-emerald-600 to-teal-600 rounded-lg p-4 md:p-6 text-white">
        <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
          <div>
            <h1 className="text-2xl md:text-3xl font-bold">Cash Desk</h1>
            <p className="text-emerald-100 mt-1">
              {new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
            </p>
          </div>
          <div className="flex flex-col sm:flex-row gap-2">
            <Link to="/billing/new"><Button variant="secondary" className="w-full bg-white text-emerald-700 hover:bg-gray-100">New Bill</Button></Link>
            <Link to="/patients/new"><Button variant="secondary" className="w-full bg-white text-emerald-700 hover:bg-gray-100">Register New Patient</Button></Link>
            <Link to="/billing?tab=verify"><Button variant="secondary" className="w-full bg-white/10 text-white border-white/40 hover:bg-white/20">Check a Receipt</Button></Link>
            <Link to="/billing?tab=all"><Button variant="secondary" className="w-full bg-white/10 text-white border-white/40 hover:bg-white/20">Find a Bill</Button></Link>
          </div>
        </div>
      </div>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <Stat value={data ? data.outstanding_bills : '–'} label="Waiting to pay" hint={data ? money(data.outstanding_amount) + ' due' : ''} to="/billing" tone="text-red-700" />
        <Stat value={data ? data.bills_paid_today : '–'} label="Bills settled today" hint="View payments" to="/billing?tab=payments" tone="text-emerald-700" />
        <Stat value={data ? data.receipts_today : '–'} label="Receipts issued today" hint="View payments" to="/billing?tab=payments" />
        <Stat value={data ? money(data.collected_today) : '–'} label="Total bills collected today" hint="All payment methods" to="/billing?tab=payments" tone="text-emerald-700" />
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card title="Waiting to Pay">
            <div className="flex items-center gap-2 pb-2">
              <p className="text-xs text-gray-500">Oldest first. Lab tests are done once they are paid.</p>
              <span className="ml-auto text-xs text-gray-500">
                {updatedAt ? `Updated ${updatedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` : 'Loading…'}
              </span>
              <button type="button" onClick={load} className="min-h-11 sm:min-h-9 px-2 text-sm text-blue-600 hover:text-blue-800">Refresh</button>
            </div>
            {!data ? (
              <p className="py-6 text-center text-gray-500">Loading…</p>
            ) : data.queue.length === 0 ? (
              <p className="py-6 text-center text-gray-500">Nobody is waiting to pay.</p>
            ) : (
              <ul className="divide-y divide-gray-100">
                {data.queue.map((b) => <QueueBill key={b.id} b={b} />)}
              </ul>
            )}
          </Card>
        </div>

        <div className="space-y-6">
          <Card title="Today's Takings">
            {!data ? (
              <p className="py-6 text-center text-gray-500">Loading…</p>
            ) : (
              <dl className="divide-y divide-gray-100">
                {methods.map(([key, m]) => (
                  <div key={key} className="flex items-center justify-between py-2 text-sm">
                    <dt className="text-gray-600">{m.label}{m.count ? <span className="text-gray-400"> · {m.count}</span> : null}</dt>
                    <dd className="font-semibold text-gray-900">{money(m.amount)}</dd>
                  </div>
                ))}
                <div className="flex items-center justify-between py-2 text-sm">
                  <dt className="font-semibold text-gray-900">Total</dt>
                  <dd className="text-lg font-bold text-emerald-700">{money(data.collected_today)}</dd>
                </div>
              </dl>
            )}
          </Card>

          <Card title="Receipts Today">
            {!data ? (
              <p className="py-6 text-center text-gray-500">Loading…</p>
            ) : data.recent_payments.length === 0 ? (
              <p className="py-6 text-center text-gray-500">No payments yet today.</p>
            ) : (
              <ul className="divide-y divide-gray-100">
                {data.recent_payments.map((p) => (
                  <li key={p.id}>
                    <Link to={`/billing/receipts/${p.id}`} className="flex items-center gap-2 py-2 text-sm hover:bg-gray-50 rounded px-1">
                      <span className="min-w-0 flex-1">
                        <span className={`block font-medium truncate ${p.status === 'void' ? 'line-through text-gray-400' : 'text-gray-900'}`}>{p.patient_name}</span>
                        <span className="block text-xs text-gray-500">{p.receipt_number} · {p.method_label} · {timeOnly(p.received_at)}</span>
                      </span>
                      <span className={`shrink-0 font-semibold ${p.status === 'void' ? 'line-through text-gray-400' : 'text-gray-900'}`}>{money(p.amount)}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      </div>
    </div>
  );
};

export default CashierDashboard;
