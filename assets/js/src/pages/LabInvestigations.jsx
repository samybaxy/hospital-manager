import React, { useState, useEffect, useCallback, useMemo, useRef } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import Card from '../components/Card';
import Button from '../components/Button';
import Modal from '../components/Modal';
import StatusMessage from '../components/StatusMessage';
import laboratoryService from '../services/laboratoryService';
import { api } from '../services/apiService';
import AddLabInvestigation from '../components/AddLabInvestigation';
import EditLabInvestigation from '../components/EditLabInvestigation';
import LabRequestHistory from '../components/LabRequestHistory';
import { useUserAccess } from '../hooks/useUserAccess';
import ResponsiveTable from '../components/ResponsiveTable';
import {
  DATE_PRESETS, PRIORITIES, STATUS_LABELS, OUTSTANDING, presetRange, dateFieldFor,
  priorityInfo, patientSummary, waitingFor, formatDateTime,
} from '../utils/labUtils';

const referenceRangeStyles = `
  .bg-blue-25 { background-color: #f0f9ff; }
  .bg-orange-25 { background-color: #fffbeb; }
  .bg-red-25 { background-color: #fef2f2; }
`;
if (typeof document !== 'undefined') {
  const style = document.createElement('style');
  style.textContent = referenceRangeStyles;
  document.head.appendChild(style);
}

const getStatusBadgeColor = (status) => {
  const colors = {
    requested: 'bg-blue-100 text-blue-800',
    sample_collected: 'bg-orange-100 text-orange-800',
    in_progress: 'bg-yellow-100 text-yellow-800',
    completed: 'bg-green-100 text-green-800',
    verified: 'bg-purple-100 text-purple-800',
    cancelled: 'bg-red-100 text-red-800',
  };
  return colors[status] || 'bg-gray-100 text-gray-800';
};

const formatDate = (dateString) => formatDateTime(dateString);

const selectClass =
  'block w-full pl-3 pr-8 py-2 border border-gray-300 rounded-md bg-white text-base sm:text-sm focus:outline-none focus:ring-primary-500 focus:border-primary-500';

const actionClass = (tone) => ({
  blue: 'border-blue-300 text-blue-700 bg-blue-50 hover:bg-blue-100',
  green: 'border-green-300 text-green-700 bg-green-50 hover:bg-green-100',
  indigo: 'border-indigo-300 text-indigo-700 bg-indigo-50 hover:bg-indigo-100',
  orange: 'border-orange-300 text-orange-700 bg-orange-50 hover:bg-orange-100',
  red: 'border-red-300 text-red-700 bg-red-50 hover:bg-red-100',
}[tone] + ' inline-flex items-center justify-center min-h-11 sm:min-h-0 px-2.5 py-1.5 border text-xs font-medium rounded focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-primary-500');

/** Lab status steps and what the lab may move a request to next. */
const NEXT_STATUSES = {
  requested: ['sample_collected', 'in_progress', 'cancelled'],
  sample_collected: ['in_progress', 'requested', 'cancelled'],
  in_progress: ['sample_collected', 'cancelled'],
  completed: ['verified'],
  verified: ['completed'],
  cancelled: ['requested'],
};

const LabInvestigations = () => {
  const location = useLocation();
  const navigate = useNavigate();
  const { isPatient, hasAccess, canChangeLabRequest, getDoctorId, loading: accessLoading } = useUserAccess();

  const userIsPatient = isPatient();
  const isLab = hasAccess('update_lab_status');            // lab technicians and administrators
  const canEnterResults = hasAccess('edit_lab_results');
  const seesPatientRecords = hasAccess('lab_patient_details');
  const ownRequestsOnly = hasAccess('own_lab_requests_only'); // doctors
  const doctorId = getDoctorId();

  const [investigations, setInvestigations] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [currentPage, setCurrentPage] = useState(1);
  const [totalPages, setTotalPages] = useState(1);
  const [totalRecords, setTotalRecords] = useState(0);
  const [perPage, setPerPage] = useState(25);

  // Filters. The lab starts on its outstanding work; others on everything.
  const [searchTerm, setSearchTerm] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState(null);
  const [priorityFilter, setPriorityFilter] = useState('');
  const [datePreset, setDatePreset] = useState('any');
  const [customFrom, setCustomFrom] = useState('');
  const [customTo, setCustomTo] = useState('');
  // ?mine=1 (from the doctor's dashboard) opens the list on the doctor's own requests
  const [mineOnly, setMineOnly] = useState(() => new URLSearchParams(location.search).get('mine') === '1');

  const [selectedInvestigation, setSelectedInvestigation] = useState(null);
  const [showModal, setShowModal] = useState(false);
  const [modalType, setModalType] = useState('view'); // view | results | status | cancel
  const [updateLoading, setUpdateLoading] = useState(false);
  const [actionError, setActionError] = useState(null);
  const [showAddModal, setShowAddModal] = useState(false);
  const [editMode, setEditMode] = useState(null); // 'request' | 'results' | null
  const [historyKey, setHistoryKey] = useState(0);
  const [statusMessage, setStatusMessage] = useState({ message: '', type: '', show: false });
  const [visitationId, setVisitationId] = useState(null);

  // Default status once we know who is looking
  useEffect(() => {
    if (statusFilter === null && !accessLoading) {
      setStatusFilter(isLab ? 'outstanding' : 'all');
    }
  }, [accessLoading, isLab, statusFilter]);

  useEffect(() => {
    const id = setTimeout(() => setDebouncedSearch(searchTerm.trim()), 300);
    return () => clearTimeout(id);
  }, [searchTerm]);

  const range = useMemo(() => {
    if (datePreset === 'custom') return { from: customFrom, to: customTo };
    return presetRange(datePreset);
  }, [datePreset, customFrom, customTo]);

  const showStatusMessage = (message, type = 'success') => setStatusMessage({ message, type, show: true });

  // Requests that arrived while the page was open get a "New" badge: anything with
  // an ID above the newest one when the page opened (wherever it sorts)
  const [baselineId, setBaselineId] = useState(null);

  const fetchInvestigations = useCallback(async (page = 1, quiet = false) => {
    if (statusFilter === null) return;
    try {
      if (!quiet) setLoading(true);
      const params = { page, per_page: perPage };
      if (debouncedSearch) params.search = debouncedSearch;
      if (statusFilter && statusFilter !== 'all') params.status = statusFilter;
      if (priorityFilter) params.priority = priorityFilter;
      if (range.from) params.date_from = range.from;
      if (range.to) params.date_to = range.to;
      if (mineOnly && doctorId) params.doctor_id = doctorId;

      const { data: payload } = await api.get('/lab-investigations', params);
      const rows = (payload && payload.data) || [];
      const latest = Number((payload && payload.latest_id) || 0);
      setBaselineId((prev) => (prev === null ? latest : prev));
      setInvestigations(rows);
      const pagination = (payload && payload.pagination) || {};
      setTotalPages(pagination.total_pages || 1);
      setTotalRecords(pagination.total || 0);
      setCurrentPage(pagination.current_page || page);
      setError(null);
    } catch (err) {
      setError(err.response?.data?.message || err.message || 'Failed to fetch investigations');
      setInvestigations([]);
    } finally {
      setLoading(false);
    }
  }, [statusFilter, priorityFilter, range.from, range.to, debouncedSearch, perPage, mineOnly, doctorId]);

  useEffect(() => {
    fetchInvestigations(1);
  }, [fetchInvestigations]);

  // Live: a new notification (e.g. a doctor's request reaching the lab) refreshes the
  // list in place, and so does a quiet check every 30 seconds
  const pageRef = useRef(1);
  pageRef.current = currentPage;
  useEffect(() => {
    const refresh = () => fetchInvestigations(pageRef.current, true);
    window.addEventListener('hm:new-notifications', refresh);
    const id = setInterval(() => document.visibilityState === 'visible' && refresh(), 30000);
    return () => {
      window.removeEventListener('hm:new-notifications', refresh);
      clearInterval(id);
    };
  }, [fetchInvestigations]);

  // ?action=add&visitation_id=… (from a visit) and ?view=ID (from a notification)
  useEffect(() => {
    const params = new URLSearchParams(location.search);
    if (params.get('mine') === '1') setMineOnly(true);
    if (params.get('action') === 'add' && params.get('visitation_id')) {
      setVisitationId(params.get('visitation_id'));
      setShowAddModal(true);
      navigate('/lab-investigations', { replace: true });
    } else if (params.get('view')) {
      const id = params.get('view');
      navigate(params.get('mine') === '1' ? '/lab-investigations?mine=1' : '/lab-investigations', { replace: true });
      laboratoryService.getInvestigation(id)
        .then((lab) => lab && openModal(lab, 'view'))
        .catch(() => showStatusMessage('That lab request could not be opened. It may have been removed.', 'error'));
    }
  }, [location.search, navigate]); // eslint-disable-line react-hooks/exhaustive-deps

  const openModal = (investigation, type = 'view') => {
    setSelectedInvestigation(investigation);
    setModalType(type);
    setActionError(null);
    setShowModal(true);
  };

  const closeModal = () => {
    setShowModal(false);
    setSelectedInvestigation(null);
    setModalType('view');
    setActionError(null);
  };

  const openEdit = (investigation, mode) => {
    setShowModal(false);
    setSelectedInvestigation(investigation);
    setEditMode(mode);
  };

  const closeEdit = () => {
    setEditMode(null);
    setSelectedInvestigation(null);
  };

  const afterChange = (message) => {
    fetchInvestigations(currentPage);
    setHistoryKey((k) => k + 1);
    if (message) showStatusMessage(message, 'success');
  };

  const handleStatusChange = async (investigation, status, extra = {}) => {
    try {
      setUpdateLoading(true);
      setActionError(null);
      await laboratoryService.updateStatus(investigation.ID, status, extra);
      closeModal();
      afterChange(status === 'cancelled' ? 'Request cancelled.' : `Marked as ${STATUS_LABELS[status].toLowerCase()}.`);
    } catch (err) {
      setActionError(err.response?.data?.message || err.message || 'Could not update the status');
    } finally {
      setUpdateLoading(false);
    }
  };

  const columns = useMemo(() => [
    ...(userIsPatient ? [] : [{
      accessorKey: 'patient_name',
      header: 'Patient',
      cell: ({ row }) => {
        const lab = row.original;
        const name = lab.patient_name || 'Unknown patient';
        return (
          <div className="min-w-0">
            <div className="text-sm font-medium text-gray-900 truncate">{name}</div>
            <div className="text-xs text-gray-500">{[patientSummary(lab), `#${lab.ID}`].filter(Boolean).join(' · ')}</div>
          </div>
        );
      },
      meta: { cardLabel: 'Patient' },
      size: 190,
    }]),
    {
      accessorKey: 'test_type',
      header: 'Test',
      cell: ({ row }) => (
        <div className="min-w-0">
          <div className="text-sm font-medium text-gray-900 truncate">{row.original.test_type || 'N/A'}</div>
          {row.original.sample_type && <div className="text-xs text-gray-500">{row.original.sample_type}</div>}
        </div>
      ),
      meta: { cardLabel: 'Test' },
      size: 170,
    },
    ...(userIsPatient ? [] : [{
      accessorKey: 'provisional_diagnosis',
      header: 'Provisional diagnosis',
      cell: ({ getValue }) => (
        <div className="text-sm text-gray-700 line-clamp-2 max-w-[12rem] whitespace-normal" title={getValue() || ''}>{getValue() || '—'}</div>
      ),
      meta: { hideOnMobile: false, hideOnTablet: true, cardLabel: 'Diagnosis' },
      size: 200,
    }]),
    {
      accessorKey: 'priority',
      header: 'Priority',
      cell: ({ row }) => {
        const lab = row.original;
        const p = priorityInfo(lab.priority);
        return (
          <div className="flex flex-wrap gap-1">
            <span className={`px-2 py-0.5 text-xs font-semibold rounded-full ${p.badge}`}>{p.label}</span>
            {Number(lab.is_critical) === 1 && <span className="px-2 py-0.5 text-xs font-semibold rounded-full bg-red-100 text-red-800">Critical</span>}
            {Number(lab.is_critical) !== 1 && Number(lab.is_abnormal) === 1 && <span className="px-2 py-0.5 text-xs font-semibold rounded-full bg-orange-100 text-orange-800">Abnormal</span>}
          </div>
        );
      },
      meta: { cardLabel: 'Priority' },
      size: 130,
    },
    {
      accessorKey: 'created_at',
      header: 'Requested',
      cell: ({ row }) => {
        const lab = row.original;
        const waiting = OUTSTANDING.includes(lab.status) ? waitingFor(lab.created_at) : '';
        return (
          <div className="text-sm text-gray-900 whitespace-nowrap">
            {formatDate(lab.created_at)}
            {baselineId !== null && Number(lab.ID) > baselineId && (
              <span className="ml-1 rounded-full bg-blue-600 px-1.5 py-0.5 text-[11px] font-semibold text-white">New</span>
            )}
            {lab.doctor_name && (
              <div className="text-xs text-gray-500">
                by Dr {lab.doctor_name}
                {lab.doctor_away && <span className="ml-1 rounded bg-amber-100 px-1 font-semibold text-amber-800" title={(lab.doctor_presence && lab.doctor_presence.note) || 'The doctor has set their status to Away'}>away</span>}
              </div>
            )}
            {waiting && <div className="text-xs text-gray-500">waiting {waiting}</div>}
            {!waiting && lab.results_at && <div className="text-xs text-gray-500">results {formatDate(lab.results_at)}</div>}
          </div>
        );
      },
      meta: { cardLabel: 'Requested' },
      size: 150,
    },
    {
      accessorKey: 'status',
      header: 'Status',
      cell: ({ getValue }) => (
        <span className={`px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${getStatusBadgeColor(getValue())}`}>
          {STATUS_LABELS[getValue()] || getValue()}
        </span>
      ),
      meta: { cardLabel: 'Status' },
      size: 120,
    },
    {
      accessorKey: 'actions',
      header: 'Actions',
      cell: ({ row }) => {
        const lab = row.original;
        const done = ['completed', 'verified'].includes(lab.status);
        const stop = (fn) => (e) => { e.stopPropagation(); fn(); };
        return (
          <div className="flex flex-wrap justify-end gap-1 sm:gap-2">
            <button onClick={stop(() => openModal(lab, done ? 'results' : 'view'))} className={actionClass('blue')}>
              {done ? 'Results' : 'View'}
            </button>
            {isLab && lab.status !== 'cancelled' && !done && (
              <button onClick={stop(() => openModal(lab, 'status'))} className={actionClass('orange')}>Update</button>
            )}
            {canEnterResults && lab.status !== 'cancelled' && (
              <button onClick={stop(() => openEdit(lab, 'results'))} className={actionClass('green')}>
                {done ? 'Correct' : 'Enter results'}
              </button>
            )}
            {canChangeLabRequest(lab) && (
              <>
                <button onClick={stop(() => openEdit(lab, 'request'))} className={actionClass('indigo')}>Edit</button>
                {!isLab && <button onClick={stop(() => openModal(lab, 'cancel'))} className={actionClass('red')}>Cancel</button>}
              </>
            )}
          </div>
        );
      },
      meta: { headerAlign: 'text-center', cardLabel: 'Actions' },
      size: 220,
    },
  ], [userIsPatient, isLab, canEnterResults, canChangeLabRequest, baselineId]); // eslint-disable-line react-hooks/exhaustive-deps

  const changePage = (page) => fetchInvestigations(Math.min(Math.max(page, 1), totalPages));

  const hasFilters = (statusFilter && statusFilter !== (isLab ? 'outstanding' : 'all')) || priorityFilter || datePreset !== 'any' || debouncedSearch || mineOnly;
  const resetFilters = () => {
    setStatusFilter(isLab ? 'outstanding' : 'all');
    setPriorityFilter('');
    setDatePreset('any');
    setCustomFrom('');
    setCustomTo('');
    setSearchTerm('');
    setMineOnly(false);
  };

  if (error && investigations.length === 0 && !loading) {
    return (
      <div className="bg-red-50 border border-red-200 text-red-800 rounded-md p-4 mb-4">
        <p>Error: {error}</p>
        <Button variant="primary" className="mt-4" onClick={() => fetchInvestigations(currentPage)}>Try again</Button>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="bg-gradient-to-r from-blue-600 to-purple-600 rounded-lg p-4 md:p-6 text-white mobile-header-margin md:mx-0">
        <h1 className="text-2xl md:text-3xl font-bold">{mineOnly && ownRequestsOnly ? 'My Lab Requests' : 'Laboratory'}</h1>
        <p className="text-blue-100 mt-2">
          {userIsPatient
            ? 'Your laboratory tests and results'
            : mineOnly && ownRequestsOnly
              ? 'Lab tests you have requested, and their results'
            : isLab
              ? 'Requests from doctors, most urgent first. Update each one as you work on it and enter results when ready.'
              : 'Lab tests you and your colleagues have requested, and their results'}
        </p>
      </div>

      <Card>
        {statusMessage.show && (
          <div className="mb-4">
            <StatusMessage message={statusMessage.message} type={statusMessage.type} onDismiss={() => setStatusMessage({ message: '', type: '', show: false })} />
          </div>
        )}

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
          <div className="sm:col-span-2 lg:col-span-2">
            <label htmlFor="lab-search" className="sr-only">Search</label>
            <input
              id="lab-search"
              type="search"
              placeholder={userIsPatient ? 'Search by test…' : 'Patient name, test, diagnosis or #number'}
              className={selectClass}
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
            />
          </div>
          <div>
            <label htmlFor="lab-status" className="sr-only">Status</label>
            <select id="lab-status" className={selectClass} value={statusFilter || 'all'} onChange={(e) => setStatusFilter(e.target.value)}>
              <option value="outstanding">Outstanding</option>
              <option value="all">All statuses</option>
              {Object.entries(STATUS_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="lab-priority" className="sr-only">Priority</label>
            <select id="lab-priority" className={selectClass} value={priorityFilter} onChange={(e) => setPriorityFilter(e.target.value)}>
              <option value="">Any priority</option>
              {PRIORITIES.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="lab-dates" className="sr-only">Date</label>
            <select id="lab-dates" className={selectClass} value={datePreset} onChange={(e) => setDatePreset(e.target.value)}>
              {DATE_PRESETS.map((d) => <option key={d.value} value={d.value}>{d.label}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="lab-per-page" className="sr-only">Rows per page</label>
            <select id="lab-per-page" className={selectClass} value={perPage} onChange={(e) => setPerPage(Number(e.target.value))}>
              {[10, 25, 50, 100].map((n) => <option key={n} value={n}>{n} per page</option>)}
            </select>
          </div>
        </div>

        {datePreset === 'custom' && (
          <div className="mt-3 flex flex-col sm:flex-row sm:items-center gap-2">
            <label className="flex items-center gap-2 text-sm text-gray-700">
              From <input type="date" className={selectClass} value={customFrom} max={customTo || undefined} onChange={(e) => setCustomFrom(e.target.value)} />
            </label>
            <label className="flex items-center gap-2 text-sm text-gray-700">
              To <input type="date" className={selectClass} value={customTo} min={customFrom || undefined} onChange={(e) => setCustomTo(e.target.value)} />
            </label>
          </div>
        )}

        <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-600">
          {(range.from || range.to) && (
            <span>
              Dates filter on the {dateFieldFor(statusFilter)}
              {statusFilter === 'outstanding' && '. Older outstanding requests are hidden; choose "Any date" to see all waiting work.'}
            </span>
          )}
          {ownRequestsOnly && (
            <label className="inline-flex items-center gap-2 min-h-11 sm:min-h-0">
              <input type="checkbox" className="size-5" checked={mineOnly} onChange={(e) => setMineOnly(e.target.checked)} />
              Only my requests
            </label>
          )}
          {hasFilters && (
            <button type="button" onClick={resetFilters} className="text-primary-700 hover:underline min-h-11 sm:min-h-0">Clear filters</button>
          )}
          <span className="ml-auto text-gray-500">{loading ? 'Loading…' : `${totalRecords} request${totalRecords === 1 ? '' : 's'}`}</span>
        </div>
      </Card>

      <Card>
        <ResponsiveTable
          data={investigations}
          columns={columns}
          loading={loading}
          onRowClick={(lab) => openModal(lab, ['completed', 'verified'].includes(lab.status) ? 'results' : 'view')}
          emptyMessage={loading ? 'Loading…' : statusFilter === 'outstanding' ? 'Nothing waiting. All requests have been reported.' : 'No lab requests match these filters.'}
          showPagination={false}
          enablePagination={false}
        />

        {!loading && totalPages > 1 && (
          <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-4 py-4 border-t border-gray-200">
            <p className="text-sm text-gray-700">
              Showing {(currentPage - 1) * perPage + 1}–{Math.min(currentPage * perPage, totalRecords)} of {totalRecords}
            </p>
            <div className="flex gap-2">
              <Button variant="outline" size="sm" disabled={currentPage <= 1} onClick={() => changePage(currentPage - 1)}>Previous</Button>
              <span className="self-center text-sm text-gray-600">Page {currentPage} of {totalPages}</span>
              <Button variant="outline" size="sm" disabled={currentPage >= totalPages} onClick={() => changePage(currentPage + 1)}>Next</Button>
            </div>
          </div>
        )}
      </Card>

      <InvestigationModal
        investigation={selectedInvestigation}
        type={modalType}
        isOpen={showModal}
        onClose={closeModal}
        onStatusChange={handleStatusChange}
        onEdit={openEdit}
        loading={updateLoading}
        error={actionError}
        isLab={isLab}
        canEnterResults={canEnterResults}
        canChange={selectedInvestigation ? canChangeLabRequest(selectedInvestigation) : false}
        showHistory={!userIsPatient}
        showVisit={seesPatientRecords}
        historyKey={historyKey}
      />

      <AddLabInvestigation
        isOpen={showAddModal}
        onSuccess={(rows, message) => afterChange(message || 'Lab request sent to the lab.')}
        onClose={() => { setShowAddModal(false); setVisitationId(null); }}
        visitationId={visitationId}
      />

      <EditLabInvestigation
        isOpen={!!editMode}
        mode={editMode || 'request'}
        investigation={editMode ? selectedInvestigation : null}
        onSuccess={afterChange}
        onClose={closeEdit}
      />
    </div>
  );
};

// Lab Investigation View Component
const LabInvestigationView = ({ investigation, showVisit = false }) => {

  return (
    <div className="space-y-6">
      {/* Patient and Doctor Information */}
      <div className="bg-gray-50 p-4 rounded-lg">
        <h3 className="text-lg font-semibold text-gray-900 mb-3">Patient & Doctor Information</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-sm font-medium text-gray-700">Patient Name</label>
            <p className="mt-1 text-sm text-gray-900 font-semibold">{investigation.patient_name || 'Unknown Patient'}</p>
            {patientSummary(investigation) && <p className="text-xs text-gray-500">{patientSummary(investigation)}</p>}
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Requesting Doctor</label>
            <p className="mt-1 text-sm text-gray-900 font-semibold">
              {investigation.doctor_name || 'Unknown Doctor'}
              {investigation.doctor_away && (
                <span className="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800">
                  Away{investigation.doctor_presence && investigation.doctor_presence.note ? `: ${investigation.doctor_presence.note}` : ''}
                </span>
              )}
            </p>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Lab Technician</label>
            <p className="mt-1 text-sm text-gray-900">{investigation.lab_tech_name || 'Not assigned'}</p>
          </div>
          {showVisit && (
            <div>
              <label className="block text-sm font-medium text-gray-700">Visit</label>
              <p className="mt-1 text-sm text-gray-900">#{investigation.visitation_id}</p>
            </div>
          )}
          <div className="md:col-span-2">
            <label className="block text-sm font-medium text-gray-700">Provisional diagnosis</label>
            <p className="mt-1 text-sm text-gray-900 whitespace-pre-wrap">{investigation.provisional_diagnosis || '—'}</p>
          </div>
        </div>
      </div>

      {/* Test Information */}
      <div className="bg-blue-50 p-4 rounded-lg">
        <h3 className="text-lg font-semibold text-gray-900 mb-3">Test Information</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-sm font-medium text-gray-700">Test Type</label>
            <p className="mt-1 text-sm text-gray-900 font-semibold">{investigation.test_type || 'N/A'}</p>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Sample Type</label>
            <p className="mt-1 text-sm text-gray-900">{investigation.sample_type || 'N/A'}</p>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Status</label>
            <span className={`mt-1 px-3 py-1 inline-flex text-xs leading-5 font-semibold rounded-full ${getStatusBadgeColor(investigation.status)}`}>
              {STATUS_LABELS[investigation.status] || investigation.status}
            </span>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Priority</label>
            <span className={`mt-1 px-3 py-1 inline-flex text-xs leading-5 font-semibold rounded-full ${priorityInfo(investigation.priority).badge}`}>
              {priorityInfo(investigation.priority).label}
            </span>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Requested</label>
            <p className="mt-1 text-sm text-gray-900">{formatDate(investigation.created_at)}</p>
          </div>
          {investigation.results_at && (
            <div>
              <label className="block text-sm font-medium text-gray-700">Results reported</label>
              <p className="mt-1 text-sm text-gray-900">{formatDate(investigation.results_at)}</p>
            </div>
          )}
          <div>
            <label className="block text-sm font-medium text-gray-700">Result flags</label>
            <div className="mt-1 flex space-x-1">
              {parseInt(investigation.is_critical) === 1 && (
                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800">
                  Critical
                </span>
              )}
              {parseInt(investigation.is_abnormal) === 1 && (
                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-orange-100 text-orange-800">
                  Abnormal
                </span>
              )}
              {parseInt(investigation.is_critical) === 0 && parseInt(investigation.is_abnormal) === 0 && (
                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-800">
                  Normal
                </span>
              )}
            </div>
          </div>
        </div>
      </div>

      {/* Request Notes */}
      {investigation.request_notes && (
        <div className="bg-yellow-50 p-4 rounded-lg">
          <h3 className="text-lg font-semibold text-gray-900 mb-3">Clinical notes from the doctor</h3>
          <p className="text-sm text-gray-700 whitespace-pre-wrap">{investigation.request_notes}</p>
        </div>
      )}

      {/* Test Results Section */}
      {investigation.test_results && (
        <div className="bg-white border border-gray-200 rounded-lg p-4">
          <h3 className="text-lg font-semibold text-gray-900 mb-4">Test Results</h3>
          {(() => {
            // Helper function to safely render any value as React content
            const safeRender = (value) => {
              if (value === null || value === undefined) {
                return 'N/A';
              }
              if (typeof value === 'object') {
                return JSON.stringify(value, null, 2);
              }
              return String(value);
            };

            // Helper function to safely check if abnormal/critical data exists
            const hasAbnormalOrCritical = (results) => {
              if (!results || typeof results !== 'object') return false;
              
              const hasAbnormal = results.abnormal && (
                Array.isArray(results.abnormal) ? results.abnormal.length > 0 : true
              );
              const hasCritical = results.critical && (
                Array.isArray(results.critical) ? results.critical.length > 0 : true
              );
              
              return hasAbnormal || hasCritical;
            };

            let results;
            try {
              results = typeof investigation.test_results === 'string' 
                ? JSON.parse(investigation.test_results) 
                : investigation.test_results;
            } catch (e) {
              results = investigation.test_results;
            }

            // Also consider flags field which might contain abnormal/critical data
            let flags = null;
            if (investigation.flags) {
              try {
                flags = typeof investigation.flags === 'string' 
                  ? JSON.parse(investigation.flags) 
                  : investigation.flags;
              } catch (e) {
                flags = investigation.flags;
              }
            }

            // If results don't have abnormal/critical but flags do, merge them
            if (flags && (flags.abnormal || flags.critical) && results && !results.abnormal && !results.critical) {
              results = {
                ...results,
                abnormal: flags.abnormal,
                critical: flags.critical
              };
            }

            // Check for array-based parameters format
            if (results && results.parameters && Array.isArray(results.parameters) && results.parameters.length > 0) {
              return (
                <div className="overflow-x-auto">
                  <table className="min-w-full divide-y divide-gray-200">
                    <thead className="bg-gray-50">
                      <tr>
                        <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                          Parameter
                        </th>
                        <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                          Value
                        </th>
                        <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                          Unit
                        </th>
                        <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                          Reference Range
                        </th>
                        <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                          Status
                        </th>
                      </tr>
                    </thead>
                    <tbody className="bg-white divide-y divide-gray-200">
                      {results.parameters.map((param, index) => (
                        <tr key={index} className={`hover:bg-gray-50 ${
                          param.is_critical 
                            ? 'bg-red-25' 
                            : param.is_abnormal 
                              ? 'bg-orange-25' 
                              : ''
                        }`}>
                          <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                            {safeRender(param.name)}
                          </td>
                          <td className={`px-6 py-4 whitespace-nowrap text-sm font-semibold ${
                            param.is_critical 
                              ? 'text-red-900' 
                              : param.is_abnormal 
                                ? 'text-orange-900' 
                                : 'text-gray-900'
                          }`}>
                            {safeRender(param.value)}
                          </td>
                          <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                            {safeRender(param.unit)}
                          </td>
                          <td className={`px-6 py-4 whitespace-nowrap text-sm border-l-4 ${
                            param.is_critical 
                              ? 'bg-red-25 border-red-500' 
                              : param.is_abnormal 
                                ? 'bg-orange-25 border-orange-400' 
                                : 'bg-blue-25 border-blue-400'
                          }`}>
                            <div className={`font-semibold ${
                              param.is_critical 
                                ? 'text-red-900' 
                                : param.is_abnormal 
                                  ? 'text-orange-900' 
                                  : 'text-blue-800'
                            }`}>
                              {(() => {
                                if (!param.reference_range) return (
                                  <span className="text-gray-400 italic font-normal">N/A</span>
                                );
                                
                                let range = param.reference_range;
                                
                                // Handle gender-specific ranges
                                if (range.male && range.female) {
                                  const patientGender = investigation.patient_gender || 'male';
                                  range = range[patientGender.toLowerCase()] || range.male;
                                }
                                // Handle age-specific ranges (adult/child)
                                else if (range.adult) {
                                  range = range.adult;
                                }
                                
                                // Check if we have min/max values
                                if (range.min !== undefined && range.max !== undefined) {
                                  return (
                                    <div className="flex flex-col">
                                      <span className="font-bold">{range.min} - {range.max}</span>
                                      {investigation.patient_gender && param.reference_range.male && param.reference_range.female && (
                                        <span className={`text-xs mt-1 ${
                                          param.is_critical 
                                            ? 'text-red-700' 
                                            : param.is_abnormal 
                                              ? 'text-orange-700' 
                                              : 'text-blue-600'
                                        }`}>
                                          ({investigation.patient_gender.charAt(0).toUpperCase() + investigation.patient_gender.slice(1)} range)
                                        </span>
                                      )}
                                      {(param.is_abnormal || param.is_critical) && (
                                        <span className={`text-xs font-semibold mt-1 ${
                                          param.is_critical 
                                            ? 'text-red-700' 
                                            : 'text-orange-700'
                                        }`}>
                                          ⚠ Value outside range
                                        </span>
                                      )}
                                    </div>
                                  );
                                }
                                
                                return <span className="text-gray-400 italic font-normal">N/A</span>;
                              })()}
                            </div>
                          </td>
                          <td className="px-6 py-4 whitespace-nowrap text-sm">
                            {param.is_critical ? (
                              <span className="px-2 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800">
                                Critical
                              </span>
                            ) : param.is_abnormal ? (
                              <span className="px-2 py-1 text-xs font-semibold rounded-full bg-orange-100 text-orange-800">
                                Abnormal
                              </span>
                            ) : (
                              <span className="px-2 py-1 text-xs font-semibold rounded-full bg-green-100 text-green-800">
                                Normal
                              </span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              );
            }
            
            // Check for object-based test results (like CBC format)
            else if (results && typeof results === 'object' && !Array.isArray(results)) {
              // Helper function to check if a value is out of range
              const checkRange = (value, referenceRange, patientGender = 'male') => {
                if (!referenceRange || !value) return { status: 'normal', range: null };
                
                const numValue = parseFloat(value);
                if (isNaN(numValue)) return { status: 'normal', range: null };
                
                let range = referenceRange;
                
                // Handle gender-specific ranges
                if (range.male && range.female) {
                  range = range[patientGender.toLowerCase()] || range.male;
                }
                // Handle age-specific ranges (adult/child) - default to adult
                else if (range.adult) {
                  range = range.adult;
                }
                
                if (range.min !== undefined && range.max !== undefined) {
                  const isCritical = numValue < range.min * 0.5 || numValue > range.max * 2; // Very far out of range
                  const isAbnormal = numValue < range.min || numValue > range.max;
                  
                  return {
                    status: isCritical ? 'critical' : isAbnormal ? 'abnormal' : 'normal',
                    range: range
                  };
                }
                
                return { status: 'normal', range: range };
              };
              
              // Extract all test parameters from the nested structure
              const allParameters = [];
              Object.keys(results).forEach(testCategory => {
                if (typeof results[testCategory] === 'object' && results[testCategory] !== null) {
                  Object.keys(results[testCategory]).forEach(paramName => {
                    const param = results[testCategory][paramName];
                    if (param && typeof param === 'object' && param.value !== undefined) {
                      const rangeCheck = checkRange(param.value, param.reference_range, investigation.patient_gender);
                      allParameters.push({
                        category: testCategory,
                        name: paramName,
                        value: param.value,
                        unit: param.unit || '',
                        reference_range: param.reference_range,
                        flag: param.flag || '',
                        notes: param.notes || '',
                        status: rangeCheck.status,
                        range: rangeCheck.range
                      });
                    }
                  });
                }
              });
              
              if (allParameters.length > 0) {
                return (
                  <div className="overflow-x-auto">
                    <table className="min-w-full divide-y divide-gray-200">
                      <thead className="bg-gray-50">
                        <tr>
                          <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            Parameter
                          </th>
                          <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            Value
                          </th>
                          <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            Unit
                          </th>
                          <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            Reference Range
                          </th>
                          <th scope="col" className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                            Status
                          </th>
                        </tr>
                      </thead>
                      <tbody className="bg-white divide-y divide-gray-200">
                        {allParameters.map((param, index) => (
                          <tr key={index} className={`hover:bg-gray-50 ${
                            param.status === 'critical' 
                              ? 'bg-red-25' 
                              : param.status === 'abnormal' 
                                ? 'bg-orange-25' 
                                : ''
                          }`}>
                            <td className="px-6 py-4 whitespace-nowrap text-sm">
                              <div>
                                <div className="font-medium text-gray-900">{param.name}</div>
                                {param.category && (
                                  <div className="text-xs text-gray-500">({param.category})</div>
                                )}
                              </div>
                            </td>
                            <td className={`px-6 py-4 whitespace-nowrap text-sm font-semibold ${
                              param.status === 'critical' 
                                ? 'text-red-900' 
                                : param.status === 'abnormal' 
                                  ? 'text-orange-900' 
                                  : 'text-gray-900'
                            }`}>
                              {param.value}
                            </td>
                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                              {param.unit}
                            </td>
                            <td className={`px-6 py-4 whitespace-nowrap text-sm border-l-4 ${
                              param.status === 'critical' 
                                ? 'bg-red-25 border-red-500' 
                                : param.status === 'abnormal' 
                                  ? 'bg-orange-25 border-orange-400' 
                                  : 'bg-blue-25 border-blue-400'
                            }`}>
                              <div className={`font-semibold ${
                                param.status === 'critical' 
                                  ? 'text-red-900' 
                                  : param.status === 'abnormal' 
                                    ? 'text-orange-900' 
                                    : 'text-blue-800'
                              }`}>
                                {param.range && param.range.min !== undefined && param.range.max !== undefined ? (
                                  <div className="flex flex-col">
                                    <span className="font-bold">{param.range.min} - {param.range.max}</span>
                                    {investigation.patient_gender && param.reference_range && param.reference_range.male && param.reference_range.female && (
                                      <span className={`text-xs mt-1 ${
                                        param.status === 'critical' 
                                          ? 'text-red-700' 
                                          : param.status === 'abnormal' 
                                            ? 'text-orange-700' 
                                            : 'text-blue-600'
                                      }`}>
                                        ({investigation.patient_gender.charAt(0).toUpperCase() + investigation.patient_gender.slice(1)} range)
                                      </span>
                                    )}
                                    {param.status !== 'normal' && (
                                      <span className={`text-xs font-semibold mt-1 ${
                                        param.status === 'critical' 
                                          ? 'text-red-700' 
                                          : 'text-orange-700'
                                      }`}>
                                        ⚠ Value outside range
                                      </span>
                                    )}
                                  </div>
                                ) : (
                                  <span className="text-gray-400 italic font-normal">N/A</span>
                                )}
                              </div>
                            </td>
                            <td className="px-6 py-4 whitespace-nowrap text-sm">
                              {param.status === 'critical' ? (
                                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800">
                                  Critical
                                </span>
                              ) : param.status === 'abnormal' ? (
                                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-orange-100 text-orange-800">
                                  Abnormal
                                </span>
                              ) : (
                                <span className="px-2 py-1 text-xs font-semibold rounded-full bg-green-100 text-green-800">
                                  Normal
                                </span>
                              )}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                );
              }
            }
            
            // Fallback for simple result formats
            else {
              // Simple result display - handle various result formats
              return (
                <div className="space-y-4">
                  {results.result && (
                    <div className="bg-blue-50 p-4 rounded-lg">
                      <label className="block text-sm font-medium text-gray-700">Result</label>
                      <p className="mt-1 text-lg font-semibold text-gray-900">
                        {safeRender(results.result)}
                      </p>
                    </div>
                  )}
                  {results.interpretation && (
                    <div className="bg-green-50 p-4 rounded-lg">
                      <label className="block text-sm font-medium text-gray-700">Interpretation</label>
                      <p className="mt-1 text-sm text-gray-900">
                        {safeRender(results.interpretation)}
                      </p>
                    </div>
                  )}
                  
                  {/* Handle abnormal and critical flags if they exist */}
                  {hasAbnormalOrCritical(results) && (
                    <div className="bg-yellow-50 p-4 rounded-lg">
                      <label className="block text-sm font-medium text-gray-700">Abnormal Results</label>
                      <div className="mt-2 space-y-2">
                        {results.abnormal && (
                          <div>
                            <p className="text-sm font-medium text-orange-800">Abnormal Parameters:</p>
                            {Array.isArray(results.abnormal) ? (
                              <ul className="list-disc list-inside text-sm text-orange-700">
                                {results.abnormal.map((item, index) => (
                                  <li key={index}>
                                    {typeof item === 'string' ? item : JSON.stringify(item)}
                                  </li>
                                ))}
                              </ul>
                            ) : typeof results.abnormal === 'object' ? (
                              <div className="text-sm text-orange-700">
                                <pre className="whitespace-pre-wrap bg-white p-2 rounded border text-xs">
                                  {JSON.stringify(results.abnormal, null, 2)}
                                </pre>
                              </div>
                            ) : (
                              <p className="text-sm text-orange-700">
                                {String(results.abnormal)}
                              </p>
                            )}
                          </div>
                        )}
                        {results.critical && (
                          <div>
                            <p className="text-sm font-medium text-red-800">Critical Parameters:</p>
                            {Array.isArray(results.critical) ? (
                              <ul className="list-disc list-inside text-sm text-red-700">
                                {results.critical.map((item, index) => (
                                  <li key={index}>
                                    {typeof item === 'string' ? item : JSON.stringify(item)}
                                  </li>
                                ))}
                              </ul>
                            ) : typeof results.critical === 'object' ? (
                              <div className="text-sm text-red-700">
                                <pre className="whitespace-pre-wrap bg-white p-2 rounded border text-xs">
                                  {JSON.stringify(results.critical, null, 2)}
                                </pre>
                              </div>
                            ) : (
                              <p className="text-sm text-red-700">
                                {String(results.critical)}
                              </p>
                            )}
                          </div>
                        )}
                      </div>
                    </div>
                  )}
                  
                  {/* Fallback for complex objects */}
                  {typeof results === 'object' && !results.result && !results.interpretation && !results.abnormal && !results.critical && (
                    <div className="bg-gray-50 p-4 rounded-lg">
                      <label className="block text-sm font-medium text-gray-700">Raw Results</label>
                      <pre className="mt-1 text-xs text-gray-600 whitespace-pre-wrap bg-white p-3 rounded border">
                        {safeRender(results)}
                      </pre>
                    </div>
                  )}
                </div>
              );
            }
          })()}
        </div>
      )}

      {/* Lab Notes */}
      {investigation.lab_notes && (
        <div className="bg-green-50 p-4 rounded-lg">
          <h3 className="text-lg font-semibold text-gray-900 mb-3">Lab Notes</h3>
          <p className="text-sm text-gray-700 whitespace-pre-wrap">{investigation.lab_notes}</p>
        </div>
      )}

      {/* Timestamps */}
      <div className="bg-gray-50 p-4 rounded-lg">
        <h3 className="text-lg font-semibold text-gray-900 mb-3">Timeline</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-sm font-medium text-gray-700">Created</label>
            <p className="mt-1 text-sm text-gray-900">{formatDate(investigation.created_at)}</p>
          </div>
          <div>
            <label className="block text-sm font-medium text-gray-700">Last Updated</label>
            <p className="mt-1 text-sm text-gray-900">{formatDate(investigation.updated_at)}</p>
          </div>
        </div>
      </div>
    </div>
  );
};

// Lab Results View Component
const LabResultsView = ({ investigation }) => {
  // Helper function to safely render any value as React content
  const safeRender = (value) => {
    if (value === null || value === undefined) {
      return 'N/A';
    }
    if (typeof value === 'object') {
      return JSON.stringify(value, null, 2);
    }
    return String(value);
  };

  // Helper function to safely check if abnormal/critical data exists
  const hasAbnormalOrCritical = (results) => {
    if (!results || typeof results !== 'object') return false;
    
    const hasAbnormal = results.abnormal && (
      Array.isArray(results.abnormal) ? results.abnormal.length > 0 : true
    );
    const hasCritical = results.critical && (
      Array.isArray(results.critical) ? results.critical.length > 0 : true
    );
    
    return hasAbnormal || hasCritical;
  };

  const renderTestResults = () => {
    if (!investigation.test_results) {
      return (
        <div className="text-center py-8">
          <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
          <h3 className="mt-2 text-sm font-medium text-gray-900">No Results Available</h3>
          <p className="mt-1 text-sm text-gray-500">Test results have not been uploaded yet.</p>
        </div>
      );
    }

    let results;
    try {
      results = typeof investigation.test_results === 'string' 
        ? JSON.parse(investigation.test_results) 
        : investigation.test_results;
    } catch (e) {
      results = investigation.test_results;
    }

    // Also consider flags field which might contain abnormal/critical data
    let flags = null;
    if (investigation.flags) {
      try {
        flags = typeof investigation.flags === 'string' 
          ? JSON.parse(investigation.flags) 
          : investigation.flags;
      } catch (e) {
        flags = investigation.flags;
      }
    }

    // If results don't have abnormal/critical but flags do, merge them
    if (flags && (flags.abnormal || flags.critical) && results && !results.abnormal && !results.critical) {
      results = {
        ...results,
        abnormal: flags.abnormal,
        critical: flags.critical
      };
    }

    // Ensure results is a valid object and not something that could be rendered directly
    if (!results || typeof results !== 'object' || results === null) {
      return (
        <div className="text-center py-8">
          <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
          <h3 className="mt-2 text-sm font-medium text-gray-900">Invalid Results Data</h3>
          <p className="mt-1 text-sm text-gray-500">Test results data format is invalid or corrupted.</p>
        </div>
      );
    }

    // Additional safety check to prevent React child errors
    if (Array.isArray(results)) {
      console.warn('Results is an array, converting to object');
      results = { data: results };
    }

    if (results.parameters && Array.isArray(results.parameters)) {
      // Check if any parameters have gender-specific ranges
      const hasGenderSpecificRanges = results.parameters.some(param => 
        param.reference_range && param.reference_range.male && param.reference_range.female
      );

      // CBC-style results with parameters
      return (
        <div className="space-y-4">
          {/* Gender-specific range indicator */}
          {hasGenderSpecificRanges && investigation.patient_gender && (
            <div className="bg-blue-50 border-l-4 border-blue-400 p-3 rounded-r-lg">
              <div className="flex items-center">
                <svg className="w-5 h-5 text-blue-500 mr-2" fill="currentColor" viewBox="0 0 20 20">
                  <path fillRule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clipRule="evenodd" />
                </svg>
                <div>
                  <p className="text-sm font-semibold text-blue-800">
                    Gender-Specific Reference Ranges Applied
                  </p>
                  <p className="text-xs text-blue-600">
                    Displaying {investigation.patient_gender.charAt(0).toUpperCase() + investigation.patient_gender.slice(1)} reference ranges where applicable
                  </p>
                </div>
              </div>
            </div>
          )}
          
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200">
              <thead className="bg-gray-50">
                <tr>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Parameter</th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Value</th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Unit</th>
                  <th className="px-6 py-3 text-left text-xs font-bold text-blue-700 uppercase tracking-wider bg-blue-50 border-l-4 border-blue-400">
                    <div className="flex items-center space-x-1">
                      <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 20 20">
                        <path fillRule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clipRule="evenodd" />
                      </svg>
                      <span>Reference Range</span>
                    </div>
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                </tr>
              </thead>
              <tbody className="bg-white divide-y divide-gray-200">
                {results.parameters.map((param, index) => (
                  <tr key={index} className={param.is_abnormal ? 'bg-red-50' : param.is_critical ? 'bg-orange-50' : ''}>
                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                      {safeRender(param.name)}
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-900 font-semibold">
                      {safeRender(param.value)}
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                      {safeRender(param.unit)}
                    </td>
                    <td className={`px-6 py-4 whitespace-nowrap text-sm border-l-4 ${
                      param.is_critical 
                        ? 'bg-red-25 border-red-500' 
                        : param.is_abnormal 
                          ? 'bg-orange-25 border-orange-400' 
                          : 'bg-blue-25 border-blue-400'
                    }`}>
                      <div className={`font-semibold ${
                        param.is_critical 
                          ? 'text-red-900' 
                          : param.is_abnormal 
                            ? 'text-orange-900' 
                            : 'text-blue-800'
                      }`}>
                        {(() => {
                          if (!param.reference_range) return (
                            <span className="text-gray-400 italic font-normal">N/A</span>
                          );
                          
                          let range = param.reference_range;
                          
                          // Handle gender-specific ranges
                          if (range.male && range.female) {
                            const patientGender = investigation.patient_gender || 'male';
                            range = range[patientGender.toLowerCase()] || range.male;
                          }
                          // Handle age-specific ranges (adult/child)
                          else if (range.adult) {
                            range = range.adult;
                          }
                          
                          // Check if we have min/max values
                          if (range.min !== undefined && range.max !== undefined) {
                            return (
                              <div className="flex flex-col">
                                <span className="font-bold">{range.min} - {range.max}</span>
                                {investigation.patient_gender && param.reference_range.male && param.reference_range.female && (
                                  <span className={`text-xs mt-1 ${
                                    param.is_critical 
                                      ? 'text-red-700' 
                                      : param.is_abnormal 
                                        ? 'text-orange-700' 
                                        : 'text-blue-600'
                                  }`}>
                                    ({investigation.patient_gender.charAt(0).toUpperCase() + investigation.patient_gender.slice(1)} range)
                                  </span>
                                )}
                                {(param.is_abnormal || param.is_critical) && (
                                  <span className={`text-xs font-semibold mt-1 ${
                                    param.is_critical 
                                      ? 'text-red-700' 
                                      : 'text-orange-700'
                                  }`}>
                                    ⚠ Value outside range
                                  </span>
                                )}
                              </div>
                            );
                          }
                          
                          return <span className="text-gray-400 italic font-normal">N/A</span>;
                        })()}
                      </div>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap text-sm">
                      {param.is_critical ? (
                        <span className="px-2 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800">
                          Critical
                        </span>
                      ) : param.is_abnormal ? (
                        <span className="px-2 py-1 text-xs font-semibold rounded-full bg-orange-100 text-orange-800">
                          Abnormal
                        </span>
                      ) : (
                        <span className="px-2 py-1 text-xs font-semibold rounded-full bg-green-100 text-green-800">
                          Normal
                        </span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      );
    } else {
      // Simple result display - handle various result formats
      return (
        <div className="space-y-4">
          {results.result && (
            <div className="bg-blue-50 p-4 rounded-lg">
              <label className="block text-sm font-medium text-gray-700">Result</label>
              <p className="mt-1 text-lg font-semibold text-gray-900">
                {safeRender(results.result)}
              </p>
            </div>
          )}
          {results.interpretation && (
            <div className="bg-green-50 p-4 rounded-lg">
              <label className="block text-sm font-medium text-gray-700">Interpretation</label>
              <p className="mt-1 text-sm text-gray-900">
                {safeRender(results.interpretation)}
              </p>
            </div>
          )}
          
          {/* Handle abnormal and critical flags if they exist */}
          {hasAbnormalOrCritical(results) && (
            <div className="bg-yellow-50 p-4 rounded-lg">
              <label className="block text-sm font-medium text-gray-700">Abnormal Results</label>
              <div className="mt-2 space-y-2">
                {results.abnormal && (
                  <div>
                    <p className="text-sm font-medium text-orange-800">Abnormal Parameters:</p>
                    {Array.isArray(results.abnormal) ? (
                      <ul className="list-disc list-inside text-sm text-orange-700">
                        {results.abnormal.map((item, index) => (
                          <li key={index}>
                            {typeof item === 'string' ? item : JSON.stringify(item)}
                          </li>
                        ))}
                      </ul>
                    ) : typeof results.abnormal === 'object' ? (
                      <div className="text-sm text-orange-700">
                        <pre className="whitespace-pre-wrap bg-white p-2 rounded border text-xs">
                          {JSON.stringify(results.abnormal, null, 2)}
                        </pre>
                      </div>
                    ) : (
                      <p className="text-sm text-orange-700">
                        {String(results.abnormal)}
                      </p>
                    )}
                  </div>
                )}
                {results.critical && (
                  <div>
                    <p className="text-sm font-medium text-red-800">Critical Parameters:</p>
                    {Array.isArray(results.critical) ? (
                      <ul className="list-disc list-inside text-sm text-red-700">
                        {results.critical.map((item, index) => (
                          <li key={index}>
                            {typeof item === 'string' ? item : JSON.stringify(item)}
                          </li>
                        ))}
                      </ul>
                    ) : typeof results.critical === 'object' ? (
                      <div className="text-sm text-red-700">
                        <pre className="whitespace-pre-wrap bg-white p-2 rounded border text-xs">
                          {JSON.stringify(results.critical, null, 2)}
                        </pre>
                      </div>
                    ) : (
                      <p className="text-sm text-red-700">
                        {String(results.critical)}
                      </p>
                    )}
                  </div>
                )}
              </div>
            </div>
          )}
          
          {/* Fallback for complex objects */}
          {typeof results === 'object' && !results.result && !results.interpretation && !results.abnormal && !results.critical && (
            <div className="bg-gray-50 p-4 rounded-lg">
              <label className="block text-sm font-medium text-gray-700">Raw Results</label>
              <pre className="mt-1 text-xs text-gray-600 whitespace-pre-wrap bg-white p-3 rounded border">
                {safeRender(results)}
              </pre>
            </div>
          )}
        </div>
      );
    }
  };

  return (
    <div className="space-y-6">
      {/* Test Information Header */}
      <div className="bg-gradient-to-r from-blue-500 to-purple-600 text-white p-4 rounded-lg">
        <h3 className="text-lg font-semibold">{investigation.test_type}</h3>
        <p className="text-blue-100">Patient: {investigation.patient_name}</p>
        <p className="text-blue-100">Sample: {investigation.sample_type}</p>
      </div>

      {/* Results Display */}
      <div className="bg-white border border-gray-200 rounded-lg p-4">
        <h4 className="text-md font-semibold text-gray-900 mb-4">Test Results</h4>
        {renderTestResults()}
      </div>

      {/* Lab Notes */}
      {investigation.lab_notes && (
        <div className="bg-green-50 p-4 rounded-lg">
          <h4 className="text-md font-semibold text-gray-900 mb-2">Lab Notes</h4>
          <p className="text-sm text-gray-700 whitespace-pre-wrap">{investigation.lab_notes}</p>
        </div>
      )}

      {/* Flags and Alerts */}
      {investigation.flags && (
        <div className="bg-yellow-50 p-4 rounded-lg">
          <h4 className="text-md font-semibold text-gray-900 mb-2">Flags & Alerts</h4>
          {(() => {
            let flagsData;
            try {
              flagsData = typeof investigation.flags === 'string' 
                ? JSON.parse(investigation.flags) 
                : investigation.flags;
            } catch (e) {
              flagsData = investigation.flags;
            }

            if (typeof flagsData === 'object' && flagsData !== null) {
              return (
                <div className="space-y-3">
                  {flagsData.abnormal && Array.isArray(flagsData.abnormal) && flagsData.abnormal.length > 0 && (
                    <div className="bg-orange-100 border-l-4 border-orange-500 p-3 rounded-r">
                      <div className="flex items-center">
                        <svg className="w-5 h-5 text-orange-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                          <path fillRule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clipRule="evenodd" />
                        </svg>
                        <div>
                          <p className="text-sm font-semibold text-orange-800">Abnormal Parameters</p>
                          <div className="mt-1">
                            {flagsData.abnormal.map((param, index) => (
                              <span 
                                key={index} 
                                className="inline-block bg-orange-200 text-orange-800 text-xs font-medium px-2 py-1 rounded mr-1 mb-1"
                              >
                                {param}
                              </span>
                            ))}
                          </div>
                        </div>
                      </div>
                    </div>
                  )}
                  
                  {flagsData.critical && Array.isArray(flagsData.critical) && flagsData.critical.length > 0 && (
                    <div className="bg-red-100 border-l-4 border-red-500 p-3 rounded-r">
                      <div className="flex items-center">
                        <svg className="w-5 h-5 text-red-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                          <path fillRule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clipRule="evenodd" />
                        </svg>
                        <div>
                          <p className="text-sm font-semibold text-red-800">Critical Parameters</p>
                          <div className="mt-1">
                            {flagsData.critical.map((param, index) => (
                              <span 
                                key={index} 
                                className="inline-block bg-red-200 text-red-800 text-xs font-medium px-2 py-1 rounded mr-1 mb-1"
                              >
                                {param}
                              </span>
                            ))}
                          </div>
                        </div>
                      </div>
                    </div>
                  )}
                  
                  {(!flagsData.abnormal || flagsData.abnormal.length === 0) && 
                   (!flagsData.critical || flagsData.critical.length === 0) && (
                    <div className="bg-green-100 border-l-4 border-green-500 p-3 rounded-r">
                      <div className="flex items-center">
                        <svg className="w-5 h-5 text-green-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                          <path fillRule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clipRule="evenodd" />
                        </svg>
                        <p className="text-sm font-semibold text-green-800">All Parameters Normal</p>
                      </div>
                    </div>
                  )}
                </div>
              );
            } else {
              return (
                <p className="text-sm text-gray-700">{safeRender(investigation.flags)}</p>
              );
            }
          })()}
        </div>
      )}
    </div>
  );
};

// Modal component for investigation details, editing, and results
/** Move a request through the lab, with an optional note (and a reason when cancelling). */
const StatusForm = ({ investigation, onSubmit, onClose, loading, cancelOnly = false }) => {
  const options = cancelOnly ? ['cancelled'] : (NEXT_STATUSES[investigation.status] || []);
  const [status, setStatus] = useState(options[0] || '');
  const [labNotes, setLabNotes] = useState(investigation.lab_notes || '');
  const [reason, setReason] = useState('');

  const submit = (e) => {
    e.preventDefault();
    const extra = {};
    if (!cancelOnly && labNotes !== (investigation.lab_notes || '')) extra.lab_notes = labNotes;
    if (status === 'cancelled') extra.reason = reason;
    onSubmit(investigation, status, extra);
  };

  return (
    <form onSubmit={submit} className="space-y-4">
      <div className="rounded-md bg-gray-50 border border-gray-200 p-3 text-sm">
        <span className="font-semibold">{investigation.patient_name}</span>
        {patientSummary(investigation) && <span className="text-gray-500"> · {patientSummary(investigation)}</span>}
        <div>{investigation.test_type} · now <strong>{STATUS_LABELS[investigation.status]}</strong></div>
      </div>
      {!cancelOnly && (
        <fieldset>
          <legend className="block text-sm font-medium text-gray-700 mb-2">New status</legend>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
            {options.map((value) => (
              <label key={value} className={`flex items-center justify-center min-h-11 rounded-md border text-sm cursor-pointer ${status === value ? 'border-primary-600 bg-primary-50 text-primary-800 font-medium' : 'border-gray-300 text-gray-700'}`}>
                <input type="radio" className="sr-only" name="lab-status" value={value} checked={status === value} onChange={() => setStatus(value)} />
                {STATUS_LABELS[value]}
              </label>
            ))}
          </div>
          <p className="mt-1 text-xs text-gray-500">To report results, use "Enter results" instead.</p>
        </fieldset>
      )}
      {!cancelOnly && (
        <div>
          <label htmlFor="status-lab-notes" className="block text-sm font-medium text-gray-700 mb-1">Lab notes</label>
          <textarea id="status-lab-notes" rows={2} className={selectClass} value={labNotes} onChange={(e) => setLabNotes(e.target.value)} placeholder="e.g. Sample haemolysed, recollection requested" />
        </div>
      )}
      {status === 'cancelled' && (
        <div>
          <label htmlFor="status-reason" className="block text-sm font-medium text-gray-700 mb-1">Reason for cancelling</label>
          <textarea id="status-reason" rows={2} className={selectClass} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={cancelOnly ? 'e.g. Ordered in error' : 'e.g. Sample rejected'} />
          <p className="mt-1 text-xs text-gray-500">{cancelOnly ? 'The lab is told.' : 'The requesting doctor is told.'}</p>
        </div>
      )}
      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end pt-2 border-t">
        <Button type="button" variant="secondary" onClick={onClose} disabled={loading} className="w-full sm:w-auto justify-center">Back</Button>
        <Button type="submit" variant={status === 'cancelled' ? 'danger' : 'primary'} disabled={loading || !status} className="w-full sm:w-auto justify-center">
          {loading ? 'Saving…' : status === 'cancelled' ? 'Cancel request' : 'Update status'}
        </Button>
      </div>
    </form>
  );
};

const InvestigationModal = ({
  investigation, type, isOpen, onClose, onStatusChange, onEdit, loading, error,
  isLab, canEnterResults, canChange, showHistory, showVisit, historyKey,
}) => {
  const [historyOpen, setHistoryOpen] = useState(false);
  useEffect(() => { setHistoryOpen(false); }, [investigation]);

  if (!investigation) return null;

  const titles = { view: 'Lab request', results: 'Lab results', status: 'Update lab request', cancel: 'Cancel lab request' };
  const done = ['completed', 'verified'].includes(investigation.status);

  return (
    <Modal isOpen={isOpen} onClose={onClose} title={`${titles[type] || 'Lab request'} #${investigation.ID}`} size="xl">
      <div className="space-y-4">
        {error && <div className="rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800" role="alert">{error}</div>}

        {(type === 'status' || type === 'cancel') && (
          <StatusForm investigation={investigation} onSubmit={onStatusChange} onClose={onClose} loading={loading} cancelOnly={type === 'cancel'} />
        )}

        {(type === 'view' || type === 'results') && (
          <>
            {type === 'results' ? <LabResultsView investigation={investigation} /> : <LabInvestigationView investigation={investigation} showVisit={showVisit} />}

            {showHistory && (
              <div className="border-t pt-4">
                <button type="button" onClick={() => setHistoryOpen((o) => !o)} className="text-sm font-medium text-primary-700 hover:underline min-h-11 sm:min-h-0" aria-expanded={historyOpen}>
                  {historyOpen ? 'Hide edit history' : 'Show edit history'}
                </button>
                {historyOpen && <div className="mt-3"><LabRequestHistory investigationId={investigation.ID} refreshKey={historyKey} /></div>}
              </div>
            )}

            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end pt-4 border-t">
              <Button variant="secondary" onClick={onClose} className="w-full sm:w-auto justify-center">Close</Button>
              {canChange && (
                <Button variant="outline" onClick={() => onEdit(investigation, 'request')} className="w-full sm:w-auto justify-center">Edit request</Button>
              )}
              {canEnterResults && investigation.status !== 'cancelled' && (
                <Button variant="primary" onClick={() => onEdit(investigation, 'results')} className="w-full sm:w-auto justify-center">
                  {done ? 'Correct results' : 'Enter results'}
                </Button>
              )}
            </div>
          </>
        )}
      </div>
    </Modal>
  );
};

export default LabInvestigations;
