import React, { useEffect, useState } from 'react';
import Button from './Button';
import { api } from '../services/apiService';
import { ymd } from '../utils/labUtils';

const inputClass = 'block w-full min-h-11 rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';

const time12 = (t) => {
  if (!t) return '';
  const [h, m] = String(t).split(':').map(Number);
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
};

const EMAIL_NOTE = {
  sent: ' The patient has been emailed the new time.',
  no_email: ' The patient has no email on file, so please let them know.',
  failed: ' The email to the patient could not be sent, so please let them know.',
};

/**
 * Front desk: move an appointment to another date and free time with the same
 * doctor. The doctor and the patient are notified, and the patient is emailed.
 */
const RescheduleAppointment = ({ appointment, onDone }) => {
  const [open, setOpen] = useState(false);
  const [date, setDate] = useState(ymd(new Date()));
  const [slots, setSlots] = useState(null);
  const [slotMessage, setSlotMessage] = useState('');
  const [time, setTime] = useState('');
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState(null);

  // Free times for this doctor on the chosen day (today: only times still ahead)
  useEffect(() => {
    if (!open || !date) return undefined;
    setTime('');
    setSlots(null);
    let alive = true;
    api.get('/appointments/availability', { doctor_id: appointment.doctor_id, date })
      .then(({ data }) => {
        if (!alive) return;
        let free = (data && data.available_slots) || [];
        setSlotMessage((data && data.message) || '');
        if (date === ymd(new Date())) {
          const now = new Date();
          const minutes = now.getHours() * 60 + now.getMinutes();
          free = free.filter((t) => {
            const [h, m] = String(t).split(':').map(Number);
            return h * 60 + m > minutes;
          });
        }
        setSlots(free);
      })
      .catch(() => alive && setSlots([]));
    return () => { alive = false; };
  }, [open, date, appointment.doctor_id]);

  const save = async () => {
    if (!time) {
      setError('Choose a new time.');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      const { data } = await api.post(`/appointments/${appointment.ID}/reschedule`, {
        appointment_date: date,
        appointment_time: String(time).slice(0, 5),
        reason: reason.trim(),
      });
      setOpen(false);
      setReason('');
      const when = `${new Date(`${date}T00:00`).toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' })} at ${time12(time)}`;
      onDone(data, `Appointment moved to ${when}. The doctor has been notified.${EMAIL_NOTE[data && data.patient_email] || ''}`);
    } catch (err) {
      setError((err.response && err.response.data && err.response.data.message) || 'The appointment could not be rescheduled.');
    } finally {
      setSaving(false);
    }
  };

  if (!open) {
    return (
      <Button type="button" variant="secondary" onClick={() => setOpen(true)}>Reschedule</Button>
    );
  }

  return (
    <div className="w-full rounded-lg border border-blue-200 bg-blue-50/40 p-4 space-y-4">
      <div className="flex items-center justify-between gap-2">
        <h3 className="font-semibold text-gray-900">Reschedule this appointment</h3>
        <button type="button" onClick={() => { setOpen(false); setError(null); }} className="min-h-11 px-2 text-sm text-gray-600 hover:text-gray-900">Close</button>
      </div>
      <p className="text-sm text-gray-600">Same doctor, new date and time. The doctor and the patient are notified, and the patient is emailed.</p>
      {error && <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}
      <div className="max-w-xs">
        <label htmlFor="rs-date" className="block text-sm font-medium text-gray-700 mb-1">New date</label>
        <input id="rs-date" type="date" className={inputClass} value={date} min={ymd(new Date())} onChange={(e) => setDate(e.target.value)} />
      </div>
      <div>
        <p className="block text-sm font-medium text-gray-700 mb-2">New time</p>
        {slots === null ? (
          <p className="text-sm text-gray-500">Loading free times…</p>
        ) : slots.length === 0 ? (
          <p className="text-sm text-gray-500">{slotMessage || 'No free times on this day.'} Try another day.</p>
        ) : (
          <div className="grid grid-cols-3 sm:grid-cols-5 gap-2">
            {slots.map((t) => (
              <button
                key={t}
                type="button"
                onClick={() => setTime(t)}
                aria-pressed={time === t}
                className={`min-h-11 rounded-md border px-2 text-sm font-medium ${time === t ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-blue-400'}`}
              >
                {time12(t)}
              </button>
            ))}
          </div>
        )}
      </div>
      <div>
        <label htmlFor="rs-reason" className="block text-sm font-medium text-gray-700 mb-1">Reason for the change (optional, shown to the patient)</label>
        <input id="rs-reason" className={inputClass} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. The doctor is away that morning" maxLength={255} />
      </div>
      <div className="flex flex-col sm:flex-row gap-2">
        <Button type="button" variant="primary" onClick={save} disabled={saving || !time}>{saving ? 'Saving…' : 'Move appointment'}</Button>
        <Button type="button" variant="secondary" onClick={() => { setOpen(false); setError(null); }}>Cancel</Button>
      </div>
    </div>
  );
};

export default RescheduleAppointment;
