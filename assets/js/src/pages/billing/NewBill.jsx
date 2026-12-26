import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import Card from '../../components/Card';
import Button from '../../components/Button';
import { api } from '../../services/apiService';
import { money, errorMessage, inputClass } from '../../components/billing/billingUtils';
import { ChargeEditor } from './BillView';

/**
 * A bill for charges taken at the desk (drugs, procedures, a lab test the doctor
 * asked for on paper). Charges go on the patient's open bill for today, if any.
 */
const NewBill = () => {
  const navigate = useNavigate();
  const [search, setSearch] = useState('');
  const [results, setResults] = useState(null);
  const [patient, setPatient] = useState(null);
  const [items, setItems] = useState([]);
  const [prices, setPrices] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => { api.get('/billing/prices').then(({ data }) => setPrices(data)).catch(() => {}); }, []);

  useEffect(() => {
    const q = search.trim();
    if (q.length < 2) { setResults(null); return undefined; }
    let alive = true;
    const id = setTimeout(() => {
      api.get('/billing/patients', { search: q })
        .then(({ data }) => alive && setResults(data))
        .catch(() => alive && setResults([]));
    }, 250);
    return () => { alive = false; clearTimeout(id); };
  }, [search]);

  const addItem = (item, reset) => {
    const test = item.lab_test_id && prices ? prices.lab_tests.find((t) => t.id === item.lab_test_id) : null;
    const price = Number(item.unit_price);
    if (!price || price <= 0) { setError('Enter a price above 0.'); return; }
    setError(null);
    setItems((list) => [...list, { ...item, label: test ? `Lab test: ${test.name}` : item.description, amount: price * (item.quantity || 1) }]);
    reset();
  };

  const total = items.reduce((sum, i) => sum + i.amount, 0);

  const create = async () => {
    setBusy(true);
    setError(null);
    try {
      const { data } = await api.post('/billing/bills', {
        patient_id: patient.id,
        items: items.map(({ label, amount, ...rest }) => rest),
      });
      navigate(`/billing/bills/${data.id}`);
    } catch (err) {
      setError(errorMessage(err, 'The bill could not be created.'));
      setBusy(false);
    }
  };

  return (
    <div className="space-y-6 max-w-3xl">
      <Link to="/billing" className="text-sm text-blue-600 hover:text-blue-800">← Back to Billing</Link>
      <h1 className="text-2xl font-bold text-gray-900">New Bill</h1>

      <Card title="1. Patient">
        {patient ? (
          <div className="flex items-center gap-3">
            <span className="min-w-0 flex-1">
              <span className="block font-medium">{patient.name} <span className="text-xs text-gray-500">#{patient.id}</span></span>
              <span className="block text-xs text-gray-500">
                {[patient.phone, patient.gender, patient.age ? `${patient.age}y` : null, patient.hmo_name].filter(Boolean).join(' · ')}
              </span>
            </span>
            <Button variant="outline" size="sm" onClick={() => { setPatient(null); setSearch(''); }}>Change</Button>
          </div>
        ) : (
          <>
            <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} className={inputClass} autoFocus
              placeholder="Type the patient's name, phone or patient number" aria-label="Find a patient" />
            {results && (
              results.length === 0 ? (
                <p className="pt-3 text-sm text-gray-500">No registered patient matches. Patients are registered at the OPD.</p>
              ) : (
                <ul className="mt-2 divide-y divide-gray-100 rounded border border-gray-200">
                  {results.map((p) => (
                    <li key={p.id}>
                      <button type="button" onClick={() => setPatient(p)} className="flex w-full min-h-11 items-center gap-2 px-3 py-2 text-left hover:bg-gray-50">
                        <span className="flex-1">
                          <span className="block font-medium">{p.name} <span className="text-xs text-gray-500">#{p.id}</span></span>
                          <span className="block text-xs text-gray-500">{[p.phone, p.gender, p.age ? `${p.age}y` : null, p.hmo_name].filter(Boolean).join(' · ')}</span>
                        </span>
                        <span className="text-sm text-blue-600">Select</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )
            )}
          </>
        )}
      </Card>

      <Card title="2. Charges">
        {items.length > 0 && (
          <ul className="divide-y divide-gray-100 pb-3">
            {items.map((i, n) => (
              <li key={n} className="flex items-center gap-3 py-2 text-sm">
                <span className="flex-1">{i.label}{i.quantity > 1 ? ` × ${i.quantity}` : ''}</span>
                <span className="font-medium">{money(i.amount)}</span>
                <button type="button" onClick={() => setItems((list) => list.filter((_, k) => k !== n))} className="min-h-11 sm:min-h-0 text-xs text-red-600 hover:text-red-800">Remove</button>
              </li>
            ))}
            <li className="flex items-center justify-between py-2 font-bold"><span>Total</span><span>{money(total)}</span></li>
          </ul>
        )}
        <ChargeEditor prices={prices} onAdd={addItem} busy={busy} />
      </Card>

      {error && <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <div className="flex justify-end gap-2">
        <Link to="/billing"><Button variant="outline">Cancel</Button></Link>
        <Button onClick={create} disabled={!patient || items.length === 0 || busy}>
          {busy ? 'Creating…' : `Create bill${items.length ? ` · ${money(total)}` : ''}`}
        </Button>
      </div>
    </div>
  );
};

export default NewBill;
