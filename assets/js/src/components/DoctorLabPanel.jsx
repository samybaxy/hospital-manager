import React from 'react';
import { Link } from 'react-router-dom';
import Card from './Card';
import Button from './Button';
import { formatDateTime } from '../utils/labUtils';

const Stat = ({ value, label, tone = 'text-gray-900' }) => (
  <div className="bg-white p-3 rounded shadow-sm text-center min-w-0">
    <span className={`block text-lg sm:text-xl font-bold truncate ${tone}`}>{value}</span>
    <span className="block text-xs text-gray-500">{label}</span>
  </div>
);

const resultFlag = (item) => {
  if (item.is_critical) return { label: 'Critical', className: 'bg-red-600 text-white' };
  if (item.is_abnormal) return { label: 'Abnormal', className: 'bg-orange-100 text-orange-800' };
  return { label: 'Normal', className: 'bg-green-100 text-green-800' };
};

/**
 * The doctor's lab follow-up: results that came back for their requests in the last
 * few days (critical and abnormal first), and how many requests are still waiting.
 */
const DoctorLabPanel = ({ summary, loading }) => {
  const recent = summary ? summary.recent_results : null;
  const items = recent ? recent.items : [];

  return (
    <Card title="Lab Results to Review">
      {loading ? (
        <div className="flex justify-center p-6">
          <div className="animate-spin rounded-full h-8 w-8 border-t-2 border-b-2 border-blue-500"></div>
        </div>
      ) : !summary ? (
        <p className="text-gray-500 py-6 text-center">Your lab summary is not available.</p>
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-3 gap-2">
            <Stat value={summary.lab_requests.outstanding} label="Awaiting results" />
            <Stat value={recent.count} label={`Results, last ${recent.days} days`} />
            <Stat
              value={recent.abnormal}
              label="Abnormal"
              tone={recent.critical > 0 ? 'text-red-600' : recent.abnormal > 0 ? 'text-orange-600' : 'text-gray-900'}
            />
          </div>

          {recent.critical > 0 && (
            <p className="rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800">
              {recent.critical} {recent.critical === 1 ? 'result has' : 'results have'} critical values. Review {recent.critical === 1 ? 'it' : 'them'} first.
            </p>
          )}

          {items.length ? (
            <ul className="divide-y divide-gray-100">
              {items.map((item) => {
                const flag = resultFlag(item);
                return (
                  <li key={item.ID}>
                    <Link
                      to={`/lab-investigations?mine=1&view=${item.ID}`}
                      className="flex items-center justify-between gap-3 py-3 min-h-11 hover:bg-gray-50 rounded"
                    >
                      <div className="min-w-0">
                        <p className="font-medium truncate" title={item.patient_name}>{item.patient_name || 'Unknown patient'}</p>
                        <p className="text-sm text-gray-600 truncate" title={item.test_type}>{item.test_type}</p>
                        <p className="text-xs text-gray-400">{formatDateTime(item.results_at)}</p>
                      </div>
                      <span className={`shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold ${flag.className}`}>{flag.label}</span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          ) : (
            <p className="text-gray-500 text-sm text-center py-4">No results in the last {recent.days} days.</p>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <Link to="/lab-investigations?mine=1">
              <Button variant="outline" className="w-full text-sm justify-center min-h-11">All my lab requests</Button>
            </Link>
            <Link to="/appointments?status=completed">
              <Button variant="secondary" className="w-full text-sm justify-center min-h-11">My consultations</Button>
            </Link>
          </div>
        </div>
      )}
    </Card>
  );
};

export default DoctorLabPanel;
