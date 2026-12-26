import React, { useEffect, useState } from 'react';
import Card from '../components/Card';
import Button from '../components/Button';
import { api } from '../services/apiService';
import FeesSettings from '../components/billing/FeesSettings';

const inputClass = 'block w-full min-h-11 rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';
const EMPTY = { name: '', phone: '', address: '', email: '' };

/**
 * Administrators: the hospital details shown in patient emails (appointment
 * confirmations), and a test email to check the site's mail is delivered.
 */
const Settings = () => {
  const [form, setForm] = useState(EMPTY);
  const [defaults, setDefaults] = useState({});
  const [lastError, setLastError] = useState(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [testing, setTesting] = useState(false);
  const [message, setMessage] = useState(null);
  const [error, setError] = useState(null);

  const apply = (body) => {
    setForm({ ...EMPTY, ...(body.saved || {}) });
    setDefaults(body.defaults || {});
    setLastError(body.last_mail_error || null);
  };

  useEffect(() => {
    api.get('/settings/hospital')
      .then(({ data }) => apply(data))
      .catch(() => setError('Could not load the settings.'))
      .finally(() => setLoading(false));
  }, []);

  const set = (field) => (e) => setForm((f) => ({ ...f, [field]: e.target.value }));

  const save = async (e) => {
    e.preventDefault();
    setSaving(true);
    setMessage(null);
    setError(null);
    try {
      const { data } = await api.put('/settings/hospital', form);
      apply(data);
      setMessage('Saved. New patient emails will show these details.');
    } catch (err) {
      setError((err.response && err.response.data && err.response.data.message) || 'Could not save the settings.');
    } finally {
      setSaving(false);
    }
  };

  const sendTest = async () => {
    setTesting(true);
    setMessage(null);
    setError(null);
    try {
      const { data } = await api.post('/settings/test-email');
      setMessage(`Test email sent to ${data.to}. Check the inbox (and the spam folder).`);
    } catch (err) {
      setError((err.response && err.response.data && err.response.data.message) || 'The test email could not be sent.');
    } finally {
      setTesting(false);
    }
  };

  return (
    <div className="space-y-6 max-w-3xl">
      <h1 className="text-2xl font-bold">Settings</h1>

      {message && <div role="status" className="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{message}</div>}
      {error && <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

      <Card title="Hospital details">
        <p className="-mt-1 pb-4 text-sm text-gray-500">
          Shown at the top and bottom of emails to patients, such as appointment confirmations. Leave a field blank to use the default.
        </p>
        {loading ? (
          <p className="py-6 text-center text-gray-500">Loading…</p>
        ) : (
          <form onSubmit={save} className="space-y-4">
            <div>
              <label htmlFor="hs-name" className="block text-sm font-medium text-gray-700 mb-1">Hospital name</label>
              <input id="hs-name" className={inputClass} value={form.name} onChange={set('name')} placeholder={defaults.name || 'Hospital name'} maxLength={300} />
              <p className="mt-1 text-xs text-gray-500">Blank uses the site title{defaults.name ? ` ("${defaults.name}")` : ''}.</p>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label htmlFor="hs-phone" className="block text-sm font-medium text-gray-700 mb-1">Phone</label>
                <input id="hs-phone" type="tel" className={inputClass} value={form.phone} onChange={set('phone')} placeholder="+234 …" maxLength={300} />
                <p className="mt-1 text-xs text-gray-500">Patients are told to call this number to change or cancel.</p>
              </div>
              <div>
                <label htmlFor="hs-email" className="block text-sm font-medium text-gray-700 mb-1">Contact email</label>
                <input id="hs-email" type="email" className={inputClass} value={form.email} onChange={set('email')} placeholder={defaults.email || 'info@example.com'} maxLength={300} />
                <p className="mt-1 text-xs text-gray-500">Blank uses the site admin email{defaults.email ? ` (${defaults.email})` : ''}.</p>
              </div>
            </div>
            <div>
              <label htmlFor="hs-address" className="block text-sm font-medium text-gray-700 mb-1">Address</label>
              <textarea id="hs-address" rows={2} className={inputClass} value={form.address} onChange={set('address')} placeholder="Street, town, state" maxLength={300} />
            </div>
            <div>
              <Button type="submit" variant="primary" disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
            </div>
          </form>
        )}
      </Card>

      <FeesSettings />

      <Card title="Email delivery">
        <p className="-mt-1 pb-4 text-sm text-gray-500">
          Sends a sample email, in the same design patients get, to your own address. If it doesn&apos;t arrive, check the site&apos;s SMTP settings (WP Mail SMTP).
        </p>
        <Button type="button" variant="secondary" onClick={sendTest} disabled={testing}>{testing ? 'Sending…' : 'Send me a test email'}</Button>
        {lastError && (
          <p className="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 break-words">
            Last failed email: {lastError.time}, to {lastError.to} ({lastError.subject}): {lastError.error}
          </p>
        )}
      </Card>
    </div>
  );
};

export default Settings;
