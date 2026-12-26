import React, { useEffect, useRef, useState } from 'react';
import Modal from '../Modal';
import { api } from '../../services/apiService';
import { errorMessage, dateTime } from './billingUtils';

export const MAX_PROOFS = 5;
const MAX_SIDE = 1600;

/**
 * Phone photos are often 4–12 MB: shrink to 1600px JPEG before upload (keeps
 * slips readable, uploads fast on mobile data). PDFs and images the browser
 * can't decode are sent as they are.
 */
export const shrinkImage = (file) => new Promise((resolve) => {
  if (!file.type.startsWith('image/') || file.size < 400 * 1024) { resolve(file); return; }
  const url = URL.createObjectURL(file);
  const img = new Image();
  img.onload = () => {
    const scale = Math.min(1, MAX_SIDE / Math.max(img.width, img.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(img.width * scale);
    canvas.height = Math.round(img.height * scale);
    canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
    URL.revokeObjectURL(url);
    canvas.toBlob((blob) => {
      if (!blob || blob.size >= file.size) { resolve(file); return; }
      resolve(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
    }, 'image/jpeg', 0.82);
  };
  img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
  img.src = url;
});

const isAccepted = (f) => /^image\/(jpeg|png|webp)$/.test(f.type) || f.type === 'application/pdf' || /\.(jpe?g|png|webp|pdf)$/i.test(f.name);

/**
 * Choose proof of payment: snap the POS slip / transfer receipt with the phone
 * camera, or pick a photo or PDF. Shows previews; calls onChange(files).
 */
export const ProofPicker = ({ files, onChange, max = MAX_PROOFS, disabled }) => {
  const cameraRef = useRef(null);
  const fileRef = useRef(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  const [previews, setPreviews] = useState([]);

  useEffect(() => {
    const urls = files.map((f) => (f.type.startsWith('image/') ? URL.createObjectURL(f) : null));
    setPreviews(urls);
    return () => urls.forEach((u) => u && URL.revokeObjectURL(u));
  }, [files]);

  const add = async (list) => {
    setError(null);
    const chosen = Array.from(list || []);
    if (!chosen.length) return;
    const bad = chosen.find((f) => !isAccepted(f));
    if (bad) { setError(`"${bad.name}" isn't a photo (JPG, PNG, WebP) or PDF.`); return; }
    if (files.length + chosen.length > max) { setError(`Attach at most ${max} files.`); return; }
    setBusy(true);
    const ready = await Promise.all(chosen.map(shrinkImage));
    setBusy(false);
    const big = ready.find((f) => f.size > 10 * 1024 * 1024);
    if (big) { setError(`"${big.name}" must be smaller than 10 MB.`); return; }
    onChange([...files, ...ready]);
  };

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        <button type="button" disabled={disabled || busy || files.length >= max} onClick={() => cameraRef.current && cameraRef.current.click()}
          className="inline-flex min-h-11 items-center gap-2 rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">
          <svg className="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z M15 13a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
          Take photo
        </button>
        <button type="button" disabled={disabled || busy || files.length >= max} onClick={() => fileRef.current && fileRef.current.click()}
          className="inline-flex min-h-11 items-center gap-2 rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">
          <svg className="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" /></svg>
          Upload file
        </button>
        {busy && <span className="self-center text-xs text-gray-500">Preparing…</span>}
      </div>
      {/* capture opens the rear camera on phones; on computers it acts as a file picker */}
      <input ref={cameraRef} type="file" accept="image/*" capture="environment" className="hidden"
        onChange={(e) => { add(e.target.files); e.target.value = ''; }} />
      <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp,application/pdf" multiple className="hidden"
        onChange={(e) => { add(e.target.files); e.target.value = ''; }} />
      {files.length > 0 && (
        <ul className="flex flex-wrap gap-2">
          {files.map((f, i) => (
            <li key={`${f.name}-${i}`} className="relative">
              {previews[i] ? (
                <img src={previews[i]} alt={f.name} className="size-20 rounded border border-gray-200 object-cover" />
              ) : (
                <span className="flex size-20 items-center justify-center rounded border border-gray-200 bg-gray-50 p-1 text-center text-xs text-gray-600 break-all">PDF<br />{f.name.slice(0, 18)}</span>
              )}
              <button type="button" onClick={() => onChange(files.filter((_, k) => k !== i))} aria-label={`Remove ${f.name}`}
                className="absolute -right-2 -top-2 flex size-7 items-center justify-center rounded-full bg-red-600 text-sm font-bold text-white shadow">×</button>
            </li>
          ))}
        </ul>
      )}
      {error && <p className="text-sm text-red-700">{error}</p>}
    </div>
  );
};

/** Open a stored proof: images in a viewer, PDFs in a new tab. */
const useProofViewer = () => {
  const [viewing, setViewing] = useState(null);
  const [loadError, setLoadError] = useState(null);

  const open = async (proof) => {
    setLoadError(null);
    const pdfTab = proof.is_image ? null : window.open('', '_blank');
    try {
      const { data } = await api.get(`/billing/proofs/${proof.id}`);
      if (proof.is_image) {
        setViewing({ ...proof, src: `data:${data.mime_type};base64,${data.data}` });
      } else {
        const bytes = Uint8Array.from(atob(data.data), (c) => c.charCodeAt(0));
        const url = URL.createObjectURL(new Blob([bytes], { type: data.mime_type }));
        if (pdfTab) pdfTab.location.href = url; else window.open(url, '_blank');
      }
    } catch (err) {
      if (pdfTab) pdfTab.close();
      setLoadError(errorMessage(err, 'Could not open the proof.'));
    }
  };
  return { viewing, setViewing, open, loadError };
};

/**
 * A payment's proof files: open, remove (who attached it, same day; or an
 * administrator), and attach more (camera or file).
 */
export const ProofList = ({ payment, onChange, canAdd = true }) => {
  const { viewing, setViewing, open, loadError } = useProofViewer();
  const [adding, setAdding] = useState(false);
  const [files, setFiles] = useState([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const proofs = payment.proofs || [];

  const upload = async () => {
    setBusy(true);
    setError(null);
    try {
      const form = new FormData();
      files.forEach((f) => form.append('proofs[]', f, f.name));
      const { data } = await api.upload(`/billing/payments/${payment.id}/proofs`, form);
      onChange(data.proofs);
      setFiles([]);
      setAdding(false);
    } catch (err) {
      setError(errorMessage(err, 'The proof could not be attached.'));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (proof) => {
    if (!window.confirm(`Remove "${proof.name}" from this payment?`)) return;
    setError(null);
    try {
      const { data } = await api.delete(`/billing/proofs/${proof.id}`);
      onChange(data.proofs);
    } catch (err) {
      setError(errorMessage(err, 'The proof could not be removed.'));
    }
  };

  return (
    <div className="space-y-2">
      {proofs.length > 0 && (
        <ul className="flex flex-wrap gap-2">
          {proofs.map((p) => (
            <li key={p.id} className="flex items-center gap-1 rounded border border-gray-200 bg-white pl-2 text-xs">
              <button type="button" onClick={() => open(p)} className="min-h-9 py-1 text-blue-700 hover:underline" title={`Attached by ${p.uploaded_by_name || 'unknown'}, ${dateTime(p.created_at)}`}>
                {p.is_image ? '📷' : '📄'} {p.name.length > 24 ? `${p.name.slice(0, 22)}…` : p.name}
              </button>
              <button type="button" onClick={() => remove(p)} aria-label={`Remove ${p.name}`} className="min-h-9 px-2 text-gray-400 hover:text-red-600">×</button>
            </li>
          ))}
        </ul>
      )}
      {canAdd && payment.status === 'valid' && proofs.length < MAX_PROOFS && (
        adding ? (
          <div className="space-y-2 rounded border border-gray-200 bg-gray-50 p-2">
            <ProofPicker files={files} onChange={setFiles} max={MAX_PROOFS - proofs.length} disabled={busy} />
            <div className="flex gap-2">
              <button type="button" onClick={upload} disabled={!files.length || busy} className="min-h-11 sm:min-h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white disabled:opacity-50">{busy ? 'Uploading…' : 'Attach'}</button>
              <button type="button" onClick={() => { setAdding(false); setFiles([]); }} className="min-h-11 sm:min-h-9 px-2 text-sm text-gray-600">Cancel</button>
            </div>
          </div>
        ) : (
          <button type="button" onClick={() => setAdding(true)} className="min-h-11 sm:min-h-0 text-xs font-medium text-blue-600 hover:text-blue-800">
            + {proofs.length ? 'Attach more proof' : 'Attach proof (photo or PDF)'}
          </button>
        )
      )}
      {(error || loadError) && <p className="text-xs text-red-700">{error || loadError}</p>}
      <Modal isOpen={!!viewing} onClose={() => setViewing(null)} title={viewing ? viewing.name : ''} size="lg">
        {viewing && (
          <div className="space-y-2">
            <img src={viewing.src} alt={viewing.name} className="mx-auto max-h-[70vh] w-auto rounded" />
            <p className="text-center text-xs text-gray-500">Attached by {viewing.uploaded_by_name || 'unknown'} · {dateTime(viewing.created_at)}</p>
          </div>
        )}
      </Modal>
    </div>
  );
};
