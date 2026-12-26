import React from 'react';
import { Link } from 'react-router-dom';

/** ₦12,500.00 */
export const money = (n) => `₦${Number(n || 0).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export const METHODS = [
  { value: 'cash', label: 'Cash' },
  { value: 'pos', label: 'POS / card' },
  { value: 'transfer', label: 'Bank transfer' },
  { value: 'hmo', label: 'HMO cover' },
];

const STATUS = {
  unpaid: { label: 'Unpaid', className: 'bg-red-100 text-red-800' },
  part_paid: { label: 'Part paid', className: 'bg-amber-100 text-amber-800' },
  paid: { label: 'Paid', className: 'bg-green-100 text-green-800' },
  void: { label: 'Void', className: 'bg-gray-100 text-gray-600' },
};

export const BillStatus = ({ status }) => {
  const s = STATUS[status] || STATUS.unpaid;
  return <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-semibold ${s.className}`}>{s.label}</span>;
};

export const errorMessage = (err, fallback) =>
  (err && err.response && err.response.data && err.response.data.message) || fallback;

export const dateTime = (s) => {
  if (!s) return '';
  const d = new Date(String(s).replace(' ', 'T'));
  return d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
};

export const timeOnly = (s) => {
  if (!s) return '';
  return new Date(String(s).replace(' ', 'T')).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
};

export const isToday = (s) => s && String(s).slice(0, 10) === new Date().toLocaleDateString('en-CA');

export const EMAIL_NOTE = {
  sent: 'The receipt has been emailed to the patient.',
  no_email: 'The patient has no email on file — hand them the printed receipt.',
  failed: 'The receipt email could not be sent — hand them the printed receipt.',
  skipped: '',
};

export const inputClass = 'block w-full min-h-11 rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';

/** One outstanding bill in the cashier's queue. */
export const QueueBill = ({ b }) => (
  <li>
    <Link to={`/billing/bills/${b.id}`} className="flex items-center gap-3 py-3 hover:bg-gray-50 rounded px-1">
      <span className="min-w-0 flex-1">
        <span className="flex flex-wrap items-center gap-2 font-medium text-gray-900">
          {b.patient_name}
          <span className="text-xs font-normal text-gray-500">#{b.patient_id}</span>
          <BillStatus status={b.status} />
          {b.hmo_name && <span className="rounded bg-blue-50 px-1.5 text-xs text-blue-700">{b.hmo_name}</span>}
        </span>
        <span className="block text-xs text-gray-500 truncate">{b.items_summary || 'No charges'}</span>
        <span className="block text-xs text-gray-400">{b.bill_number} · {isToday(b.created_at) ? `today ${timeOnly(b.created_at)}` : dateTime(b.created_at)}</span>
      </span>
      <span className="shrink-0 text-right">
        <span className="block font-bold text-gray-900">{money(b.balance)}</span>
        {b.paid > 0 && <span className="block text-xs text-gray-500">of {money(b.total)}</span>}
        <span className="mt-1 inline-block rounded-md bg-primary-600 px-3 py-1 text-xs font-semibold text-white">Take payment</span>
      </span>
    </Link>
  </li>
);
