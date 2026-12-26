import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import Card from '../components/Card';
import Button from '../components/Button';
import { QueueRow, PatientRow, WAITING } from '../components/OpdRows';
import { api } from '../services/apiService';
import { useUserAccess } from '../hooks/useUserAccess';

export const OPD_VIEWS = [
  { value: 'appointments', label: 'Appointments today', count: (c) => c.total, empty: 'No appointments booked for today yet.', hint: 'Everyone booked for today, in time order.' },
  { value: 'waiting', label: 'Waiting to be seen', count: (c) => c.waiting, empty: 'Nobody is waiting. Everyone booked for today has been seen.', hint: 'Booked for today but not yet seen by the doctor. Longest waits first.' },
  { value: 'seen', label: 'Seen today', count: (c) => c.completed, empty: 'No patient has been seen yet today.', hint: 'Patients the doctor has finished with today.' },
  { value: 'registered', label: 'Registered today', count: (c) => c.patients_registered_today, empty: 'No new patients registered today.', hint: 'New patients registered today. Book anyone who still needs a doctor.' },
];

/**
 * Today at the OPD: the lists behind the dashboard tiles (appointments, waiting,
 * seen, registered), with a search and a doctor filter. Refreshes every 30s and
 * when a notification arrives.
 */
const OpdToday = () => {
  const location = useLocation();
  const navigate = useNavigate();
  const { hasAccess } = useUserAccess();
  const view = OPD_VIEWS.find((v) => v.value === new URLSearchParams(location.search).get('view')) || OPD_VIEWS[1];

  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [search, setSearch] = useState('');
  const [doctor, setDoctor] = useState('');
  const [updatedAt, setUpdatedAt] = useState(null);

  const load = useCallback(() => {
    api.get('/dashboard/opd')
      .then(({ data: body }) => { setData(body); setError(null); setUpdatedAt(new Date()); })
      .catch(() => setError("Could not load today's OPD lists. Please refresh."));
  }, []);

  useEffect(() => {
    load();
    const id = setInterval(() => { if (document.visibilityState === 'visible') load(); }, 30000);
    window.addEventListener('hm:new-notifications', load);
    return () => { clearInterval(id); window.removeEventListener('hm:new-notifications', load); };
  }, [load]);

  const counts = (data && data.counts) || {};
  const q = search.trim().toLowerCase();

  const appointments = useMemo(() => {
    let list = (data && data.queue) || [];
    if (view.value === 'waiting') list = list.filter((a) => WAITING.includes(a.status));
    if (view.value === 'seen') list = list.filter((a) => a.status === 'completed');
    if (doctor) list = list.filter((a) => String(a.doctor_id) === doctor);
    if (q) list = list.filter((a) => `${a.patient_name} ${a.patient_phone || ''} ${a.doctor_name} ${a.reason || ''}`.toLowerCase().includes(q));
    return list;
  }, [data, view.value, doctor, q]);

  const patients = useMemo(() => {
    const list = (data && data.registered_today) || [];
    return q ? list.filter((p) => `${p.first_name} ${p.last_name} ${p.phone || ''} ${p.ID}`.toLowerCase().includes(q)) : list;
  }, [data, q]);

  const doctorsToday = useMemo(() => {
    const seen = new Map();
    ((data && data.queue) || []).forEach((a) => { if (!seen.has(a.doctor_id)) seen.set(a.doctor_id, a.doctor_name); });
    return [...seen.entries()];
  }, [data]);

  const isPatients = view.value === 'registered';
  const shown = isPatients ? patients : appointments;
  const returnPath = `/opd/today?view=${view.value}`;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <Link to="/" className="text-sm text-blue-600 hover:text-blue-800">&larr; OPD dashboard</Link>
        <h1 className="w-full text-2xl font-bold text-gray-900">Today at the OPD</h1>
        <p className="w-full -mt-2 text-sm text-gray-500">
          {new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
        </p>
      </div>

      <nav className="grid grid-cols-2 lg:grid-cols-4 gap-3" aria-label="Today's lists">
        {OPD_VIEWS.map((v) => {
          const active = v.value === view.value;
          return (
            <Link
              key={v.value}
              to={`/opd/today?view=${v.value}`}
              replace
              aria-current={active ? 'page' : undefined}
              className={`block rounded-lg p-3 text-center shadow-sm ${active ? 'bg-blue-600 text-white ring-2 ring-blue-300' : 'bg-white text-gray-900 hover:ring-2 hover:ring-primary-300'}`}
            >
              <span className="block text-xl sm:text-2xl font-bold">{data ? v.count(counts) : '–'}</span>
              <span className={`block text-xs sm:text-sm ${active ? 'text-blue-100' : 'text-gray-500'}`}>{v.label}</span>
            </Link>
          );
        })}
      </nav>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <Card title={view.label}>
        <p className="-mt-1 pb-3 text-sm text-gray-500">{view.hint}</p>
        <div className="flex flex-wrap items-center gap-2 pb-3">
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={isPatients ? 'Search name, phone or patient #' : 'Search patient, doctor or reason'}
            className="min-h-11 sm:min-h-9 w-full sm:w-72 rounded-md border border-gray-300 px-3 text-sm focus:border-blue-500 focus:ring-blue-500"
          />
          {!isPatients && doctorsToday.length > 1 && (
            <select
              value={doctor}
              onChange={(e) => setDoctor(e.target.value)}
              aria-label="Filter by doctor"
              className="min-h-11 sm:min-h-9 w-full sm:w-auto rounded-md border border-gray-300 px-3 text-sm"
            >
              <option value="">All doctors</option>
              {doctorsToday.map(([id, name]) => <option key={id} value={String(id)}>Dr. {name}</option>)}
            </select>
          )}
          <span className="ml-auto text-xs text-gray-500">
            {updatedAt ? `Updated ${updatedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` : 'Loading…'}
          </span>
          <button type="button" onClick={load} className="min-h-11 sm:min-h-9 px-2 text-sm text-blue-600 hover:text-blue-800">Refresh</button>
        </div>

        {!data ? (
          <p className="py-6 text-center text-gray-500">Loading…</p>
        ) : shown.length === 0 ? (
          <div className="py-8 text-center text-gray-500">
            <p>{q || doctor ? 'No match for this search.' : view.empty}</p>
            {!q && !doctor && isPatients && hasAccess('create_patients') && (
              <Link to="/patients/new" className="mt-3 inline-block"><Button variant="primary">Register New Patient</Button></Link>
            )}
            {!q && !doctor && view.value === 'appointments' && hasAccess('book_appointments') && (
              <Link to="/appointments/new" className="mt-3 inline-block"><Button variant="primary">Book Appointment</Button></Link>
            )}
          </div>
        ) : isPatients ? (
          <ul className="divide-y divide-gray-100">
            {shown.map((p) => <PatientRow key={p.ID} p={p} canBook={hasAccess('book_appointments')} />)}
          </ul>
        ) : (
          <ul className="divide-y divide-gray-100">
            {shown.map((a) => <QueueRow key={a.ID} a={a} returnTo="opd" returnPath={returnPath} showWait={view.value === 'waiting'} />)}
          </ul>
        )}
        {data && shown.length > 0 && (
          <p className="pt-3 text-xs text-gray-500">{shown.length} {shown.length === 1 ? 'entry' : 'entries'}</p>
        )}
      </Card>
    </div>
  );
};

export default OpdToday;
