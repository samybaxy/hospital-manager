import React, { useEffect, useState } from 'react';
import Card from '../Card';
import Button from '../Button';
import { api } from '../../services/apiService';
import { errorMessage, inputClass } from './billingUtils';

/**
 * Settings → Fees & prices: what the cash desk charges automatically
 * (consultation when an appointment is booked, registration for a new patient,
 * each lab test when a doctor requests it). 0 means no automatic charge.
 */
const FeesSettings = () => {
  const [fees, setFees] = useState(null);
  const [tests, setTests] = useState([]);
  const [filter, setFilter] = useState('');
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState(null);
  const [error, setError] = useState(null);

  const apply = (data) => {
    setFees({ consultation_fee: String(data.fees.consultation_fee), registration_fee: String(data.fees.registration_fee) });
    setTests(data.lab_tests.map((t) => ({ ...t, price: String(t.price) })));
  };

  useEffect(() => {
    api.get('/billing/prices').then(({ data }) => apply(data)).catch(() => setError('Could not load fees and prices.'));
  }, []);

  const save = async (e) => {
    e.preventDefault();
    setSaving(true);
    setMessage(null);
    setError(null);
    try {
      const { data } = await api.put('/billing/prices', {
        fees: { consultation_fee: fees.consultation_fee || 0, registration_fee: fees.registration_fee || 0 },
        lab_tests: tests.map((t) => ({ id: t.id, price: t.price === '' ? 0 : t.price })),
      });
      apply(data);
      setMessage('Saved. New charges use these prices; bills already raised keep theirs.');
    } catch (err) {
      setError(errorMessage(err, 'Could not save the prices.'));
    } finally {
      setSaving(false);
    }
  };

  const shown = tests.filter((t) => !filter || `${t.name} ${t.code}`.toLowerCase().includes(filter.toLowerCase()));

  return (
    <Card title="Fees & prices">
      <p className="-mt-1 pb-4 text-sm text-gray-500">
        Charges the cash desk collects. They are added to the patient&apos;s bill automatically: the consultation fee when an
        appointment is booked, the registration fee when the OPD registers a patient, and a lab test&apos;s price when a doctor
        requests it. Set 0 for no charge.
      </p>
      {message && <div role="status" className="mb-3 rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{message}</div>}
      {error && <div role="alert" className="mb-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}
      {!fees ? (
        <p className="py-6 text-center text-gray-500">Loading…</p>
      ) : (
        <form onSubmit={save} className="space-y-5">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="text-sm">
              <span className="block font-medium text-gray-700 mb-1">Consultation fee (₦)</span>
              <input type="number" min="0" step="0.01" className={inputClass} value={fees.consultation_fee} onChange={(e) => setFees((f) => ({ ...f, consultation_fee: e.target.value }))} />
            </label>
            <label className="text-sm">
              <span className="block font-medium text-gray-700 mb-1">Registration (card) fee (₦)</span>
              <input type="number" min="0" step="0.01" className={inputClass} value={fees.registration_fee} onChange={(e) => setFees((f) => ({ ...f, registration_fee: e.target.value }))} />
            </label>
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2 pb-2">
              <span className="text-sm font-medium text-gray-700">Lab test prices (₦)</span>
              {tests.length > 8 && (
                <input type="search" value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Filter tests" className={`${inputClass} sm:ml-auto sm:w-56`} aria-label="Filter lab tests" />
              )}
            </div>
            {tests.length === 0 ? (
              <p className="text-sm text-gray-500">No lab tests in the catalogue.</p>
            ) : (
              <ul className="max-h-96 overflow-y-auto divide-y divide-gray-100 rounded border border-gray-200">
                {shown.map((t) => (
                  <li key={t.id} className="flex items-center gap-3 px-3 py-2">
                    <span className="min-w-0 flex-1 text-sm">{t.name} <span className="text-xs text-gray-400">{t.code}</span></span>
                    <input
                      type="number" min="0" step="0.01" value={t.price} aria-label={`Price of ${t.name}`}
                      onChange={(e) => setTests((list) => list.map((x) => (x.id === t.id ? { ...x, price: e.target.value } : x)))}
                      className="w-32 min-h-11 sm:min-h-9 rounded-md border border-gray-300 px-2 text-right text-sm"
                    />
                  </li>
                ))}
              </ul>
            )}
          </div>
          <Button type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save prices'}</Button>
        </form>
      )}
    </Card>
  );
};

export default FeesSettings;
