/**
 * Shared lab helpers: priorities, date presets for the worklist, reference ranges.
 * The range logic mirrors LabInvestigation::flagResults() on the server.
 */

export const PRIORITIES = [
  { value: 'routine', label: 'Routine', badge: 'bg-gray-100 text-gray-700' },
  { value: 'urgent', label: 'Urgent', badge: 'bg-orange-100 text-orange-800' },
  { value: 'stat', label: 'STAT', badge: 'bg-red-600 text-white' },
];

export const priorityInfo = (value) => PRIORITIES.find((p) => p.value === value) || PRIORITIES[0];

export const STATUS_LABELS = {
  requested: 'Requested',
  sample_collected: 'Sample collected',
  in_progress: 'In progress',
  completed: 'Completed',
  verified: 'Verified',
  cancelled: 'Cancelled',
};

export const OUTSTANDING = ['requested', 'sample_collected', 'in_progress'];

// ------------------------------------------------------------------ dates

const pad = (n) => String(n).padStart(2, '0');
/** Local calendar date as Y-m-d (not toISOString, which is UTC and can be a day off). */
export const ymd = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;

const addDays = (date, days) => {
  const d = new Date(date);
  d.setDate(d.getDate() + days);
  return d;
};

export const DATE_PRESETS = [
  { value: 'any', label: 'Any date' },
  { value: 'today', label: 'Today' },
  { value: 'yesterday', label: 'Yesterday' },
  { value: 'last7', label: 'Last 7 days' },
  { value: 'this_week', label: 'This week' },
  { value: 'this_month', label: 'This month' },
  { value: 'last_month', label: 'Last month' },
  { value: 'last30', label: 'Last 30 days' },
  { value: 'custom', label: 'Custom range…' },
];

/**
 * { from, to } (Y-m-d, inclusive) for a preset. Weeks start on Monday.
 * @param {string} preset
 * @param {Date} [now]
 */
export const presetRange = (preset, now = new Date()) => {
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  switch (preset) {
    case 'today':
      return { from: ymd(today), to: ymd(today) };
    case 'yesterday': {
      const y = addDays(today, -1);
      return { from: ymd(y), to: ymd(y) };
    }
    case 'last7':
      return { from: ymd(addDays(today, -6)), to: ymd(today) };
    case 'last30':
      return { from: ymd(addDays(today, -29)), to: ymd(today) };
    case 'this_week': {
      const monday = addDays(today, -((today.getDay() + 6) % 7));
      return { from: ymd(monday), to: ymd(today) };
    }
    case 'this_month':
      return { from: ymd(new Date(today.getFullYear(), today.getMonth(), 1)), to: ymd(today) };
    case 'last_month': {
      const first = new Date(today.getFullYear(), today.getMonth() - 1, 1);
      const last = new Date(today.getFullYear(), today.getMonth(), 0);
      return { from: ymd(first), to: ymd(last) };
    }
    default:
      return { from: '', to: '' };
  }
};

/** Which date a range applies to, as the server decides it ("auto"). */
export const dateFieldFor = (status) =>
  ['completed', 'verified'].includes(status) ? 'result date' : 'request date';

/** "3h ago", "2d ago": how long a request has been waiting. */
export const waitingFor = (dateString, now = new Date()) => {
  if (!dateString) return '';
  const then = new Date(String(dateString).replace(' ', 'T'));
  if (Number.isNaN(then.getTime())) return '';
  const minutes = Math.max(0, Math.round((now - then) / 60000));
  if (minutes < 60) return `${minutes}m`;
  const hours = Math.round(minutes / 60);
  if (hours < 48) return `${hours}h`;
  return `${Math.round(hours / 24)}d`;
};

export const formatDateTime = (dateString) => {
  if (!dateString) return '';
  const date = new Date(String(dateString).replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) return dateString;
  return date.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
};

/** "34y · F" */
export const patientSummary = (lab) => {
  const bits = [];
  if (lab && lab.patient_age) bits.push(`${lab.patient_age}y`);
  if (lab && lab.patient_gender) bits.push(String(lab.patient_gender).charAt(0).toUpperCase());
  return bits.join(' · ');
};

// ------------------------------------------------------------------ ranges

/**
 * The applicable {min, max} of a range: plain, by sex (male/female) or by age group
 * (adult/child, child under 18).
 */
export const pickRange = (range, gender, age) => {
  if (!range || typeof range !== 'object') return null;
  const sex = String(gender || '').toLowerCase();
  const group = age !== undefined && age !== null && age !== '' && Number(age) < 18 ? 'child' : 'adult';
  let picked = range;
  for (const key of [sex, group, 'adult']) {
    if (key && range[key] && typeof range[key] === 'object') {
      picked = range[key];
      break;
    }
  }
  const min = Number(picked.min);
  const max = Number(picked.max);
  if (picked.min === undefined || picked.max === undefined || Number.isNaN(min) || Number.isNaN(max)) return null;
  return { min, max };
};

export const rangeText = (range, gender, age) => {
  const r = pickRange(range, gender, age);
  return r ? `${r.min} – ${r.max}` : '';
};

/** H / L / HH / LL / '' for a numeric value against its ranges. */
export const autoFlag = (value, param, gender, age) => {
  if (value === '' || value === null || value === undefined) return '';
  // Pick-list results (e.g. malaria film "Seen"): anything but a normal value is abnormal
  if (Array.isArray(param.normal_values) && param.normal_values.length && Number.isNaN(Number(value))) {
    const normal = param.normal_values.map((v) => String(v).toLowerCase());
    return normal.includes(String(value).trim().toLowerCase()) ? 'N' : 'A';
  }
  const n = Number(value);
  if (Number.isNaN(n)) return '';
  const critical = pickRange(param.critical_range, gender, age);
  if (critical && (n < critical.min || n > critical.max)) return n < critical.min ? 'LL' : 'HH';
  const normal = pickRange(param.reference_range, gender, age);
  if (normal && (n < normal.min || n > normal.max)) return n < normal.min ? 'L' : 'H';
  return normal ? 'N' : '';
};

export const FLAG_STYLES = {
  HH: 'bg-red-600 text-white',
  LL: 'bg-red-600 text-white',
  H: 'bg-orange-100 text-orange-800',
  L: 'bg-orange-100 text-orange-800',
  A: 'bg-orange-100 text-orange-800',
  N: 'bg-green-100 text-green-800',
};

/**
 * Stored results as a list of parameters, whatever shape they were saved in:
 * {parameters: [...]}, {CODE: {param: {...}}}, or {param: {...}}.
 */
export const resultParameters = (results) => {
  let r = results;
  if (typeof r === 'string') {
    try { r = JSON.parse(r); } catch (e) { return []; }
  }
  if (!r || typeof r !== 'object') return [];
  if (Array.isArray(r.parameters)) return r.parameters;
  const out = [];
  Object.entries(r).forEach(([key, value]) => {
    if (!value || typeof value !== 'object') return;
    if ('value' in value) {
      out.push({ name: key, ...value });
    } else {
      Object.entries(value).forEach(([name, param]) => {
        if (param && typeof param === 'object') out.push({ name, ...param });
      });
    }
  });
  return out;
};
