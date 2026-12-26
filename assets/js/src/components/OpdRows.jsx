import React from 'react';
import { Link } from 'react-router-dom';
import Button from './Button';

export const STATUS_STYLES = {
  pending: { label: 'Waiting', className: 'bg-yellow-100 text-yellow-800' },
  scheduled: { label: 'Waiting', className: 'bg-yellow-100 text-yellow-800' },
  confirmed: { label: 'Waiting', className: 'bg-yellow-100 text-yellow-800' },
  completed: { label: 'Seen', className: 'bg-green-100 text-green-800' },
  cancelled: { label: 'Cancelled', className: 'bg-gray-100 text-gray-600' },
  no_show: { label: 'No show', className: 'bg-gray-100 text-gray-600' },
};
export const WAITING = ['pending', 'scheduled', 'confirmed'];

export const time12 = (t) => {
  if (!t) return '';
  const [h, m] = String(t).split(':').map(Number);
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
};

export const shortDate = (d) => (d ? new Date(`${String(d).slice(0, 10)}T00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '');

/** Minutes past the booked time today (0 when not yet due). */
const minutesLate = (t) => {
  if (!t) return 0;
  const [h, m] = String(t).split(':').map(Number);
  const now = new Date();
  return Math.max(0, now.getHours() * 60 + now.getMinutes() - (h * 60 + m));
};

const waitLabel = (mins) => (mins < 60 ? `${mins} min` : `${Math.floor(mins / 60)} h ${mins % 60} min`);

/** One of today's appointments: time, patient, doctor, status. Opens the appointment. */
/** Consultation fee status on the OPD queue (only when a fee was charged). */
const PAYMENT_STYLES = {
  paid: 'bg-green-50 text-green-700',
  part_paid: 'bg-amber-50 text-amber-800',
  unpaid: 'bg-red-50 text-red-700',
};

export const QueueRow = ({ a, returnPath = '/', returnTo = 'dashboard', showWait = false }) => {
  const st = STATUS_STYLES[a.status] || { label: a.status, className: 'bg-gray-100 text-gray-700' };
  const late = showWait && WAITING.includes(a.status) ? minutesLate(a.appointment_time) : 0;
  return (
    <li>
      <Link to={`/appointments/${a.ID}`} state={{ returnTo, returnPath }} className="flex items-start gap-3 py-3 px-1 min-h-11 hover:bg-gray-50 rounded">
        <span className="w-16 shrink-0 text-sm font-semibold text-gray-700">{time12(a.appointment_time)}</span>
        <span className="min-w-0 flex-1">
          <span className="block font-medium break-words">{a.patient_name || 'Unknown patient'}</span>
          <span className="block text-sm text-gray-600 break-words">
            Dr. {a.doctor_name}{a.doctor_specialty ? ` · ${a.doctor_specialty}` : ''}
            {a.doctor_away && <span className="ml-1 rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-800">Doctor away</span>}
          </span>
          {a.reason && <span className="block text-xs text-gray-500 truncate">{a.reason}</span>}
          {late > 0 && <span className="block text-xs font-medium text-orange-700">Waiting {waitLabel(late)} past booked time</span>}
          {a.payment_status && WAITING.includes(a.status) && (
            <span className={`mt-0.5 inline-block rounded px-1.5 text-xs font-semibold ${PAYMENT_STYLES[a.payment_status] || PAYMENT_STYLES.unpaid}`}>
              {a.payment_status === 'paid' ? 'Consultation paid' : a.payment_status === 'part_paid' ? 'Part paid — send to cashier' : 'Not paid — send to cashier'}
            </span>
          )}
        </span>
        <span className={`shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold ${st.className}`}>{st.label}</span>
      </Link>
    </li>
  );
};

/** A registered patient with their next booking, or a Book button. */
export const PatientRow = ({ p, canBook }) => (
  <li className="flex flex-wrap items-center gap-3 py-3 px-1">
    <span className="min-w-0 flex-1">
      <Link to={`/patients/${p.ID}`} className="block font-medium text-blue-700 hover:underline break-words">{[p.first_name, p.last_name].filter(Boolean).join(' ')}</Link>
      <span className="block text-xs text-gray-500 truncate">
        #{p.ID}{p.phone ? ` · ${p.phone}` : ''}{p.gender ? ` · ${p.gender}` : ''}{p.age ? ` · ${p.age} yrs` : ''} · registered {shortDate(p.created_at)}
      </span>
    </span>
    {p.next_appointment ? (
      <span className="shrink-0 rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">Booked for {shortDate(p.next_appointment)}</span>
    ) : canBook ? (
      <Link to={`/appointments/new?patient_id=${p.ID}`} className="shrink-0">
        <Button variant="primary" className="text-xs px-3 py-1">Book appointment</Button>
      </Link>
    ) : (
      <span className="shrink-0 text-xs text-gray-500">Not booked</span>
    )}
  </li>
);
