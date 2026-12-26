import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../services/apiService';

/**
 * The doctor's "Available / Away" switch. The OPD, the lab and other staff see
 * it next to the doctor's name. An optional note says why or until when.
 */
const PresenceToggle = ({ initial }) => {
  const [presence, setPresence] = useState(initial || { status: 'available', note: '' });
  const [note, setNote] = useState((initial && initial.note) || '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState(null);

  useEffect(() => {
    if (initial) {
      setPresence(initial);
      setNote(initial.note || '');
    }
  }, [initial]);

  const away = presence.status === 'away';

  const save = async (status, nextNote = note) => {
    setSaving(true);
    setError(null);
    try {
      const { data } = await api.put('/profile/presence', { status, note: nextNote });
      const saved = (data && data.data) || { status, note: nextNote };
      setPresence(saved);
      setNote(saved.note || '');
    } catch (err) {
      setError('Could not update your status. Please try again.');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className={`rounded-lg border p-3 sm:p-4 ${away ? 'border-amber-300 bg-amber-50' : 'border-green-200 bg-green-50'}`}>
      <div className="flex flex-col sm:flex-row sm:items-center gap-3">
        <div className="min-w-0 flex-1">
          <p className="font-semibold text-gray-900 flex items-center gap-2">
            <span className={`inline-block size-2.5 rounded-full ${away ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true"></span>
            {away ? 'You are shown as Away' : 'You are shown as Available'}
          </p>
          <p className="text-xs text-gray-600">
            The OPD, the lab and other staff see this next to your name.{' '}
            <Link to="/profile#working-hours" className="text-blue-700 hover:underline">Set your working hours</Link>
          </p>
        </div>
        <div role="group" aria-label="Your status" className="inline-flex shrink-0 rounded-full bg-white p-1 shadow-sm border border-gray-200">
          {[['available', 'Available'], ['away', 'Away']].map(([value, label]) => (
            <button
              key={value}
              type="button"
              disabled={saving}
              aria-pressed={presence.status === value}
              onClick={() => presence.status !== value && save(value, value === 'away' ? note : '')}
              className={`min-h-11 px-4 rounded-full text-sm font-semibold transition-colors ${
                presence.status === value
                  ? value === 'away' ? 'bg-amber-500 text-white' : 'bg-green-600 text-white'
                  : 'text-gray-600 hover:bg-gray-100'
              }`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>
      {away && (
        <form
          className="mt-3 flex flex-col sm:flex-row gap-2"
          onSubmit={(e) => { e.preventDefault(); save('away', note); }}
        >
          <label htmlFor="presence-note" className="sr-only">Note for staff</label>
          <input
            id="presence-note"
            className="min-h-11 flex-1 rounded-md border border-gray-300 px-3 text-sm"
            placeholder="Optional note, e.g. In theatre until 2pm"
            maxLength={120}
            value={note}
            onChange={(e) => setNote(e.target.value)}
          />
          <button type="submit" disabled={saving || note === (presence.note || '')} className="min-h-11 rounded-md bg-white border border-gray-300 px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">
            Save note
          </button>
        </form>
      )}
      {error && <p className="mt-2 text-sm text-red-700">{error}</p>}
    </div>
  );
};

export default PresenceToggle;
