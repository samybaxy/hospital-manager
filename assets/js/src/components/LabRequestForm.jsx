import React, { useEffect, useMemo, useState } from 'react';
import Button from './Button';
import laboratoryService from '../services/laboratoryService';
import { api } from '../services/apiClient';
import { PRIORITIES } from '../utils/labUtils';

const inputClass =
  'w-full px-3 py-2 border border-gray-300 rounded-md text-base sm:text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500';

/**
 * What a doctor fills in to ask the lab for tests: which tests, how urgent, the
 * provisional diagnosis and any clinical notes. Results are entered by the lab
 * (LabResultsForm), not here.
 *
 * New request: pass visitationId (patient and doctor come from the visit).
 * Edit: pass investigation; one test per request, and a reason is asked for, since
 * every change is logged and the lab is told.
 * Embedded (inside the consultation form): no form element or buttons; every change
 * is reported through onChange and the parent sends it once the visit is saved.
 */
const LabRequestForm = ({ investigation = null, visitationId = null, onSubmit, onCancel, loading = false, embedded = false, onChange = null }) => {
  const editing = !!investigation;

  const [catalogue, setCatalogue] = useState({ categories: [], tests: [] });
  const [catalogueError, setCatalogueError] = useState(null);
  const [visit, setVisit] = useState(null);
  const [category, setCategory] = useState('');
  const [query, setQuery] = useState('');
  const [selected, setSelected] = useState([]); // [{ name, code, sample_type }]
  const [priority, setPriority] = useState(investigation?.priority || 'routine');
  const [diagnosis, setDiagnosis] = useState(investigation?.provisional_diagnosis || '');
  const [notes, setNotes] = useState(investigation?.request_notes || '');
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState({});

  useEffect(() => {
    let alive = true;
    Promise.all([laboratoryService.getLabCategories(), laboratoryService.getTestDefinitions()])
      .then(([cats, tests]) => {
        if (!alive) return;
        setCatalogue({ categories: cats.data || [], tests: tests.data || [] });
      })
      .catch(() => alive && setCatalogueError('Could not load the lab test list. Refresh the page and try again.'));
    return () => { alive = false; };
  }, []);

  // The visit gives the patient's name and the working diagnosis to start from
  useEffect(() => {
    const id = visitationId || investigation?.visitation_id;
    if (!id || editing) return;
    let alive = true;
    api.get(`/visitations/${id}`)
      .then((res) => {
        if (!alive) return;
        const v = (res.data && (res.data.data || res.data)) || null;
        setVisit(v);
        if (v && v.diagnosis) setDiagnosis((d) => d || v.diagnosis);
      })
      .catch(() => {});
    return () => { alive = false; };
  }, [visitationId, investigation, editing]);

  useEffect(() => {
    if (investigation) {
      setSelected([{ name: investigation.test_type, code: '', sample_type: investigation.sample_type || '' }]);
    }
  }, [investigation]);

  // Embedded: the parent holds the request and sends it after saving the visit
  useEffect(() => {
    if (!embedded || !onChange) return;
    onChange({
      tests: selected.map((s) => ({ test_type: s.name, sample_type: s.sample_type })),
      priority,
      provisional_diagnosis: diagnosis.trim(),
      request_notes: notes,
    });
  }, [embedded, onChange, selected, priority, diagnosis, notes]);

  const visibleTests = useMemo(() => {
    const q = query.trim().toLowerCase();
    return catalogue.tests.filter((t) => {
      if (category && String(t.category_id) !== String(category)) return false;
      if (!q) return true;
      return `${t.code} ${t.name}`.toLowerCase().includes(q);
    });
  }, [catalogue.tests, category, query]);

  const isSelected = (test) => selected.some((s) => s.name === test.name);

  const pick = (test) => {
    const entry = { name: test.name, code: test.code, sample_type: test.sample_type || '' };
    setSelected((current) => (editing ? [entry] : isSelected(test) ? current : [...current, entry]));
    setErrors((e) => ({ ...e, tests: null }));
  };

  const remove = (name) => setSelected((current) => current.filter((s) => s.name !== name));

  const setSample = (name, sample) =>
    setSelected((current) => current.map((s) => (s.name === name ? { ...s, sample_type: sample } : s)));

  const submit = (e) => {
    e.preventDefault();
    const next = {};
    if (!selected.length) next.tests = 'Choose at least one test.';
    if (!diagnosis.trim()) next.diagnosis = 'The lab needs the provisional diagnosis.';
    setErrors(next);
    if (Object.keys(next).length) return;

    if (editing) {
      onSubmit({
        test_type: selected[0].name,
        sample_type: selected[0].sample_type,
        priority,
        provisional_diagnosis: diagnosis.trim(),
        request_notes: notes,
        reason: reason.trim(),
      });
    } else {
      onSubmit({
        visitation_id: visitationId,
        tests: selected.map((s) => ({ test_type: s.name, sample_type: s.sample_type })),
        priority,
        provisional_diagnosis: diagnosis.trim(),
        request_notes: notes,
      });
    }
  };

  const patientName = investigation?.patient_name || visit?.patient_name || '';

  const Wrapper = embedded ? 'div' : 'form';
  return (
    <Wrapper {...(embedded ? {} : { onSubmit: submit })} className="space-y-5">
      {patientName && (
        <div className="rounded-md bg-gray-50 border border-gray-200 p-3 text-sm">
          <span className="text-gray-500">Patient:</span>{' '}
          <span className="font-semibold text-gray-900">{patientName}</span>
          {visit?.date && <span className="text-gray-500"> · visit of {visit.date}</span>}
        </div>
      )}

      {/* Tests */}
      <section>
        <h3 className="text-sm font-semibold text-gray-900 mb-2">
          {editing ? 'Test' : 'Tests'} {!embedded && <span className="text-red-500">*</span>}
        </h3>
        {catalogueError && <p className="mb-2 text-sm text-red-600">{catalogueError}</p>}
        <div className="flex flex-col sm:flex-row gap-2 mb-3">
          <select className={`${inputClass} sm:w-56`} value={category} onChange={(e) => setCategory(e.target.value)} aria-label="Test category">
            <option value="">All categories</option>
            {catalogue.categories.map((c) => (
              <option key={c.ID} value={c.ID}>{c.name}</option>
            ))}
          </select>
          <input
            type="search"
            className={inputClass}
            placeholder="Find a test, e.g. FBC or malaria"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => { if (embedded && e.key === 'Enter') e.preventDefault(); }}
            aria-label="Find a test"
          />
        </div>
        <div className="flex flex-wrap gap-2 max-h-48 overflow-y-auto p-1">
          {visibleTests.map((test) => {
            const chosen = isSelected(test);
            return (
              <button
                key={test.ID}
                type="button"
                onClick={() => pick(test)}
                disabled={chosen}
                title={test.description || ''}
                className={`inline-flex items-center min-h-11 sm:min-h-0 px-3 py-1.5 rounded-full text-sm font-medium ${
                  chosen ? 'bg-primary-600 text-white cursor-default' : 'bg-primary-50 text-primary-800 hover:bg-primary-100'
                }`}
              >
                {test.code ? `${test.code} · ` : ''}{test.name}
              </button>
            );
          })}
          {!visibleTests.length && !catalogueError && (
            <p className="text-sm text-gray-500">No tests match.</p>
          )}
        </div>
        {errors.tests && <p className="mt-2 text-sm text-red-600">{errors.tests}</p>}

        {selected.length > 0 && (
          <ul className="mt-3 divide-y divide-gray-200 border border-gray-200 rounded-md">
            {selected.map((s) => (
              <li key={s.name} className="flex flex-col sm:flex-row sm:items-center gap-2 p-3">
                <span className="flex-1 text-sm font-medium text-gray-900">{s.name}</span>
                <input
                  type="text"
                  className={`${inputClass} sm:w-40`}
                  value={s.sample_type}
                  onChange={(e) => setSample(s.name, e.target.value)}
                  placeholder="Sample (e.g. Blood)"
                  aria-label={`Sample for ${s.name}`}
                />
                {!editing && (
                  <Button type="button" variant="outline" size="sm" onClick={() => remove(s.name)} className="text-red-600">
                    Remove
                  </Button>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      {/* Priority */}
      <fieldset>
        <legend className="text-sm font-semibold text-gray-900 mb-2">Priority</legend>
        <div className="grid grid-cols-3 gap-2">
          {PRIORITIES.map((p) => (
            <label
              key={p.value}
              className={`flex items-center justify-center min-h-11 rounded-md border text-sm font-medium cursor-pointer ${
                priority === p.value ? 'border-primary-600 bg-primary-50 text-primary-800' : 'border-gray-300 text-gray-700'
              }`}
            >
              <input type="radio" name={embedded ? 'lab_priority' : 'priority'} value={p.value} checked={priority === p.value} onChange={() => setPriority(p.value)} className="sr-only" />
              {p.label}
            </label>
          ))}
        </div>
        <p className="mt-1 text-xs text-gray-500">STAT: needed immediately. Urgent: ahead of routine work.</p>
      </fieldset>

      {/* Clinical information the lab sees */}
      <div>
        <label htmlFor="lab-diagnosis" className="block text-sm font-semibold text-gray-900 mb-1">
          Provisional diagnosis {embedded ? <span className="font-normal text-gray-500">(for the lab)</span> : <span className="text-red-500">*</span>}
        </label>
        <textarea id="lab-diagnosis" rows={2} className={inputClass} value={diagnosis} onChange={(e) => setDiagnosis(e.target.value)} placeholder={embedded ? 'Leave blank to use the diagnosis above' : 'e.g. Suspected malaria'} />
        {errors.diagnosis && <p className="mt-1 text-sm text-red-600">{errors.diagnosis}</p>}
      </div>
      <div>
        <label htmlFor="lab-notes" className="block text-sm font-semibold text-gray-900 mb-1">Clinical notes for the lab</label>
        <textarea id="lab-notes" rows={3} className={inputClass} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Relevant history, medication, fasting status, special handling…" />
        <p className="mt-1 text-xs text-gray-500">The lab sees the patient's name, age and sex, the tests, the provisional diagnosis and these notes, but not the patient's record.</p>
      </div>

      {editing && (
        <div>
          <label htmlFor="lab-reason" className="block text-sm font-semibold text-gray-900 mb-1">Reason for the change</label>
          <textarea id="lab-reason" rows={2} className={inputClass} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Wrong test selected" />
          <p className="mt-1 text-xs text-gray-500">Your changes are logged and the lab is told what changed.</p>
        </div>
      )}

      {!embedded && (
      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end pt-2">
        <Button type="button" variant="secondary" onClick={onCancel} disabled={loading} className="w-full sm:w-auto justify-center">
          Cancel
        </Button>
        <Button type="submit" variant="primary" disabled={loading} className="w-full sm:w-auto justify-center">
          {loading ? 'Saving…' : editing ? 'Save changes' : selected.length > 1 ? `Send ${selected.length} tests to the lab` : 'Send to the lab'}
        </Button>
      </div>
      )}
    </Wrapper>
  );
};

export default LabRequestForm;
