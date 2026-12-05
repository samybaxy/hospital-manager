import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../services/apiService';

const POLL_MS = 15000;

/**
 * A short two-note chime for new notifications. Browsers only allow sound after
 * the user has interacted with the page, so this fails silently before that.
 */
let audioCtx = null;
const ping = () => {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return;
    audioCtx = audioCtx || new Ctx();
    if (audioCtx.state === 'suspended') audioCtx.resume();
    const now = audioCtx.currentTime;
    [[880, 0], [1320, 0.16]].forEach(([freq, at]) => {
      const osc = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.type = 'sine';
      osc.frequency.value = freq;
      gain.gain.setValueAtTime(0.0001, now + at);
      gain.gain.exponentialRampToValueAtTime(0.18, now + at + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + at + 0.3);
      osc.connect(gain).connect(audioCtx.destination);
      osc.start(now + at);
      osc.stop(now + at + 0.32);
    });
  } catch (e) {
    // No sound available: the toast and badge still show
  }
};

/**
 * Header bell with the unread count. Checks every 15 seconds (and when the tab
 * comes back into view); when new notifications arrive it shows the newest one
 * as a toast (kept until dismissed, so a doctor with a patient doesn't miss it) and fires a "hm:new-notifications" window event, which the doctor's
 * dashboard uses to refresh its appointments.
 */
const NotificationBell = () => {
  const [count, setCount] = useState(0);
  const [toast, setToast] = useState(null);
  const last = useRef(null); // null until the first check: no toast for old notifications

  const check = useCallback(async () => {
    try {
      const { data } = await api.get('/notifications/unread');
      const next = Number((data && data.count) || 0);
      if (last.current !== null && next > last.current) {
        window.dispatchEvent(new CustomEvent('hm:new-notifications', { detail: { count: next } }));
        ping();
        try {
          const { data: list } = await api.get('/notifications', { page: 1, per_page: 1 });
          const newest = list && list.data && list.data[0];
          if (newest) setToast({ title: newest.title || 'New notification', message: newest.message || '', type: newest.type, ref: newest.reference_id });
        } catch (e) {
          setToast({ title: 'New notification', message: '' });
        }
      }
      last.current = next;
      setCount(next);
    } catch (e) {
      // Offline or signed out: try again on the next tick
    }
  }, []);

  useEffect(() => {
    check();
    const id = setInterval(check, POLL_MS);
    const onVisible = () => document.visibilityState === 'visible' && check();
    document.addEventListener('visibilitychange', onVisible);
    // Reading notifications elsewhere lowers the count straight away
    window.addEventListener('hm:notifications-read', check);
    return () => {
      clearInterval(id);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('hm:notifications-read', check);
    };
  }, [check]);

  return (
    <>
      <Link
        to="/notifications"
        className="inline-flex items-center justify-center size-11 rounded-full text-primary-600 hover:text-primary-800 hover:bg-primary-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 relative transition-colors duration-200"
      >
        <span className="sr-only">{count ? `${count} unread notifications` : 'View notifications'}</span>
        <svg className="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
        </svg>
        {count > 0 && (
          <span className="absolute top-1 right-1 min-w-5 h-5 px-1 rounded-full bg-red-600 text-white text-[11px] font-semibold leading-5 text-center" aria-hidden="true">
            {count > 99 ? '99+' : count}
          </span>
        )}
      </Link>

      {toast && (
        <div
          role="status"
          aria-live="polite"
          className="fixed z-50 right-3 left-3 sm:left-auto sm:w-96 top-[calc(var(--hm-top-offset,0px)+4.5rem)] rounded-lg border border-blue-200 bg-white shadow-lg p-4"
        >
          <div className="flex items-start gap-3">
            <span className="mt-0.5 size-2.5 shrink-0 rounded-full bg-blue-600" aria-hidden="true"></span>
            <div className="min-w-0 flex-1">
              <p className="font-semibold text-gray-900">{toast.title}</p>
              {toast.message && <p className="mt-1 text-sm text-gray-700 break-words">{toast.message}</p>}
              {String(toast.type || '').startsWith('lab_') && toast.ref ? (
                <Link to={`/lab-investigations?view=${toast.ref}`} onClick={() => setToast(null)} className="mt-2 inline-flex min-h-11 items-center text-sm font-medium text-blue-600 hover:text-blue-800">
                  {toast.type === 'lab_request' ? 'Open the request' : 'Open the report'}
                </Link>
              ) : (
                <Link to="/notifications" onClick={() => setToast(null)} className="mt-2 inline-flex min-h-11 items-center text-sm font-medium text-blue-600 hover:text-blue-800">
                  View notifications
                </Link>
              )}
            </div>
            <button
              type="button"
              onClick={() => setToast(null)}
              aria-label="Dismiss"
              className="inline-flex size-11 -mr-2 -mt-2 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100"
            >
              <svg className="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
          </div>
        </div>
      )}
    </>
  );
};

export default NotificationBell;
