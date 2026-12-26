import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import Card from '../Card';
import Button from '../Button';
import { api } from '../../services/apiService';
import { money, dateTime, errorMessage, inputClass } from './billingUtils';

/**
 * Check a receipt someone presents: one of ours (RCT-000123, or just 123) or a
 * POS / transfer / HMO number recorded on a payment. Shows whether it is real,
 * still valid or voided, and what it paid for.
 */
const VerifyReceipt = () => {
  const [number, setNumber] = useState('');
  const [result, setResult] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);

  const check = async (e) => {
    e.preventDefault();
    if (!number.trim()) return;
    setBusy(true);
    setError(null);
    try {
      const { data } = await api.get('/billing/verify', { number: number.trim() });
      setResult(data);
    } catch (err) {
      setError(errorMessage(err, 'Could not check the receipt.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card title="Check a receipt">
      <p className="-mt-1 pb-3 text-sm text-gray-500">
        Enter a receipt number (e.g. RCT-000123) or the number on a POS slip, transfer receipt or HMO authorisation.
      </p>
      <form onSubmit={check} className="flex flex-col sm:flex-row gap-2">
        <input value={number} onChange={(e) => setNumber(e.target.value)} className={inputClass} placeholder="Receipt or slip number" aria-label="Receipt or slip number" autoFocus />
        <Button type="submit" disabled={busy || !number.trim()}>{busy ? 'Checking…' : 'Check'}</Button>
      </form>
      {error && <p className="pt-3 text-sm text-red-700">{error}</p>}
      {result && (
        result.matches.length === 0 ? (
          <div className="mt-4 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            <strong>No match.</strong> No payment in the system has the number {result.number}. Treat the receipt as not genuine until checked.
          </div>
        ) : (
          <ul className="mt-4 space-y-2">
            {result.matches.map((p) => {
              const valid = p.status === 'valid';
              return (
                <li key={p.id} className={`rounded-md border p-3 text-sm ${valid ? 'border-green-200 bg-green-50' : 'border-red-200 bg-red-50'}`}>
                  <p className={`font-semibold ${valid ? 'text-green-800' : 'text-red-800'}`}>
                    {valid ? '✓ Genuine payment' : '✗ This payment was voided'}
                    <span className="font-normal text-gray-600"> · matched on {p.matched_on === 'receipt_number' ? 'our receipt number' : `the ${p.method_label} number`}</span>
                  </p>
                  <p className="text-gray-800">
                    {money(p.amount)} by {p.method_label}{p.reference ? ` (${p.reference})` : ''} from <strong>{p.patient_name}</strong> (#{p.patient_id})
                  </p>
                  <p className="text-xs text-gray-600">
                    {p.receipt_number} · {p.bill_number} · {dateTime(p.received_at)}{p.received_by_name ? ` · by ${p.received_by_name}` : ''}
                    {p.proof_count ? ` · ${p.proof_count} proof file${p.proof_count === 1 ? '' : 's'}` : ' · no proof attached'}
                  </p>
                  {!valid && p.void_reason && <p className="text-xs text-red-700">Reason: {p.void_reason}</p>}
                  <Link to={`/billing/receipts/${p.id}`} className="mt-1 inline-flex min-h-11 sm:min-h-0 items-center text-xs font-medium text-blue-700 hover:underline">Open the receipt</Link>
                </li>
              );
            })}
          </ul>
        )
      )}
    </Card>
  );
};

export default VerifyReceipt;
