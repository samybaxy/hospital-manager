import React, { useEffect, useMemo, useState } from 'react';
import Button from './Button';
import laboratoryService from '../services/laboratoryService';
import { autoFlag, FLAG_STYLES, patientSummary, priorityInfo, rangeText, resultParameters } from '../utils/labUtils';

const inputClass =
  'w-full min-w-0 px-3 py-2 border border-gray-300 rounded-md text-base sm:text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500';

const FLAG_OPTIONS = [
  { value: '', label: 'Auto' },
  { value: 'N', label: 'N (normal)' },
  { value: 'H', label: 'H (high)' },
  { value: 'L', label: 'L (low)' },
  { value: 'HH', label: 'HH (critical high)' },
  { value: 'LL', label: 'LL (critical low)' },
  { value: 'A', label: 'A (abnormal)' },
];

/**
 * The lab enters results for one request. Parameters come from the test's definition
 * (with the patient's reference ranges); tests without one get free rows. Flags are
 * worked out from the ranges unless the technician sets one. Saving notifies the
 * requesting doctor and the patient.
 */
const LabResultsForm = ({ investigation, onSubmit, onCancel, loading = false }) => {
  const gender = investigation.patient_gender;
  const age = investigation.patient_age;

  const [definition, setDefinition] = useState(null);
  const [loaded, setLoaded] = useState(false);
  const [rows, setRows] = useState([]);
  const [labNotes, setLabNotes] = useState(investigation.lab_notes || '');
  const [verify, setVerify] = useState(investigation.status === 'verified');
  const [error, setError] = useState(null);

  // Find the test's definition by name or code
  useEffect(() => {
    let alive = true;
    laboratoryService.getTestDefinitions()
      .then((res) => {
        if (!alive) return;
        const name = String(investigation.test_type || '').toLowerCase();
        const found = (res.data || []).find(
          (t) => String(t.name).toLowerCase() === name || String(t.code).toLowerCase() === name
        );
        setDefinition(found || null);
      })
      .catch(() => {})
      .finally(() => alive && setLoaded(true));
    return () => { alive = false; };
  }, [investigation.test_type]);

  // Rows: the definition's parameters, filled with anything already entered
  useEffect(() => {
    if (!loaded) return;
    const existing = resultParameters(investigation.test_results);
    const byName = Object.fromEntries(existing.map((p) => [p.name, p]));
    const params = definition?.test_parameters?.parameters || [];

    const fromDefinition = params.map((p) => {
      const old = byName[p.name] || {};
      return {
        name: p.name,
        unit: p.unit || old.unit || '',
        reference_range: p.reference_range || old.reference_range || null,
        critical_range: p.critical_range || old.critical_range || null,
        options: p.options || old.options || null,
        normal_values: p.normal_values || old.normal_values || null,
        value: old.value ?? '', // pick-lists start blank: a result must be chosen, not assumed
        flag: old.flag && old.flag !== autoFlag(old.value, p, gender, age) ? old.flag : '',
        notes: old.notes || '',
        fixed: true,
      };
    });
    const known = new Set(params.map((p) => p.name));
    const extra = existing
      .filter((p) => !known.has(p.name))
      .map((p) => ({ ...p, value: p.value ?? '', flag: p.flag || '', notes: p.notes || '', fixed: false }));

    const all = [...fromDefinition, ...extra];
    setRows(all.length ? all : [{ name: '', unit: '', value: '', flag: '', notes: '', fixed: false }]);
  }, [loaded, definition, investigation.test_results, gender, age]);

  const update = (index, field, value) =>
    setRows((current) => current.map((r, i) => (i === index ? { ...r, [field]: value } : r)));

  const addRow = () => setRows((current) => [...current, { name: '', unit: '', value: '', flag: '', notes: '', fixed: false }]);
  const removeRow = (index) => setRows((current) => current.filter((_, i) => i !== index));

  const shownFlag = (row) => row.flag || autoFlag(row.value, row, gender, age);
  const anyCritical = useMemo(() => rows.some((r) => ['HH', 'LL'].includes(shownFlag(r))), [rows]); // eslint-disable-line react-hooks/exhaustive-deps

  const submit = (e) => {
    e.preventDefault();
    const filled = rows.filter((r) => String(r.name).trim() && String(r.value).trim() !== '');
    if (!filled.length) {
      setError('Enter at least one result.');
      return;
    }
    setError(null);
    onSubmit({
      test_results: {
        test: investigation.test_type,
        parameters: filled.map((r) => ({
          name: String(r.name).trim(),
          value: String(r.value).trim(),
          unit: r.unit || '',
          reference_range: r.reference_range || null,
          critical_range: r.critical_range || null,
          ...(r.normal_values ? { normal_values: r.normal_values } : {}),
          flag: shownFlag(r),
          notes: r.notes || '',
        })),
      },
      lab_notes: labNotes,
      status: verify ? 'verified' : 'completed',
    });
  };

  const priority = priorityInfo(investigation.priority);

  return (
    <form onSubmit={submit} className="space-y-5">
      {/* What was asked for */}
      <div className="rounded-md bg-gray-50 border border-gray-200 p-3 text-sm space-y-1">
        <div className="flex flex-wrap items-center gap-2">
          <span className="font-semibold text-gray-900">{investigation.patient_name || 'Unknown patient'}</span>
          {patientSummary(investigation) && <span className="text-gray-500">{patientSummary(investigation)}</span>}
          <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${priority.badge}`}>{priority.label}</span>
        </div>
        <div><span className="text-gray-500">Test:</span> <span className="font-medium">{investigation.test_type}</span>{investigation.sample_type ? ` · ${investigation.sample_type}` : ''}</div>
        {investigation.provisional_diagnosis && <div><span className="text-gray-500">Provisional diagnosis:</span> {investigation.provisional_diagnosis}</div>}
        {investigation.request_notes && <div className="whitespace-pre-wrap"><span className="text-gray-500">Doctor's notes:</span> {investigation.request_notes}</div>}
      </div>

      {!loaded ? (
        <p className="text-sm text-gray-500">Loading test parameters…</p>
      ) : (
        <section>
          <h3 className="text-sm font-semibold text-gray-900 mb-2">
            Results{!definition && <span className="font-normal text-gray-500"> (no parameter list for this test: add rows as needed)</span>}
          </h3>
          <div className="space-y-3">
            {rows.map((row, index) => {
              const flag = shownFlag(row);
              const range = rangeText(row.reference_range, gender, age);
              return (
                <div key={index} className="grid grid-cols-1 sm:grid-cols-12 gap-2 items-start border border-gray-200 rounded-md p-3">
                  <div className="sm:col-span-4">
                    {row.fixed ? (
                      <p className="text-sm font-medium text-gray-900 pt-2">
                        {row.name}{row.unit && <span className="text-gray-500"> ({row.unit})</span>}
                      </p>
                    ) : (
                      <input className={inputClass} value={row.name} onChange={(e) => update(index, 'name', e.target.value)} placeholder="Parameter" aria-label="Parameter name" />
                    )}
                    {range && <p className="text-xs text-gray-500 mt-1">Reference {range}{row.unit ? ` ${row.unit}` : ''}</p>}
                  </div>
                  <div className="sm:col-span-3">
                    {Array.isArray(row.options) && row.options.length ? (
                      <select
                        className={inputClass}
                        value={row.value}
                        onChange={(e) => update(index, 'value', e.target.value)}
                        aria-label={`Value for ${row.name || 'parameter'}`}
                      >
                        {!row.options.includes(row.value) && <option value={row.value}>{row.value || 'Choose…'}</option>}
                        {row.options.map((o) => <option key={o} value={o}>{o}</option>)}
                      </select>
                    ) : (
                      <input
                        className={inputClass}
                        value={row.value}
                        inputMode="decimal"
                        onChange={(e) => update(index, 'value', e.target.value)}
                        placeholder="Value"
                        aria-label={`Value for ${row.name || 'parameter'}`}
                      />
                    )}
                  </div>
                  {!row.fixed && (
                    <div className="sm:col-span-1">
                      <input className={inputClass} value={row.unit} onChange={(e) => update(index, 'unit', e.target.value)} placeholder="Unit" aria-label="Unit" />
                    </div>
                  )}
                  <div className="sm:col-span-2">
                    <select className={inputClass} value={row.flag} onChange={(e) => update(index, 'flag', e.target.value)} aria-label={`Flag for ${row.name || 'parameter'}`}>
                      {FLAG_OPTIONS.map((o) => (
                        <option key={o.value} value={o.value}>{o.value === '' && flag ? `Auto (${flag})` : o.label}</option>
                      ))}
                    </select>
                  </div>
                  <div className={row.fixed ? 'sm:col-span-3' : 'sm:col-span-2'}>
                    <input className={inputClass} value={row.notes} onChange={(e) => update(index, 'notes', e.target.value)} placeholder="Comment" aria-label={`Comment for ${row.name || 'parameter'}`} />
                  </div>
                  <div className="sm:col-span-12 flex items-center justify-between">
                    {flag && flag !== 'N' ? (
                      <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${FLAG_STYLES[flag] || 'bg-orange-100 text-orange-800'}`}>{flag}</span>
                    ) : <span />}
                    {!row.fixed && (
                      <button type="button" onClick={() => removeRow(index)} className="text-sm text-red-600 hover:underline min-h-11 sm:min-h-0 px-2">Remove</button>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
          <Button type="button" variant="outline" size="sm" onClick={addRow} className="mt-3">Add a result row</Button>
        </section>
      )}

      <div>
        <label htmlFor="lab-tech-notes" className="block text-sm font-semibold text-gray-900 mb-1">Lab notes</label>
        <textarea id="lab-tech-notes" rows={3} className={inputClass} value={labNotes} onChange={(e) => setLabNotes(e.target.value)} placeholder="Method, sample condition, comments for the doctor…" />
      </div>

      <label className="flex items-center gap-2 text-sm text-gray-700 min-h-11">
        <input type="checkbox" className="size-5" checked={verify} onChange={(e) => setVerify(e.target.checked)} />
        Results checked and verified
      </label>

      {anyCritical && (
        <p className="rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800">
          Critical value. The requesting doctor is alerted when you save. Phone them as well if your lab's policy requires it.
        </p>
      )}
      {error && <p className="text-sm text-red-600">{error}</p>}

      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Button type="button" variant="secondary" onClick={onCancel} disabled={loading} className="w-full sm:w-auto justify-center">Cancel</Button>
        <Button type="submit" variant="primary" disabled={loading || !loaded} className="w-full sm:w-auto justify-center">
          {loading ? 'Saving…' : 'Save results and notify'}
        </Button>
      </div>
    </form>
  );
};

export default LabResultsForm;
