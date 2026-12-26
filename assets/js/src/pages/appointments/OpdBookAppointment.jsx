import React, { useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import Card from '../../components/Card';
import Button from '../../components/Button';
import DoctorPicker from '../../components/DoctorPicker';
import { api } from '../../services/apiService';
import { ymd } from '../../utils/labUtils';

const inputClass = 'block w-full min-h-11 rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';

const fullName = (p) => (p ? [p.first_name, p.last_name].filter(Boolean).join(' ') : '');

const time12 = (t) => {
  if (!t) return '';
  const [h, m] = String(t).split(':').map(Number);
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
};

/**
 * OPD booking: the front desk books a registered patient with a doctor.
 * ?patient_id= preselects the patient (from the patients table, or straight after
 * registering), ?doctor_id= the doctor. The doctor is notified by the API.
 */
const OpdBookAppointment = () => {
  const location = useLocation();
  const navigate = useNavigate();
  const query = useMemo(() => new URLSearchParams(location.search), [location.search]);
  const justRegistered = query.get('registered') === '1';

  const [patient, setPatient] = useState(null);
  const [search, setSearch] = useState('');
  const [matches, setMatches] = useState([]);
  const [searching, setSearching] = useState(false);

  const [doctors, setDoctors] = useState([]);
  const [doctorId, setDoctorId] = useState(query.get('doctor_id') || '');
  const [date, setDate] = useState(ymd(new Date()));
  const [slots, setSlots] = useState(null);
  const [slotMessage, setSlotMessage] = useState('');
  const [time, setTime] = useState('');
  const [reason, setReason] = useState('');
  const [notes, setNotes] = useState('');

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState(null);
  const [booked, setBooked] = useState(null);

  // Preselected patient
  useEffect(() => {
    const id = query.get('patient_id');
    if (!id) return;
    api.get(`/patients/${id}`)
      .then(({ data }) => setPatient((data && data.data) || data))
      .catch(() => setError('That patient could not be loaded. Search for them below.'));
  }, [query]);

  // Doctors with today's load, least busy first
  useEffect(() => {
    api.get('/dashboard/opd')
      .then(({ data }) => setDoctors((data && data.doctors) || []))
      .catch(() => setError('Could not load the list of doctors.'));
  }, []);

  // Patient search (registered patients)
  useEffect(() => {
    if (patient || search.trim().length < 2) {
      setMatches([]);
      return undefined;
    }
    const id = setTimeout(() => {
      setSearching(true);
      api.get('/patients', { params: { search: search.trim(), per_page: 8, page: 1 } })
        .then(({ data }) => {
          const body = (data && data.data) || data || {};
          setMatches((body.patients && (body.patients.items || body.patients)) || []);
        })
        .catch(() => setMatches([]))
        .finally(() => setSearching(false));
    }, 300);
    return () => clearTimeout(id);
  }, [search, patient]);

  // Free slots for the chosen doctor and day
  useEffect(() => {
    setTime('');
    if (!doctorId || !date) {
      setSlots(null);
      return;
    }
    setSlots(null);
    let alive = true;
    api.get('/appointments/availability', { doctor_id: doctorId, date })
      .then(({ data }) => {
        if (!alive) return;
        let free = (data && data.available_slots) || [];
        setSlotMessage((data && data.message) || '');
        // Today: only times still ahead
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
  }, [doctorId, date]);

  const doctor = doctors.find((d) => String(d.ID) === String(doctorId));

  const submit = async (e) => {
    e.preventDefault();
    if (!patient || !doctorId || !date || !time || !reason.trim()) {
      setError('Choose the patient, doctor, date and time, and give a reason for the visit.');
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const { data } = await api.post('/appointments', {
        patient_id: Number(patient.ID),
        doctor_id: Number(doctorId),
        appointment_date: date,
        appointment_time: String(time).slice(0, 5),
        reason: reason.trim(),
        notes: notes.trim(),
      });
      setBooked({ id: data && data.data && data.data.ID, patient: fullName(patient), doctor: doctor ? doctor.name : '', date, time, email: data && data.data && data.data.patient_email, fee: data && data.data && data.data.consultation_fee });
    } catch (err) {
      setError((err.response && err.response.data && err.response.data.message) || 'The appointment could not be booked. Please try again.');
    } finally {
      setSubmitting(false);
    }
  };

  const bookAnother = () => {
    setBooked(null);
    setPatient(null);
    setSearch('');
    setTime('');
    setReason('');
    setNotes('');
    navigate('/appointments/new', { replace: true });
  };

  if (booked) {
    return (
      <div className="max-w-2xl mx-auto space-y-4">
        <Card>
          <div className="text-center py-4">
            <div className="mx-auto mb-3 flex size-12 items-center justify-center rounded-full bg-green-100 text-green-700">
              <svg xmlns="http://www.w3.org/2000/svg" className="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 13l4 4L19 7" /></svg>
            </div>
            <h1 className="text-xl font-bold">Appointment booked</h1>
            <p className="mt-2 text-gray-700">
              {booked.patient} will see Dr. {booked.doctor} on {new Date(`${booked.date}T00:00`).toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' })} at {time12(booked.time)}.
            </p>
            <p className="mt-1 text-sm text-gray-500">Dr. {booked.doctor} has been notified.</p>
            <p className="mt-1 text-sm text-gray-500">
              {booked.email === 'sent'
                ? `A confirmation email with the booking details was sent to ${booked.patient}.`
                : booked.email === 'no_email'
                  ? `${booked.patient} has no email address on file, so no confirmation email was sent. Please give them the date and time.`
                  : 'The confirmation email could not be sent. Please give the patient the date and time.'}
            </p>
            {booked.fee > 0 && (
              <p className="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm font-medium text-amber-900">
                Send {booked.patient} to the cashier to pay the consultation fee of ₦{Number(booked.fee).toLocaleString('en-NG', { minimumFractionDigits: 2 })}.
              </p>
            )}
            <div className="mt-5 flex flex-col sm:flex-row justify-center gap-2">
              <Button variant="primary" onClick={bookAnother}>Book another patient</Button>
              <Link to="/"><Button variant="secondary" className="w-full">Back to OPD</Button></Link>
              {booked.id && <Link to={`/appointments/${booked.id}`}><Button variant="outline" className="w-full">View appointment</Button></Link>}
            </div>
          </div>
        </Card>
      </div>
    );
  }

  return (
    <div className="max-w-3xl mx-auto space-y-6">
      <div className="bg-gradient-to-r from-blue-600 to-purple-600 rounded-lg p-4 md:p-6 text-white">
        <h1 className="text-2xl md:text-3xl font-bold">Book an Appointment</h1>
        <p className="text-blue-100 mt-2">Assign a registered patient to a doctor. The doctor is notified straight away.</p>
      </div>

      {justRegistered && patient && (
        <div className="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">
          {fullName(patient)} has been registered. Book them in with a doctor below.
        </div>
      )}
      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <form onSubmit={submit} className="space-y-6">
        <Card title="1. Patient">
          {patient ? (
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="min-w-0">
                <p className="font-medium">{fullName(patient)}</p>
                <p className="text-sm text-gray-500">#{patient.ID}{patient.phone ? ` · ${patient.phone}` : ''}{patient.gender ? ` · ${patient.gender}` : ''}{patient.age ? ` · ${patient.age}y` : ''}</p>
              </div>
              <Button type="button" variant="secondary" onClick={() => { setPatient(null); navigate('/appointments/new', { replace: true }); }}>Change</Button>
            </div>
          ) : (
            <div>
              <label htmlFor="opd-patient" className="block text-sm font-medium text-gray-700 mb-1">Find a registered patient</label>
              <input id="opd-patient" type="search" className={inputClass} placeholder="Name, phone or patient number" value={search} onChange={(e) => setSearch(e.target.value)} autoComplete="off" />
              {searching && <p className="mt-2 text-sm text-gray-500">Searching…</p>}
              {matches.length > 0 && (
                <ul className="mt-2 divide-y divide-gray-100 rounded-md border border-gray-200">
                  {matches.map((p) => (
                    <li key={p.ID}>
                      <button type="button" onClick={() => setPatient(p)} className="w-full min-h-11 px-3 py-2 text-left hover:bg-gray-50">
                        <span className="font-medium">{fullName(p)}</span>
                        <span className="ml-2 text-sm text-gray-500">#{p.ID}{p.phone ? ` · ${p.phone}` : ''}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              {!searching && search.trim().length >= 2 && matches.length === 0 && (
                <p className="mt-2 text-sm text-gray-500">No patient found. <Link to="/patients/new" className="text-blue-600 hover:underline">Register a new patient</Link>.</p>
              )}
            </div>
          )}
        </Card>

        <Card title="2. Doctor, date and time">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="sm:col-span-2">
              <label htmlFor="opd-doctor" className="block text-sm font-medium text-gray-700 mb-1">Doctor</label>
              <DoctorPicker id="opd-doctor" doctors={doctors} value={doctorId} onChange={(id) => { setDoctorId(id); setTime(''); }} />
              <p className="mt-1 text-xs text-gray-500">Search by name or specialty. Available doctors with the fewest patients today are listed first.</p>
              {doctor && doctor.doctor_away && (
                <p className="mt-2 rounded-md border border-amber-200 bg-amber-50 p-2 text-sm text-amber-900">
                  Dr. {doctor.name} has set their status to Away{doctor.doctor_presence && doctor.doctor_presence.note ? `: ${doctor.doctor_presence.note}` : ''}. You can still book a later time.
                </p>
              )}
            </div>
            <div>
              <label htmlFor="opd-date" className="block text-sm font-medium text-gray-700 mb-1">Date</label>
              <input id="opd-date" type="date" className={inputClass} value={date} min={ymd(new Date())} onChange={(e) => setDate(e.target.value)} />
            </div>
          </div>

          <div className="mt-4">
            <p className="block text-sm font-medium text-gray-700 mb-2">Time</p>
            {!doctorId ? (
              <p className="text-sm text-gray-500">Choose a doctor to see free times.</p>
            ) : slots === null ? (
              <p className="text-sm text-gray-500">Loading free times…</p>
            ) : slots.length === 0 ? (
              <p className="text-sm text-gray-500">{slotMessage || 'No free times on this day.'} Try another day or doctor.</p>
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
        </Card>

        <Card title="3. Reason for the visit">
          <label htmlFor="opd-reason" className="block text-sm font-medium text-gray-700 mb-1">Reason (required)</label>
          <input id="opd-reason" className={inputClass} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Fever for three days" maxLength={255} />
          <label htmlFor="opd-notes" className="block text-sm font-medium text-gray-700 mt-4 mb-1">Notes for the doctor</label>
          <textarea id="opd-notes" rows={3} className={inputClass} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Vitals taken, referral, HMO details…" />
        </Card>

        <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
          <Link to="/"><Button type="button" variant="secondary" className="w-full">Cancel</Button></Link>
          <Button type="submit" variant="primary" disabled={submitting}>{submitting ? 'Booking…' : 'Book appointment'}</Button>
        </div>
      </form>
    </div>
  );
};

export default OpdBookAppointment;
