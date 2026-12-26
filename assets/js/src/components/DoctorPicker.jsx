import React, { useMemo, useRef, useState } from 'react';
import Button from './Button';

const inputClass = 'block w-full min-h-11 rounded-md border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';

const load = (d) => `${d.today_count} booked today${d.waiting_count ? `, ${d.waiting_count} waiting` : ''}`;

/**
 * Type-to-search doctor picker (name or specialty). Keeps the list's order
 * (available doctors, least busy first). Arrow keys move, Enter picks, Escape
 * closes. Once picked, shows the doctor with a Change button.
 */
const DoctorPicker = ({ doctors, value, onChange, id = 'doctor-picker' }) => {
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const inputRef = useRef(null);
  const listId = `${id}-list`;

  const selected = doctors.find((d) => String(d.ID) === String(value));

  const matches = useMemo(() => {
    const words = query.trim().toLowerCase().replace(/^dr\.?\s*/, '').split(/\s+/).filter(Boolean);
    if (!words.length) return doctors;
    return doctors.filter((d) => {
      const hay = `${d.name} ${d.specialty || ''}`.toLowerCase();
      return words.every((w) => hay.includes(w));
    });
  }, [doctors, query]);

  const pick = (d) => {
    onChange(String(d.ID));
    setQuery('');
    setOpen(false);
  };

  const onKeyDown = (e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setOpen(true);
      setActive((i) => Math.min(i + 1, matches.length - 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((i) => Math.max(i - 1, 0));
    } else if (e.key === 'Enter') {
      // Never submit the booking form from here
      e.preventDefault();
      if (open && matches[active]) pick(matches[active]);
    } else if (e.key === 'Escape') {
      setOpen(false);
    }
  };

  if (selected) {
    return (
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2">
        <div className="min-w-0">
          <p className="flex flex-wrap items-center gap-x-2 font-medium break-words">
            <span className={`inline-block size-2 rounded-full ${selected.doctor_away ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true"></span>
            Dr. {selected.name}
            {selected.doctor_away && <span className="rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-800">Away</span>}
          </p>
          <p className="text-sm text-gray-500">{selected.specialty ? `${selected.specialty} · ` : ''}{load(selected)}</p>
        </div>
        <Button
          type="button"
          variant="secondary"
          onClick={() => { onChange(''); setOpen(true); setActive(0); setTimeout(() => inputRef.current && inputRef.current.focus(), 0); }}
        >
          Change
        </Button>
      </div>
    );
  }

  return (
    <div className="relative">
      <input
        ref={inputRef}
        id={id}
        type="search"
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={open && matches[active] ? `${id}-opt-${matches[active].ID}` : undefined}
        className={inputClass}
        placeholder={doctors.length ? 'Type a doctor’s name or specialty' : 'Loading doctors…'}
        value={query}
        autoComplete="off"
        onChange={(e) => { setQuery(e.target.value); setOpen(true); setActive(0); }}
        onFocus={() => setOpen(true)}
        onClick={() => setOpen(true)}
        onBlur={() => setTimeout(() => setOpen(false), 150)}
        onKeyDown={onKeyDown}
      />
      {open && doctors.length > 0 && (
        <ul
          id={listId}
          role="listbox"
          className="absolute z-20 mt-1 max-h-72 w-full overflow-y-auto divide-y divide-gray-100 rounded-md border border-gray-200 bg-white shadow-lg"
        >
          {matches.length === 0 ? (
            <li className="px-3 py-3 text-sm text-gray-500">No doctor matches “{query.trim()}”.</li>
          ) : matches.map((d, i) => (
            <li
              key={d.ID}
              id={`${id}-opt-${d.ID}`}
              role="option"
              aria-selected={i === active}
              onMouseDown={(e) => e.preventDefault()}
              onClick={() => pick(d)}
              onMouseEnter={() => setActive(i)}
              className={`flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 ${i === active ? 'bg-primary-50' : 'hover:bg-gray-50'}`}
            >
              <span className={`inline-block size-2 shrink-0 rounded-full ${d.doctor_away ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true"></span>
              <span className="min-w-0 flex-1">
                <span className="block font-medium break-words">
                  Dr. {d.name}
                  {d.doctor_away && <span className="ml-2 rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-800">Away</span>}
                </span>
                <span className="block text-xs text-gray-500 truncate">{d.specialty ? `${d.specialty} · ` : ''}{load(d)}</span>
              </span>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
};

export default DoctorPicker;
