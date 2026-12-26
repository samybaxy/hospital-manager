import React from 'react';
import { Link } from 'react-router-dom';

const STATUS = {
  pending: { label: 'Waiting', className: 'bg-yellow-100 text-yellow-800' },
  scheduled: { label: 'Waiting', className: 'bg-yellow-100 text-yellow-800' },
  confirmed: { label: 'Confirmed', className: 'bg-blue-100 text-blue-800' },
  completed: { label: 'Seen', className: 'bg-green-100 text-green-800' },
  cancelled: { label: 'Cancelled', className: 'bg-gray-100 text-gray-600' },
  no_show: { label: 'No show', className: 'bg-gray-100 text-gray-600' },
};

const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

export const time12 = (t) => {
  if (!t) return '';
  const [h, m] = String(t).split(':').map(Number);
  if (Number.isNaN(h)) return '';
  return `${((h + 11) % 12) + 1}:${String(m || 0).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
};

/**
 * One appointment in a doctor's list: a calendar tile for the day, the patient and
 * time in the middle, and the "Open patient" action on its own at the right, kept
 * apart from the text so the two never run into each other.
 */
const DoctorAppointmentRow = ({ appointment: a, returnPath = '/', showStatus = false }) => {
  const dateStr = String(a.appointment_date || '').slice(0, 10);
  const day = dateStr ? new Date(`${dateStr}T00:00`) : null;
  const today = new Date();
  const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1);
  const when = dateStr === ymd(today) ? 'Today' : dateStr === ymd(tomorrow) ? 'Tomorrow' : null;
  const name = a.patient_name || [a.first_name, a.last_name].filter(Boolean).join(' ') || 'Patient';
  const status = STATUS[a.status];
  const target = {
    pathname: `/patients/${a.patient_id}`,
    search: '?tab=medical',
  };
  const state = {
    fromAppointment: {
      ID: a.ID,
      date: a.formatted_date || dateStr,
      time: a.appointment_time,
      reason: a.reason,
      status: a.status,
      returnPath,
    },
  };

  return (
    <li className="flex items-center gap-3 sm:gap-4 py-3">
      <div
        className={`w-14 shrink-0 rounded-lg border text-center py-1.5 ${when === 'Today' ? 'border-primary-600 bg-primary-600 text-white' : 'border-primary-100 bg-primary-50 text-primary-900'}`}
        aria-hidden="true"
      >
        <span className="block text-[11px] font-semibold uppercase tracking-wide">
          {day ? day.toLocaleDateString(undefined, { weekday: 'short' }) : '—'}
        </span>
        <span className="block text-xl font-bold leading-tight">{day ? day.getDate() : ''}</span>
        <span className="block text-[11px]">{day ? day.toLocaleDateString(undefined, { month: 'short' }) : ''}</span>
      </div>

      <div className="min-w-0 flex-1">
        <p className="font-semibold text-gray-900 break-words leading-snug">{name}</p>
        <p className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
          <span className="inline-flex items-center gap-1 font-medium text-gray-800">
            <svg className="size-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            {time12(a.appointment_time)}
          </span>
          {when && <span className="rounded-full bg-primary-100 px-2 py-0.5 text-xs font-semibold text-primary-800">{when}</span>}
          {showStatus && status && <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${status.className}`}>{status.label}</span>}
          <span className="sr-only">{a.formatted_date || dateStr}</span>
        </p>
        {a.reason && <p className="mt-0.5 text-xs text-gray-500 truncate">{a.reason}</p>}
      </div>

      {a.patient_id ? (
        <Link
          to={target}
          state={state}
          aria-label={`Open ${name}'s record`}
          className="shrink-0 inline-flex items-center gap-1 min-h-11 rounded-full border border-primary-200 bg-white pl-3 pr-2 text-sm font-medium text-primary-700 shadow-sm hover:bg-primary-50 hover:border-primary-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
        >
          <span className="hidden min-[400px]:inline">Open patient</span>
          <span className="min-[400px]:hidden">Open</span>
          <svg className="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
          </svg>
        </Link>
      ) : null}
    </li>
  );
};

export default DoctorAppointmentRow;
