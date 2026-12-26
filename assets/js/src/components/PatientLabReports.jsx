import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../services/apiService';
import Button from './Button';
import Modal from './Modal';
import LabRequestForm from './LabRequestForm';
import laboratoryService from '../services/laboratoryService';
import { useUserAccess } from '../hooks/useUserAccess';
import { formatDateTime, STATUS_LABELS, OUTSTANDING, FLAG_STYLES, resultParameters } from '../utils/labUtils';

const RESULTED = ['completed', 'verified'];

const statusBadge = (lab) => {
  if (lab.status === 'cancelled') return { label: 'Cancelled', className: 'bg-gray-100 text-gray-600' };
  if (OUTSTANDING.includes(lab.status)) return { label: STATUS_LABELS[lab.status] || lab.status, className: 'bg-yellow-100 text-yellow-800' };
  if (Number(lab.is_critical)) return { label: 'Critical', className: 'bg-red-600 text-white' };
  if (Number(lab.is_abnormal)) return { label: 'Abnormal', className: 'bg-orange-100 text-orange-800' };
  return { label: 'Normal', className: 'bg-green-100 text-green-800' };
};

const visitLabel = (v) => {
  const when = [v.date, v.time ? String(v.time).slice(0, 5) : ''].filter(Boolean).join(' ');
  const dx = v.diagnosis ? ` · ${String(v.diagnosis).slice(0, 60)}` : '';
  return `Visit #${v.ID}${when ? ` of ${when}` : ''}${dx}`;
};

/**
 * Ask the lab for tests from the patient's Lab Reports tab. A request belongs to a
 * visit, so the doctor picks one (their latest is chosen); with no visit yet they
 * are sent to Record Consultation, where tests can be ordered too.
 */
const RequestLabTestsModal = ({ patientId, isOpen, onClose, onSent }) => {
  const { hasAccess, getDoctorId } = useUserAccess();
  const ownOnly = hasAccess('own_lab_requests_only');
  const myDoctorId = getDoctorId();
  const [visits, setVisits] = useState(null);
  const [visitId, setVisitId] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState(null);

  useEffect(() => {
    if (!isOpen) return undefined;
    let alive = true;
    setVisits(null);
    setError(null);
    api.get(`/patients/${patientId}/visitations`)
      .then(({ data }) => {
        if (!alive) return;
        let list = (data && (Array.isArray(data.data) ? data.data : Array.isArray(data) ? data : data.data && data.data.items)) || [];
        if (ownOnly && myDoctorId) list = list.filter((v) => String(v.doctor_id) === String(myDoctorId));
        list = [...list].sort((a, b) => `${b.date} ${b.time || ''}`.localeCompare(`${a.date} ${a.time || ''}`));
        setVisits(list);
        setVisitId(list.length ? String(list[0].ID) : '');
      })
      .catch(() => alive && setError('Could not load this patient\'s visits.'));
    return () => { alive = false; };
  }, [isOpen, patientId, ownOnly, myDoctorId]);

  const submit = async (payload) => {
    setSending(true);
    setError(null);
    try {
      const response = await laboratoryService.createInvestigation({ ...payload, visitation_id: Number(visitId) });
      onSent((response && response.message) || 'Lab request sent to the lab');
    } catch (err) {
      setError((err.response && err.response.data && err.response.data.message) || 'Could not send the request to the lab');
    } finally {
      setSending(false);
    }
  };

  return (
    <Modal isOpen={isOpen} onClose={onClose} title="Request lab tests" size="xl">
      {error && <div className="mb-4 rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800" role="alert">{error}</div>}
      {!visits ? (
        !error && <p className="py-6 text-center text-gray-500">Loading visits…</p>
      ) : visits.length === 0 ? (
        <div className="py-4 text-center space-y-3">
          <p className="text-sm text-gray-600">
            Lab tests are requested as part of a consultation, and {ownOnly ? 'you have not recorded one' : 'none has been recorded'} for this patient yet.
          </p>
          {hasAccess('add_visitation') && (
            <Link to={`/visitations/new/${patientId}`} onClick={onClose}>
              <Button variant="primary">Record a consultation and order tests</Button>
            </Link>
          )}
        </div>
      ) : (
        <div className="space-y-5">
          <div>
            <label htmlFor="lab-visit" className="block text-sm font-semibold text-gray-900 mb-1">For which consultation?</label>
            <select
              id="lab-visit"
              className="w-full min-h-11 px-3 py-2 border border-gray-300 rounded-md text-base sm:text-sm"
              value={visitId}
              onChange={(e) => setVisitId(e.target.value)}
            >
              {visits.map((v) => <option key={v.ID} value={v.ID}>{visitLabel(v)}</option>)}
            </select>
            <p className="mt-1 text-xs text-gray-500">Your most recent consultation is chosen. The lab is notified as soon as you send.</p>
          </div>
          <LabRequestForm key={visitId} visitationId={Number(visitId)} onSubmit={submit} onCancel={onClose} loading={sending} />
        </div>
      )}
    </Modal>
  );
};

/**
 * Every lab request for one patient, newest first, with the results inline.
 * The API decides what the viewer may see (doctors: patients booked with them).
 * Doctors can request more tests from here; the list refreshes when results arrive.
 */
const PatientLabReports = ({ patientId }) => {
  const { hasAccess } = useUserAccess();
  const canRequest = hasAccess('request_lab_investigations');
  const [labs, setLabs] = useState(null);
  const [error, setError] = useState(null);
  const [requesting, setRequesting] = useState(false);
  const [sent, setSent] = useState(null);

  const load = useCallback((quiet = false) => {
    if (!quiet) {
      setLabs(null);
      setError(null);
    }
    return api.get('/lab-investigations', { patient_id: patientId, per_page: 100 })
      .then(({ data }) => setLabs((data && data.data) || []))
      .catch(() => !quiet && setError('Could not load this patient\'s lab reports.'));
  }, [patientId]);

  useEffect(() => { load(); }, [load]);

  // New notifications (e.g. results from the lab) refresh the list in place
  useEffect(() => {
    const refresh = () => load(true);
    window.addEventListener('hm:new-notifications', refresh);
    return () => window.removeEventListener('hm:new-notifications', refresh);
  }, [load]);

  const header = (
    <>
      {canRequest && (
        <div className="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-gray-100">
          <p className="text-sm text-gray-600">Results appear here as soon as the lab reports them.</p>
          <Button variant="primary" onClick={() => { setSent(null); setRequesting(true); }}>+ Request lab tests</Button>
        </div>
      )}
      {sent && (
        <div className="mt-3 rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800" role="status">
          {sent}. The lab has been notified.
        </div>
      )}
      {canRequest && (
        <RequestLabTestsModal
          patientId={patientId}
          isOpen={requesting}
          onClose={() => setRequesting(false)}
          onSent={(message) => { setRequesting(false); setSent(message); load(true); }}
        />
      )}
    </>
  );

  if (error) return <>{header}<p className="py-6 text-center text-red-600">{error}</p></>;
  if (!labs) {
    return (
      <>
        {header}
        <div className="py-8 text-center">
          <div className="animate-spin rounded-full h-8 w-8 border-t-2 border-b-2 border-blue-500 mx-auto"></div>
          <p className="mt-2 text-gray-600">Loading lab reports...</p>
        </div>
      </>
    );
  }
  if (!labs.length) return <>{header}<p className="py-8 text-center text-gray-500">No lab tests have been requested for this patient.</p></>;

  return (
    <>
    {header}
    <ul className="divide-y divide-gray-100">
      {labs.map((lab) => {
        const badge = statusBadge(lab);
        const params = RESULTED.includes(lab.status) ? resultParameters(lab.test_results) : [];
        const doctor = [lab.doctor_first_name, lab.doctor_last_name].filter(Boolean).join(' ');
        return (
          <li key={lab.ID} className="py-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div className="min-w-0">
                <p className="font-medium break-words">{lab.test_type}</p>
                <p className="text-xs text-gray-500">
                  Requested {formatDateTime(lab.created_at)}{doctor ? ` by Dr. ${doctor}` : ''}
                  {RESULTED.includes(lab.status) && lab.results_at ? ` · Reported ${formatDateTime(lab.results_at)}` : ''}
                </p>
                {lab.provisional_diagnosis && (
                  <p className="text-xs text-gray-500 break-words">Provisional diagnosis: {lab.provisional_diagnosis}</p>
                )}
              </div>
              <span className={`shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold ${badge.className}`}>{badge.label}</span>
            </div>

            {params.length > 0 && (
              <div className="mt-2 overflow-x-auto">
                <table className="min-w-full text-sm">
                  <tbody className="divide-y divide-gray-100">
                    {params.map((p, i) => {
                      const flagged = p.flag && p.flag !== 'N';
                      return (
                        <tr key={`${p.name}-${i}`}>
                          <td className="py-1 pr-3 text-gray-600">{p.name}</td>
                          <td className={`py-1 pr-3 font-medium ${flagged ? 'text-red-700' : 'text-gray-900'}`}>
                            {p.value}{p.unit ? ` ${p.unit}` : ''}
                          </td>
                          <td className="py-1">
                            {flagged && (
                              <span className={`px-1.5 py-0.5 rounded text-xs font-semibold ${FLAG_STYLES[p.flag] || 'bg-orange-100 text-orange-800'}`}>
                                {p.flag}
                              </span>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
            {lab.lab_notes && RESULTED.includes(lab.status) && (
              <p className="mt-2 text-sm text-gray-700 whitespace-pre-wrap break-words">Lab notes: {lab.lab_notes}</p>
            )}

            <Link
              to={`/lab-investigations?view=${lab.ID}`}
              className="inline-flex items-center min-h-11 text-sm font-medium text-blue-600 hover:text-blue-800"
            >
              Open full report →
            </Link>
          </li>
        );
      })}
    </ul>
    </>
  );
};

export default PatientLabReports;
