import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import Card from './Card';
import Button from './Button';
import { api } from '../services/apiService';
import { useUserAccess } from '../hooks/useUserAccess';
import { QueueRow, PatientRow, WAITING } from './OpdRows';
import { OPD_VIEWS } from '../pages/OpdToday';

const FILTERS = [
  { value: 'waiting', label: 'Waiting' },
  { value: 'all', label: 'All today' },
  { value: 'completed', label: 'Seen' },
];

const Stat = ({ value, label, hint, to }) => {
  const body = (
    <>
      <span className="block text-xl sm:text-2xl font-bold truncate">{value}</span>
      <span className="block text-xs sm:text-sm text-gray-500 truncate">{label}</span>
      {hint && <span className="block text-xs text-gray-400 truncate">{hint}</span>}
    </>
  );
  const className = 'block bg-white p-3 rounded shadow-sm text-center min-w-0 text-gray-900';
  return to ? <Link to={to} className={`${className} hover:ring-2 hover:ring-primary-300`}>{body}</Link> : <div className={className}>{body}</div>;
};

/**
 * The outpatient department (OPD) front desk: register patients, book them with a
 * doctor (spreading the load), and follow today's queue. Refreshes every minute.
 */
const OpdDashboard = () => {
  const { hasAccess } = useUserAccess();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [filter, setFilter] = useState('waiting');
  const [updatedAt, setUpdatedAt] = useState(null);
  const [allDoctors, setAllDoctors] = useState(false);

  const load = useCallback(() => {
    api.get('/dashboard/opd')
      .then(({ data: body }) => {
        setData(body);
        setError(null);
        setUpdatedAt(new Date());
      })
      .catch(() => setError('Could not load the OPD figures. Please refresh.'));
  }, []);

  useEffect(() => {
    load();
    const id = setInterval(load, 60000);
    return () => clearInterval(id);
  }, [load]);

  const counts = (data && data.counts) || {};
  const queue = (data && data.queue) || [];
  const shown = queue.filter((a) => (filter === 'all' ? true : filter === 'waiting' ? WAITING.includes(a.status) : a.status === 'completed'));

  return (
    <div className="space-y-6">
      <div className="bg-gradient-to-r from-blue-600 to-purple-600 rounded-lg p-4 md:p-6 text-white">
        <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
          <div>
            <h1 className="text-2xl md:text-3xl font-bold">Outpatient Department</h1>
            <p className="text-blue-100 mt-1">
              {new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
            </p>
          </div>
          <div className="flex flex-col sm:flex-row gap-2">
            {hasAccess('create_patients') && (
              <Link to="/patients/new"><Button variant="secondary" className="w-full bg-white text-blue-700 hover:bg-gray-100">Register New Patient</Button></Link>
            )}
            {hasAccess('book_appointments') && (
              <Link to="/appointments/new"><Button variant="secondary" className="w-full bg-white text-blue-700 hover:bg-gray-100">Book Appointment</Button></Link>
            )}
            {hasAccess('patients') && (
              <Link to="/patients"><Button variant="secondary" className="w-full bg-white/10 text-white border-white/40 hover:bg-white/20">Find a Patient</Button></Link>
            )}
          </div>
        </div>
      </div>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {OPD_VIEWS.map((v) => (
          <Stat
            key={v.value}
            value={data ? v.count(counts) : '–'}
            label={v.label}
            hint={v.value === 'registered' && data ? `${counts.patients_total} patients in all` : 'View list'}
            to={`/opd/today?view=${v.value}`}
          />
        ))}
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2">
          <Card title="Today's Queue">
            <div className="flex flex-wrap items-center gap-2 pb-3">
              {FILTERS.map((f) => (
                <button
                  key={f.value}
                  type="button"
                  onClick={() => setFilter(f.value)}
                  aria-pressed={filter === f.value}
                  className={`min-h-11 sm:min-h-9 rounded-full px-3 text-sm font-medium ${filter === f.value ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'}`}
                >
                  {f.label}
                </button>
              ))}
              <span className="ml-auto text-xs text-gray-500">
                {updatedAt ? `Updated ${updatedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` : 'Loading…'}
              </span>
              <button type="button" onClick={load} className="min-h-11 sm:min-h-9 px-2 text-sm text-blue-600 hover:text-blue-800">Refresh</button>
            </div>
            {!data ? (
              <p className="py-6 text-center text-gray-500">Loading…</p>
            ) : shown.length === 0 ? (
              <p className="py-6 text-center text-gray-500">
                {queue.length === 0 ? 'No appointments today yet.' : 'Nobody in this list.'}
              </p>
            ) : (
              <ul className="divide-y divide-gray-100">
                {shown.map((a) => <QueueRow key={a.ID} a={a} />)}
              </ul>
            )}
          </Card>
        </div>

        <Card title="Doctors Today">
          <p className="text-xs text-gray-500 pb-2">Available doctors first, least busy at the top. Book a patient with a doctor to spread the load.</p>
          {!data ? (
            <p className="py-6 text-center text-gray-500">Loading…</p>
          ) : data.doctors.length === 0 ? (
            <p className="py-6 text-center text-gray-500">No active doctors.</p>
          ) : (
            <ul className="divide-y divide-gray-100">
              {(allDoctors ? data.doctors : data.doctors.slice(0, 8)).map((d) => (
                <li key={d.ID} className="flex items-center gap-3 py-3">
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-x-2 font-medium break-words">
                      <span className={`inline-block size-2 rounded-full ${d.doctor_away ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true"></span>
                      Dr. {d.name}
                      {d.doctor_away && <span className="rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-800">Away</span>}
                    </span>
                    <span className="block text-xs text-gray-500 truncate">
                      {d.specialty ? `${d.specialty} · ` : ''}{d.today_count} today{d.waiting_count ? `, ${d.waiting_count} waiting` : ''}
                    </span>
                    {d.doctor_away && d.doctor_presence && d.doctor_presence.note && (
                      <span className="block text-xs text-amber-800 break-words">{d.doctor_presence.note}</span>
                    )}
                  </span>
                  {hasAccess('book_appointments') && (
                    <Link to={`/appointments/new?doctor_id=${d.ID}`} className="shrink-0">
                      <Button variant="secondary" className="text-xs px-3 py-1">Book</Button>
                    </Link>
                  )}
                </li>
              ))}
            </ul>
          )}
          {data && data.doctors.length > 8 && (
            <button type="button" onClick={() => setAllDoctors((v) => !v)} className="mt-2 min-h-11 text-sm font-medium text-blue-600 hover:text-blue-800">
              {allDoctors ? 'Show fewer' : `Show all ${data.doctors.length} doctors`}
            </button>
          )}
        </Card>
      </div>

      <Card title="Recently Registered">
        {!data ? (
          <p className="py-6 text-center text-gray-500">Loading…</p>
        ) : data.recent_patients.length === 0 ? (
          <p className="py-6 text-center text-gray-500">No patients registered yet.</p>
        ) : (
          <ul className="divide-y divide-gray-100">
            {data.recent_patients.map((p) => <PatientRow key={p.ID} p={p} canBook={hasAccess('book_appointments')} />)}
          </ul>
        )}
      </Card>
    </div>
  );
};

export default OpdDashboard;
