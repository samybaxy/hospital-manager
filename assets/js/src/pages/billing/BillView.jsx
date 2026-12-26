import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import Card from '../../components/Card';
import Button from '../../components/Button';
import { api } from '../../services/apiService';
import { useUserAccess } from '../../hooks/useUserAccess';
import { money, METHODS, BillStatus, dateTime, errorMessage, inputClass, EMAIL_NOTE } from '../../components/billing/billingUtils';
import { ProofPicker, ProofList } from '../../components/billing/PaymentProofs';

/** Add a charge: a lab test from the price list, or anything typed at the desk. */
export const ChargeEditor = ({ prices, onAdd, busy }) => {
  const [mode, setMode] = useState('custom');
  const [labTestId, setLabTestId] = useState('');
  const [description, setDescription] = useState('');
  const [quantity, setQuantity] = useState(1);
  const [price, setPrice] = useState('');

  const tests = (prices && prices.lab_tests) || [];
  const pickTest = (id) => {
    setLabTestId(id);
    const t = tests.find((x) => String(x.id) === String(id));
    setPrice(t && t.price ? String(t.price) : '');
  };

  const submit = (e) => {
    e.preventDefault();
    const item = mode === 'lab'
      ? { lab_test_id: Number(labTestId), quantity: Number(quantity) || 1, unit_price: price }
      : { description: description.trim(), quantity: Number(quantity) || 1, unit_price: price };
    onAdd(item, () => { setDescription(''); setLabTestId(''); setPrice(''); setQuantity(1); });
  };

  return (
    <form onSubmit={submit} className="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
      <div className="flex gap-2 text-sm">
        {[['custom', 'Other charge'], ['lab', 'Lab test']].map(([v, l]) => (
          <button key={v} type="button" onClick={() => setMode(v)} aria-pressed={mode === v}
            className={`min-h-11 sm:min-h-9 rounded-full px-3 font-medium ${mode === v ? 'bg-primary-600 text-white' : 'bg-white text-gray-700 border border-gray-200'}`}>{l}</button>
        ))}
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-6 gap-3">
        <label className="sm:col-span-3 text-sm">
          <span className="block text-gray-600 mb-1">{mode === 'lab' ? 'Test' : 'Description'}</span>
          {mode === 'lab' ? (
            <select value={labTestId} onChange={(e) => pickTest(e.target.value)} className={inputClass} required>
              <option value="">Choose a test…</option>
              {tests.map((t) => <option key={t.id} value={t.id}>{t.name}{t.price ? ` — ${money(t.price)}` : ' — no price set'}</option>)}
            </select>
          ) : (
            <input value={description} onChange={(e) => setDescription(e.target.value)} className={inputClass} placeholder="e.g. Injection, dressing, drugs" required maxLength={255} />
          )}
        </label>
        <label className="text-sm">
          <span className="block text-gray-600 mb-1">Qty</span>
          <input type="number" min="1" max="1000" value={quantity} onChange={(e) => setQuantity(e.target.value)} className={inputClass} />
        </label>
        <label className="sm:col-span-2 text-sm">
          <span className="block text-gray-600 mb-1">Unit price (₦)</span>
          <input type="number" min="0" step="0.01" value={price} onChange={(e) => setPrice(e.target.value)} className={inputClass} required />
        </label>
      </div>
      <div className="flex justify-end">
        <Button type="submit" variant="outline" disabled={busy}>Add charge</Button>
      </div>
    </form>
  );
};

/**
 * One bill: the patient, the charges, the payments, and the payment form.
 * After a payment the receipt opens, ready to print (and is emailed to the patient).
 */
const BillView = () => {
  const { billId } = useParams();
  const navigate = useNavigate();
  const { hasAccess } = useUserAccess();
  const [bill, setBill] = useState(null);
  const [prices, setPrices] = useState(null);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);
  const [adding, setAdding] = useState(false);
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('cash');
  const [reference, setReference] = useState('');
  const [proofs, setProofs] = useState([]);
  const [payError, setPayError] = useState(null);

  const load = useCallback(() => {
    api.get(`/billing/bills/${billId}`)
      .then(({ data }) => { setBill(data); setAmount(data.balance > 0 ? String(data.balance) : ''); })
      .catch((err) => setError(errorMessage(err, 'Could not load this bill.')));
  }, [billId]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => { api.get('/billing/prices').then(({ data }) => setPrices(data)).catch(() => {}); }, []);

  const addCharge = async (item, reset) => {
    setBusy(true);
    setError(null);
    try {
      const { data } = await api.post(`/billing/bills/${billId}/items`, item);
      setBill(data);
      setAmount(data.balance > 0 ? String(data.balance) : '');
      reset();
      setAdding(false);
    } catch (err) {
      setError(errorMessage(err, 'The charge could not be added.'));
    } finally {
      setBusy(false);
    }
  };

  const removeCharge = async (item) => {
    if (!window.confirm(`Remove "${item.description}" (${money(item.amount)}) from this bill?`)) return;
    setBusy(true);
    setError(null);
    try {
      const { data } = await api.delete(`/billing/bills/${billId}/items/${item.id}`);
      setBill(data);
      setAmount(data.balance > 0 ? String(data.balance) : '');
    } catch (err) {
      setError(errorMessage(err, 'The charge could not be removed.'));
    } finally {
      setBusy(false);
    }
  };

  const pay = async (e) => {
    e.preventDefault();
    setPayError(null);
    const value = Number(amount);
    if (!value || value <= 0) { setPayError('Enter the amount received.'); return; }
    if (value > bill.balance) { setPayError(`The amount is more than the balance of ${money(bill.balance)}.`); return; }
    if (method !== 'cash' && !reference.trim() && proofs.length === 0) {
      setPayError(method === 'hmo'
        ? 'Enter the HMO authorisation code, or attach a photo of the authorisation.'
        : `Enter the receipt or transaction number from the ${method === 'pos' ? 'POS slip' : 'transfer receipt'}, or attach a photo of it.`);
      return;
    }
    setBusy(true);
    try {
      const form = new FormData();
      form.append('amount', String(value));
      form.append('method', method);
      form.append('reference', reference.trim());
      proofs.forEach((f) => form.append('proofs[]', f, f.name));
      const { data } = await api.upload(`/billing/bills/${billId}/payments`, form);
      const proofNote = data.proof_errors && data.proof_errors.length ? ` Some proof files were not saved: ${data.proof_errors.join(' ')}` : '';
      navigate(`/billing/receipts/${data.payment.id}`, { state: { justPaid: true, emailNote: (EMAIL_NOTE[data.patient_email] || '') + proofNote } });
    } catch (err) {
      setPayError(errorMessage(err, 'The payment could not be saved.'));
      setBusy(false);
    }
  };

  const voidPayment = async (p) => {
    const reason = window.prompt(`Void receipt ${p.receipt_number} (${money(p.amount)})? Give the reason:`);
    if (reason === null) return;
    if (!reason.trim()) { setError('A reason is needed to void a payment.'); return; }
    setBusy(true);
    try {
      const { data } = await api.post(`/billing/payments/${p.id}/void`, { reason: reason.trim() });
      setBill(data.bill);
      setAmount(data.bill.balance > 0 ? String(data.bill.balance) : '');
      setNotice(`Receipt ${p.receipt_number} was voided.`);
    } catch (err) {
      setError(errorMessage(err, 'The payment could not be voided.'));
    } finally {
      setBusy(false);
    }
  };

  if (error && !bill) {
    return (
      <div className="space-y-4">
        <Link to="/billing" className="text-sm text-blue-600 hover:text-blue-800">← Back to Billing</Link>
        <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>
      </div>
    );
  }
  if (!bill) return <p className="py-10 text-center text-gray-500">Loading…</p>;

  const items = bill.items.filter((i) => i.status === 'active');
  const removed = bill.items.filter((i) => i.status !== 'active');
  const canPay = bill.balance > 0;

  return (
    <div className="space-y-6">
      <Link to="/billing" className="text-sm text-blue-600 hover:text-blue-800">← Back to Billing</Link>

      <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 flex flex-wrap items-center gap-2">
            {bill.patient_name} <BillStatus status={bill.status} />
          </h1>
          <p className="text-sm text-gray-500">
            Patient #{bill.patient_id}
            {bill.patient_phone ? ` · ${bill.patient_phone}` : ''}
            {bill.patient_gender ? ` · ${bill.patient_gender}` : ''}
            {bill.patient_age ? `, ${bill.patient_age}y` : ''}
            {bill.hmo_name ? ` · ${bill.hmo_name}${bill.hmo_number ? ` (${bill.hmo_number})` : ''}` : ''}
          </p>
          <p className="text-xs text-gray-400">{bill.bill_number} · opened {dateTime(bill.created_at)}</p>
        </div>
        <div className="grid grid-cols-3 gap-2 text-center">
          <div className="rounded bg-white p-2 shadow-sm"><span className="block text-xs text-gray-500">Total</span><span className="font-bold">{money(bill.total)}</span></div>
          <div className="rounded bg-white p-2 shadow-sm"><span className="block text-xs text-gray-500">Paid</span><span className="font-bold text-emerald-700">{money(bill.paid)}</span></div>
          <div className="rounded bg-white p-2 shadow-sm"><span className="block text-xs text-gray-500">Balance</span><span className={`font-bold ${bill.balance > 0 ? 'text-red-700' : 'text-gray-900'}`}>{money(bill.balance)}</span></div>
        </div>
      </div>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}
      {notice && <div className="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{notice}</div>}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2 space-y-6">
          <Card title="Charges">
            {items.length === 0 ? (
              <p className="py-4 text-center text-gray-500">No charges on this bill.</p>
            ) : (
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-xs uppercase text-gray-500 border-b">
                    <th className="py-2 font-medium">Item</th>
                    <th className="py-2 font-medium text-right">Qty</th>
                    <th className="py-2 font-medium text-right hidden sm:table-cell">Price</th>
                    <th className="py-2 font-medium text-right">Amount</th>
                    <th className="py-2"><span className="sr-only">Remove</span></th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {items.map((i) => (
                    <tr key={i.id}>
                      <td className="py-2 pr-2 break-words">{i.description}</td>
                      <td className="py-2 text-right">{i.quantity}</td>
                      <td className="py-2 text-right hidden sm:table-cell">{money(i.unit_price)}</td>
                      <td className="py-2 text-right font-medium">{money(i.amount)}</td>
                      <td className="py-2 pl-2 text-right">
                        <button type="button" onClick={() => removeCharge(i)} disabled={busy}
                          className="min-h-11 sm:min-h-0 px-1 text-xs text-red-600 hover:text-red-800" aria-label={`Remove ${i.description}`}>Remove</button>
                      </td>
                    </tr>
                  ))}
                </tbody>
                <tfoot>
                  <tr className="border-t font-bold"><td className="py-2" colSpan={3}>Total</td><td className="py-2 text-right">{money(bill.total)}</td><td /></tr>
                </tfoot>
              </table>
            )}
            {removed.length > 0 && (
              <p className="pt-2 text-xs text-gray-400">Removed: {removed.map((i) => `${i.description} (${money(i.amount)})`).join(', ')}</p>
            )}
            <div className="pt-3">
              {adding ? (
                <ChargeEditor prices={prices} onAdd={addCharge} busy={busy} />
              ) : (
                <Button variant="outline" onClick={() => setAdding(true)}>+ Add a charge</Button>
              )}
            </div>
          </Card>

          <Card title="Payments">
            {bill.payments.length === 0 ? (
              <p className="py-4 text-center text-gray-500">No payments yet.</p>
            ) : (
              <ul className="divide-y divide-gray-100">
                {bill.payments.map((p) => (
                  <li key={p.id} className="flex flex-wrap items-center gap-3 py-3 text-sm">
                    <span className="min-w-0 flex-1">
                      <span className={`block font-medium ${p.status === 'void' ? 'line-through text-gray-400' : 'text-gray-900'}`}>
                        {money(p.amount)} · {p.method_label}{p.reference ? ` (${p.reference})` : ''}
                      </span>
                      <span className="block text-xs text-gray-500">
                        {p.receipt_number} · {dateTime(p.received_at)}{p.received_by_name ? ` · by ${p.received_by_name}` : ''}
                      </span>
                      {p.status === 'void' && <span className="block text-xs text-red-700">Voided: {p.void_reason}</span>}
                      {p.method !== 'cash' && !p.reference && !(p.proofs || []).length && p.status === 'valid' && (
                        <span className="block text-xs font-medium text-amber-700">No receipt number or proof</span>
                      )}
                      <div className="pt-1">
                        <ProofList payment={p} onChange={(list) => setBill((b) => ({
                          ...b, payments: b.payments.map((x) => (x.id === p.id ? { ...x, proofs: list, proof_count: list.length } : x)),
                        }))} />
                      </div>
                    </span>
                    <Link to={`/billing/receipts/${p.id}`} className="text-blue-600 hover:text-blue-800 min-h-11 sm:min-h-0 inline-flex items-center">Receipt</Link>
                    {p.status === 'valid' && hasAccess('void_payments') && (
                      <button type="button" onClick={() => voidPayment(p)} disabled={busy} className="text-red-600 hover:text-red-800 min-h-11 sm:min-h-0">Void</button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>

        <Card title={canPay ? 'Take Payment' : 'Paid in full'}>
          {canPay ? (
            <form onSubmit={pay} className="space-y-4">
              <label className="block text-sm">
                <span className="block text-gray-600 mb-1">Amount received (₦)</span>
                <input type="number" min="0.01" step="0.01" max={bill.balance} value={amount} onChange={(e) => setAmount(e.target.value)} className={`${inputClass} text-lg font-semibold`} required />
                <span className="block pt-1 text-xs text-gray-500">Balance {money(bill.balance)}. A smaller amount is recorded as part payment.</span>
              </label>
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
              {method !== 'cash' && (
                <label className="block text-sm">
                  <span className="block text-gray-600 mb-1">
                    {method === 'hmo' ? 'HMO authorisation code' : method === 'pos' ? 'Receipt number on the POS slip' : 'Transaction number on the transfer receipt'}
                  </span>
                  <input value={reference} onChange={(e) => setReference(e.target.value)} className={inputClass} maxLength={100}
                    placeholder={method === 'pos' ? 'e.g. RRN or STAN' : method === 'transfer' ? 'e.g. session ID / reference' : 'Authorisation code'} />
                  <span className="block pt-1 text-xs text-gray-500">Checked against earlier payments: the same number can&apos;t be used twice.</span>
                </label>
              )}
              <div className="text-sm">
                <span className="block text-gray-600 mb-1">
                  Proof of payment {method === 'cash' ? '(optional)' : '— photo of the slip or receipt'}
                </span>
                <ProofPicker files={proofs} onChange={setProofs} disabled={busy} />
                {method !== 'cash' && <span className="block pt-1 text-xs text-gray-500">Give the number, a photo, or both.</span>}
              </div>
              {payError && <p className="text-sm text-red-700">{payError}</p>}
              <Button type="submit" variant="success" className="w-full" disabled={busy}>
                {busy ? 'Saving…' : `Receive ${money(Number(amount) || 0)}`}
              </Button>
            </form>
          ) : (
            <p className="text-sm text-gray-600">
              {bill.status === 'void' ? 'All charges on this bill were removed.' : 'Nothing is owed on this bill. Open a receipt from the payments list to print it again.'}
            </p>
          )}
        </Card>
      </div>
    </div>
  );
};

export default BillView;
