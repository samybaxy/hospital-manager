import React, { useEffect, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import Button from '../../components/Button';
import { api } from '../../services/apiService';
import { money, dateTime, errorMessage } from '../../components/billing/billingUtils';
import { ProofList } from '../../components/billing/PaymentProofs';

/** Hide everything but the receipt when printing (sidebar, header, buttons). */
const PRINT_CSS = `
@media print {
  body * { visibility: hidden !important; }
  #hm-receipt, #hm-receipt * { visibility: visible !important; }
  #hm-receipt { position: absolute; left: 0; top: 0; width: 100%; box-shadow: none !important; border: 0 !important; }
  .hm-no-print { display: none !important; }
}`;

/** A payment receipt, ready to print. Opened straight after taking a payment. */
const Receipt = () => {
  const { paymentId } = useParams();
  const location = useLocation();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    api.get(`/billing/payments/${paymentId}`)
      .then(({ data: body }) => setData(body))
      .catch((err) => setError(errorMessage(err, 'Could not load this receipt.')));
  }, [paymentId]);

  if (error) return <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>;
  if (!data) return <p className="py-10 text-center text-gray-500">Loading…</p>;

  const { payment: p, bill, hospital } = data;
  const justPaid = location.state && location.state.justPaid;
  const emailNote = location.state && location.state.emailNote;
  const items = bill.items.filter((i) => i.status === 'active');
  const voided = p.status === 'void';

  return (
    <div className="space-y-4 max-w-2xl mx-auto">
      <style>{PRINT_CSS}</style>
      <div className="hm-no-print flex flex-wrap items-center gap-2">
        <Link to={`/billing/bills/${bill.id}`} className="text-sm text-blue-600 hover:text-blue-800">← Back to the bill</Link>
        <span className="ml-auto flex gap-2">
          <Link to="/"><Button variant="outline">Cash desk</Button></Link>
          <Button onClick={() => window.print()} disabled={voided}>Print receipt</Button>
        </span>
      </div>

      {justPaid && (
        <div className="hm-no-print rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">
          Payment of <strong>{money(p.amount)}</strong> received.
          {bill.balance > 0 ? ` ${money(bill.balance)} is still owed on this bill.` : ' The bill is fully paid.'}
          {emailNote ? ` ${emailNote}` : ''}
        </div>
      )}

      <div id="hm-receipt" className="relative bg-white rounded-lg shadow-sm border border-gray-200 p-6 sm:p-8 text-gray-900">
        {voided && (
          <div className="absolute inset-0 flex items-center justify-center pointer-events-none">
            <span className="rotate-[-20deg] text-6xl font-black text-red-200 border-8 border-red-200 px-6">VOID</span>
          </div>
        )}
        <div className="text-center border-b border-gray-200 pb-4">
          <h1 className="text-xl font-bold uppercase tracking-wide">{hospital.name}</h1>
          {hospital.address && <p className="text-sm text-gray-600 whitespace-pre-line">{hospital.address}</p>}
          <p className="text-sm text-gray-600">{[hospital.phone, hospital.email].filter(Boolean).join(' · ')}</p>
          <p className="mt-3 text-lg font-semibold tracking-widest">PAYMENT RECEIPT</p>
        </div>

        <dl className="grid grid-cols-2 gap-x-4 gap-y-1 py-4 text-sm border-b border-gray-200">
          <dt className="text-gray-500">Receipt no.</dt><dd className="text-right font-semibold">{p.receipt_number}</dd>
          <dt className="text-gray-500">Date</dt><dd className="text-right">{dateTime(p.received_at)}</dd>
          <dt className="text-gray-500">Patient</dt><dd className="text-right">{bill.patient_name} (#{bill.patient_id})</dd>
          {bill.hmo_name && (<><dt className="text-gray-500">HMO</dt><dd className="text-right">{bill.hmo_name}{bill.hmo_number ? ` (${bill.hmo_number})` : ''}</dd></>)}
          <dt className="text-gray-500">Bill</dt><dd className="text-right">{bill.bill_number}</dd>
        </dl>

        <table className="w-full text-sm my-4">
          <thead>
            <tr className="text-left text-xs uppercase text-gray-500 border-b"><th className="py-1 font-medium">Item</th><th className="py-1 font-medium text-right">Amount</th></tr>
          </thead>
          <tbody>
            {items.map((i) => (
              <tr key={i.id}><td className="py-1 pr-2">{i.description}{i.quantity > 1 ? ` × ${i.quantity}` : ''}</td><td className="py-1 text-right">{money(i.amount)}</td></tr>
            ))}
          </tbody>
          <tfoot className="border-t">
            <tr><td className="pt-2 text-gray-500">Bill total</td><td className="pt-2 text-right">{money(bill.total)}</td></tr>
            <tr className="text-base font-bold"><td className="py-1">Amount paid</td><td className="py-1 text-right">{money(p.amount)}</td></tr>
            <tr><td className="text-gray-500">Paid by</td><td className="text-right">{p.method_label}{p.reference ? ` (${p.method === 'cash' ? 'hospital receipt ' : ''}${p.reference})` : ''}</td></tr>
            <tr><td className="text-gray-500">Balance on bill</td><td className="text-right font-semibold">{bill.balance > 0 ? money(bill.balance) : 'Fully paid'}</td></tr>
          </tfoot>
        </table>

        {voided && <p className="text-sm font-semibold text-red-700">This payment was voided{p.void_reason ? `: ${p.void_reason}` : ''}.</p>}

        <div className="mt-6 flex items-end justify-between text-xs text-gray-500">
          <span>Received by: <span className="text-gray-900">{p.received_by_name || '—'}</span></span>
          <span>Thank you.</span>
        </div>
      </div>

      <div className="hm-no-print rounded-lg border border-gray-200 bg-white p-4">
        <h2 className="text-sm font-semibold text-gray-900">Proof of payment</h2>
        <p className="pb-2 text-xs text-gray-500">
          {p.method === 'cash' ? 'Optional for cash.' : 'Photo or PDF of the POS slip, transfer receipt or HMO authorisation.'}
          {p.reference ? ` Number recorded: ${p.reference}.` : ''}
        </p>
        {!(p.proofs || []).length && <p className="pb-2 text-sm text-gray-500">None attached.</p>}
        <ProofList payment={p} onChange={(list) => setData((d) => ({ ...d, payment: { ...d.payment, proofs: list } }))} />
      </div>
    </div>
  );
};

export default Receipt;
