import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../services/apiService';
import { formatDateTime, STATUS_LABELS, OUTSTANDING, FLAG_STYLES, resultParameters } from '../utils/labUtils';

const RESULTED = ['completed', 'verified'];

const statusBadge = (lab) => {
  if (lab.status === 'cancelled') return { label: 'Cancelled', className: 'bg-gray-100 text-gray-600' };
  if (OUTSTANDING.includes(lab.status)) return { label: STATUS_LABELS[lab.status] || lab.status, className: 'bg-yellow-100 text-yellow-800' };
  if (Number(lab.is_critical)) return { label: 'Critical', className: 'bg-red-600 text-white' };
  if (Number(lab.is_abnormal)) return { label: 'Abnormal', className: 'bg-orange-100 text-orange-800' };
  return { label: 'Normal', className: 'bg-green-100 text-green-800' };
};

/**
 * Every lab request for one patient, newest first, with the results inline.
 * The API decides what the viewer may see (doctors: patients booked with them).
 */
const PatientLabReports = ({ patientId }) => {
  const [labs, setLabs] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    let alive = true;
    setLabs(null);
    setError(null);
    api.get('/lab-investigations', { patient_id: patientId, per_page: 100 })
      .then(({ data }) => alive && setLabs((data && data.data) || []))
      .catch(() => alive && setError('Could not load this patient\'s lab reports.'));
    return () => { alive = false; };
  }, [patientId]);

  if (error) return <p className="py-6 text-center text-red-600">{error}</p>;
  if (!labs) {
    return (
      <div className="py-8 text-center">
        <div className="animate-spin rounded-full h-8 w-8 border-t-2 border-b-2 border-blue-500 mx-auto"></div>
        <p className="mt-2 text-gray-600">Loading lab reports...</p>
      </div>
    );
  }
  if (!labs.length) return <p className="py-8 text-center text-gray-500">No lab tests have been requested for this patient.</p>;

  return (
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
  );
};

export default PatientLabReports;
