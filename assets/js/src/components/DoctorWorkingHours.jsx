import React, { useEffect, useState } from 'react';
import Card from './Card';
import Button from './Button';
import { api } from '../services/apiService';

const DAYS = [
  ['monday', 'Monday'], ['tuesday', 'Tuesday'], ['wednesday', 'Wednesday'], ['thursday', 'Thursday'],
  ['friday', 'Friday'], ['saturday', 'Saturday'], ['sunday', 'Sunday'],
];
const DEFAULT_SESSION = { start: '09:00', end: '17:00' };
const timeInput = 'min-h-11 rounded-md border border-gray-300 px-2 py-1 text-sm focus:border-primary-500 focus:ring-primary-500';

/** Stored JSON (or object) -> { monday: [{start, end}], ... } with every day present. */
const parse = (raw) => {
  let data = raw;
  if (typeof data === 'string') {
    try { data = data.trim() ? JSON.parse(data) : {}; } catch (e) { data = {}; }
  }
  const out = {};
  DAYS.forEach(([day]) => {
    const sessions = data && Array.isArray(data[day]) ? data[day] : [];
    out[day] = sessions
      .map((s) => ({ start: String(s.start || s.start_time || '').slice(0, 5), end: String(s.end || s.end_time || '').slice(0, 5) }))
      .filter((s) => s.start && s.end);
  });
  return out;
};

/**
 * The doctor's weekly working hours, Monday to Sunday, up to 3 sessions a day.
 * This is what the OPD and patients can book; days without hours are days off.
 */
const DoctorWorkingHours = ({ initial }) => {
  const [hours, setHours] = useState(() => parse(initial));
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState(null);
  const neverSet = !initial || (typeof initial === 'string' && !initial.trim());

  useEffect(() => { setHours(parse(initial)); }, [initial]);

  const update = (day, fn) => {
    setMessage(null);
    setHours((prev) => ({ ...prev, [day]: fn(prev[day]) }));
  };
  const toggleDay = (day, on) => update(day, () => (on ? [{ ...DEFAULT_SESSION }] : []));
  const setTime = (day, i, key, value) => update(day, (sessions) => sessions.map((s, j) => (j === i ? { ...s, [key]: value } : s)));
  const addSession = (day) => update(day, (sessions) => {
    const last = sessions[sessions.length - 1];
    return [...sessions, last ? { start: last.end, end: last.end < '20:00' ? '20:00' : '23:00' } : { ...DEFAULT_SESSION }];
  });
  const removeSession = (day, i) => update(day, (sessions) => sessions.filter((_, j) => j !== i));
  const copyToWeekdays = () => {
    setMessage(null);
    setHours((prev) => {
      const next = { ...prev };
      ['tuesday', 'wednesday', 'thursday', 'friday'].forEach((day) => { next[day] = prev.monday.map((s) => ({ ...s })); });
      return next;
    });
  };

  const save = async () => {
    setSaving(true);
    setMessage(null);
    try {
      const payload = {};
      DAYS.forEach(([day]) => { if (hours[day].length) payload[day] = hours[day]; });
      const { data } = await api.put('/profile/availability', { appointment_availability: payload });
      setHours(parse(data && data.data && data.data.appointment_availability));
      setMessage({ type: 'success', text: 'Working hours saved. The OPD can now book you at these times.' });
    } catch (err) {
      setMessage({ type: 'error', text: (err.response && err.response.data && err.response.data.message) || 'Could not save your working hours.' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card title="Working Hours">
      <p className="text-sm text-gray-600 pb-3">
        Choose the days and times you see patients, Monday to Sunday. Bookings are offered in 30-minute slots within these hours.
        {neverSet && ' You have not set your hours yet, so you can currently be booked 9:00 to 17:00 every day.'}
      </p>
      <ul className="divide-y divide-gray-100">
        {DAYS.map(([day, label]) => {
          const sessions = hours[day];
          const works = sessions.length > 0;
          return (
            <li key={day} className="py-3 flex flex-col sm:flex-row sm:items-start gap-2">
              <label className="flex items-center gap-2 sm:w-40 min-h-11 shrink-0">
                <input type="checkbox" className="size-5" checked={works} onChange={(e) => toggleDay(day, e.target.checked)} />
                <span className={`font-medium ${works ? 'text-gray-900' : 'text-gray-400'}`}>{label}</span>
              </label>
              {works ? (
                <div className="flex-1 space-y-2">
                  {sessions.map((s, i) => (
                    <div key={i} className="flex flex-wrap items-center gap-2">
                      <label className="sr-only" htmlFor={`${day}-${i}-start`}>{label} session {i + 1} start</label>
                      <input id={`${day}-${i}-start`} type="time" step="1800" className={timeInput} value={s.start} onChange={(e) => setTime(day, i, 'start', e.target.value)} />
                      <span className="text-gray-500">to</span>
                      <label className="sr-only" htmlFor={`${day}-${i}-end`}>{label} session {i + 1} end</label>
                      <input id={`${day}-${i}-end`} type="time" step="1800" className={timeInput} value={s.end} onChange={(e) => setTime(day, i, 'end', e.target.value)} />
                      {sessions.length > 1 && (
                        <button type="button" onClick={() => removeSession(day, i)} className="min-h-11 px-2 text-sm text-red-600 hover:text-red-800">Remove</button>
                      )}
                    </div>
                  ))}
                  {sessions.length < 3 && (
                    <button type="button" onClick={() => addSession(day)} className="min-h-11 text-sm font-medium text-blue-600 hover:text-blue-800">+ Add another session</button>
                  )}
                </div>
              ) : (
                <span className="text-sm text-gray-400 sm:pt-3">Day off</span>
              )}
            </li>
          );
        })}
      </ul>
      {message && (
        <div className={`mt-3 rounded-md p-3 text-sm ${message.type === 'success' ? 'bg-green-50 text-green-800 border border-green-200' : 'bg-red-50 text-red-700 border border-red-200'}`}>
          {message.text}
        </div>
      )}
      <div className="mt-4 flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
        {hours.monday.length > 0 && (
          <Button type="button" variant="secondary" onClick={copyToWeekdays}>Copy Monday to Tue–Fri</Button>
        )}
        <Button type="button" variant="primary" onClick={save} disabled={saving}>{saving ? 'Saving…' : 'Save working hours'}</Button>
      </div>
    </Card>
  );
};

export default DoctorWorkingHours;
