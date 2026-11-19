import React, { useEffect, useState } from 'react';
import laboratoryService from '../services/laboratoryService';
import { formatDateTime, STATUS_LABELS, priorityInfo, resultParameters } from '../utils/labUtils';

const FIELD_LABELS = {
  test_type: 'Test',
  sample_type: 'Sample',
  provisional_diagnosis: 'Provisional diagnosis',
  priority: 'Priority',
  request_notes: 'Clinical notes',
  lab_notes: 'Lab notes',
  status: 'Status',
  doctor_id: 'Requesting doctor',
  lab_tech_id: 'Lab technician',
  test_results: 'Results',
};

const show = (field, value) => {
  if (value === null || value === undefined || value === '') return '(none)';
  if (field === 'priority') return priorityInfo(value).label;
  if (field === 'status') return STATUS_LABELS[value] || value;
  if (field === 'test_results') {
    return resultParameters(value).map((p) => `${p.name} ${p.value}${p.unit ? ` ${p.unit}` : ''}${p.flag && p.flag !== 'N' ? ` (${p.flag})` : ''}`).join(', ') || '(none)';
  }
  return String(value);
};

/** Who changed what on a lab request, newest first. */
const LabRequestHistory = ({ investigationId, refreshKey = 0 }) => {
  const [entries, setEntries] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    let alive = true;
    setEntries(null);
    laboratoryService.getHistory(investigationId)
      .then((data) => alive && setEntries(data))
      .catch(() => alive && setError('Could not load the history.'));
    return () => { alive = false; };
  }, [investigationId, refreshKey]);

  if (error) return <p className="text-sm text-red-600">{error}</p>;
  if (!entries) return <p className="text-sm text-gray-500">Loading history…</p>;
  if (!entries.length) return <p className="text-sm text-gray-500">No changes recorded.</p>;

  return (
    <ol className="space-y-3">
      {entries.map((entry) => {
        const changes = Object.entries(entry.changes || {});
        return (
          <li key={entry.ID} className="border-l-2 border-gray-300 pl-3">
            <p className="text-sm text-gray-900">
              <span className="font-medium">{entry.user_name}</span> · {entry.description.toLowerCase()}
            </p>
            <p className="text-xs text-gray-500">{formatDateTime(entry.created_at)}</p>
            {changes.length > 0 && (
              <ul className="mt-1 space-y-0.5 text-sm">
                {changes.map(([field, change]) => (
                  <li key={field} className="text-gray-700">
                    <span className="text-gray-500">{FIELD_LABELS[field] || field}:</span>{' '}
                    <span className="line-through text-gray-400">{show(field, change.from)}</span>{' → '}
                    <span>{show(field, change.to)}</span>
                  </li>
                ))}
              </ul>
            )}
            {!changes.length && entry.new_status && entry.old_status !== entry.new_status && (
              <p className="mt-1 text-sm text-gray-700">{STATUS_LABELS[entry.old_status] || entry.old_status} → {STATUS_LABELS[entry.new_status] || entry.new_status}</p>
            )}
            {entry.reason && <p className="mt-1 text-sm text-gray-600 italic">Reason: {entry.reason}</p>}
          </li>
        );
      })}
    </ol>
  );
};

export default LabRequestHistory;
