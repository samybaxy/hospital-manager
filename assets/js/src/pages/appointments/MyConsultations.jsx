import React, { useCallback, useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import Card from '../../components/Card';
import DoctorAppointmentRow from '../../components/DoctorAppointmentRow';
import { api } from '../../services/apiService';

const TABS = [
  { value: 'upcoming', label: 'Upcoming', params: { upcoming: 'true', sort_by: 'appointment_date', sort_order: 'asc' }, empty: 'No upcoming appointments. Bookings made at the front desk or by your patients appear here.' },
  { value: 'completed', label: 'Completed', params: { status: 'completed', sort_by: 'appointment_date', sort_order: 'desc' }, empty: 'No completed consultations yet.' },
  { value: 'all', label: 'All', params: { sort_by: 'appointment_date', sort_order: 'desc' }, empty: 'No appointments yet.' },
];
const PER_PAGE = 20;

/**
 * A doctor's own appointments: upcoming, completed (their consultations) or all.
 * Doctors don't get the hospital-wide Appointments page; the API only returns
 * their own appointments.
 */
const MyConsultations = () => {
  const location = useLocation();
  const navigate = useNavigate();
  const fromQuery = new URLSearchParams(location.search).get('tab');
  const tab = TABS.find((t) => t.value === fromQuery) || TABS[0];

  const [rows, setRows] = useState(null);
  const [error, setError] = useState(null);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');

  useEffect(() => {
    const id = setTimeout(() => setDebounced(search.trim()), 300);
    return () => clearTimeout(id);
  }, [search]);

  useEffect(() => { setPage(1); }, [tab.value, debounced]);

  const load = useCallback(async (quiet = false) => {
    if (!quiet) setRows(null);
    try {
      const params = { ...tab.params, page, per_page: PER_PAGE };
      if (debounced) params.search = debounced;
      const { data } = await api.get('/appointments', params);
      const body = (data && (data.data || data)) || {};
      const list = body.appointments && Array.isArray(body.appointments.items) ? body.appointments.items
        : Array.isArray(body.appointments) ? body.appointments : [];
      setRows(list);
      setLastPage((body.appointments && body.appointments.lastPage) || body.total_pages || 1);
      setTotal((body.appointments && body.appointments.total) || body.total || list.length);
      setError(null);
    } catch (e) {
      setError('Could not load your appointments. Please try again.');
      setRows([]);
    }
  }, [tab, page, debounced]);

  useEffect(() => { load(); }, [load]);

  // New bookings from the OPD arrive as notifications: refresh in place
  useEffect(() => {
    const refresh = () => load(true);
    window.addEventListener('hm:new-notifications', refresh);
    return () => window.removeEventListener('hm:new-notifications', refresh);
  }, [load]);

  const returnPath = `/consultations${location.search}`;

  return (
    <div className="space-y-6">
      <div className="bg-gradient-to-r from-blue-600 to-purple-600 rounded-lg p-4 md:p-6 text-white">
        <h1 className="text-2xl md:text-3xl font-bold">My Consultations</h1>
        <p className="text-blue-100 mt-1">Your appointments, booked at the front desk or by your patients. Open one to see the patient's history and lab reports.</p>
      </div>

      <Card>
        <div className="flex flex-col sm:flex-row sm:items-center gap-3 pb-4 border-b border-gray-100">
          <div role="tablist" aria-label="Which appointments" className="inline-flex rounded-full bg-gray-100 p-1 self-start">
            {TABS.map((t) => (
              <button
                key={t.value}
                type="button"
                role="tab"
                aria-selected={tab.value === t.value}
                onClick={() => navigate(`/consultations?tab=${t.value}`, { replace: true })}
                className={`min-h-11 sm:min-h-9 rounded-full px-4 text-sm font-semibold ${tab.value === t.value ? 'bg-white text-primary-800 shadow-sm' : 'text-gray-600 hover:text-gray-900'}`}
              >
                {t.label}
              </button>
            ))}
          </div>
          <label htmlFor="consult-search" className="sr-only">Search by patient or reason</label>
          <input
            id="consult-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by patient or reason"
            className="sm:ml-auto w-full sm:w-72 min-h-11 rounded-md border border-gray-300 px-3 text-base sm:text-sm"
          />
        </div>

        {error && <p className="py-4 text-sm text-red-700">{error}</p>}
        {!rows ? (
          <div className="py-10 flex justify-center">
            <div className="animate-spin rounded-full h-8 w-8 border-t-2 border-b-2 border-blue-500"></div>
          </div>
        ) : rows.length === 0 ? (
          <p className="py-10 text-center text-gray-500">{debounced ? 'Nothing matches your search.' : tab.empty}</p>
        ) : (
          <>
            <p className="pt-3 text-xs text-gray-500">{total} {total === 1 ? 'appointment' : 'appointments'}</p>
            <ul className="divide-y divide-gray-100">
              {rows.map((a) => (
                <DoctorAppointmentRow key={a.ID} appointment={a} returnPath={returnPath} showStatus={tab.value !== 'upcoming'} />
              ))}
            </ul>
            {lastPage > 1 && (
              <div className="flex items-center justify-between gap-3 pt-4 border-t border-gray-100">
                <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="min-h-11 rounded-md border border-gray-300 px-4 text-sm font-medium disabled:opacity-40">Previous</button>
                <span className="text-sm text-gray-600">Page {page} of {lastPage}</span>
                <button type="button" disabled={page >= lastPage} onClick={() => setPage((p) => p + 1)} className="min-h-11 rounded-md border border-gray-300 px-4 text-sm font-medium disabled:opacity-40">Next</button>
              </div>
            )}
          </>
        )}
      </Card>
    </div>
  );
};

export default MyConsultations;
