import React from 'react';
import { api } from '../../services/apiService';
import { METHODS, inputClass, EMAIL_NOTE } from './billingUtils';
import { ProofPicker } from './PaymentProofs';

const REFERENCE_FIELD = {
  cash: { label: 'Hospital receipt number', placeholder: 'Number on the receipt given to the patient' },
  pos: { label: 'Receipt number on the POS slip', placeholder: 'e.g. RRN or STAN' },
  transfer: { label: 'Transaction number on the transfer receipt', placeholder: 'e.g. session ID / reference' },
};

/** How the patient paid: method, the slip/transfer number, and a photo of it. */
export const PaymentFields = ({ method, setMethod, reference, setReference, proofs, setProofs, busy }) => (
  <>
    <fieldset>
      <legend className="text-sm text-gray-600 mb-1">Paid by</legend>
      <div className="grid grid-cols-2 gap-2">
        {METHODS.map((m) => (
          <label key={m.value} className={`flex min-h-11 cursor-pointer items-center justify-center rounded-md border px-2 text-sm font-medium ${method === m.value ? 'border-primary-600 bg-primary-50 text-primary-700' : 'border-gray-300 bg-white text-gray-700'}`}>
            <input type="radio" name="method" value={m.value} checked={method === m.value} onChange={() => setMethod(m.value)} className="sr-only" />
            {m.label}
          </label>
        ))}
      </div>
    </fieldset>
    {method === 'hmo' ? (
      <p className="text-sm text-gray-500">Covered by the patient&apos;s HMO: nothing more is needed.</p>
    ) : (
      <label className="block text-sm">
        <span className="block text-gray-600 mb-1">
          {REFERENCE_FIELD[method].label}{method === 'cash' && <span className="text-red-600"> *</span>}
        </span>
        <input value={reference} onChange={(e) => setReference(e.target.value)} className={inputClass} maxLength={100}
          placeholder={REFERENCE_FIELD[method].placeholder} required={method === 'cash'} />
        <span className="block pt-1 text-xs text-gray-500">Checked against earlier payments: the same number can&apos;t be used twice.</span>
      </label>
    )}
    <div className="text-sm">
      <span className="block text-gray-600 mb-1">
        {method === 'pos' || method === 'transfer' ? 'Photo of the slip or receipt' : 'Photo or document (optional)'}
      </span>
      <ProofPicker files={proofs} onChange={setProofs} disabled={busy} />
      {(method === 'pos' || method === 'transfer') && <span className="block pt-1 text-xs text-gray-500">Give the number, a photo, or both.</span>}
    </div>
  </>
);

/** Why the payment can't be saved yet, or null. */
export const paymentProblem = ({ amount, method, reference, proofs }, balance) => {
  const value = Number(amount);
  if (!value || value <= 0) return 'Enter the amount received.';
  if (balance != null && value > balance + 0.001) return 'That is more than the balance.';
  if (method === 'cash' && !reference.trim()) return 'Enter the number on the hospital receipt given to the patient.';
  if ((method === 'pos' || method === 'transfer') && !reference.trim() && proofs.length === 0) {
    return `Enter the receipt or transaction number from the ${method === 'pos' ? 'POS slip' : 'transfer receipt'}, or attach a photo of it.`;
  }
  return null;
};

/** Record the payment; resolves to the route and state for its receipt. */
export const submitPayment = async (billId, { amount, method, reference, proofs }) => {
  const form = new FormData();
  form.append('amount', String(Number(amount)));
  form.append('method', method);
  form.append('reference', method === 'hmo' ? '' : reference.trim());
  proofs.forEach((f) => form.append('proofs[]', f, f.name));
  const { data } = await api.upload(`/billing/bills/${billId}/payments`, form);
  const proofNote = data.proof_errors && data.proof_errors.length ? ` Some proof files were not saved: ${data.proof_errors.join(' ')}` : '';
  return [`/billing/receipts/${data.payment.id}`, { state: { justPaid: true, emailNote: (EMAIL_NOTE[data.patient_email] || '') + proofNote } }];
};
