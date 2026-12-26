/**
 * Where a notification should take this user, and the button label. Lab
 * notifications carry the request ID; appointment ones the appointment ID.
 * Doctors don't get the Appointments pages, so theirs open My Consultations.
 *
 * @returns {{ to: string, label: string } | null}
 */
export const notificationTarget = (n, hasAccess) => {
  const type = String((n && n.type) || '');
  const ref = n && (n.reference_id ?? n.ref);
  if (type.startsWith('lab_')) {
    if (!ref || !hasAccess('lab_dashboard')) return null;
    return { to: `/lab-investigations?view=${ref}`, label: type === 'lab_request' ? 'Open the request' : 'Open the report' };
  }
  if (type === 'billing') {
    if (!hasAccess('billing')) return null;
    return ref ? { to: `/billing/bills/${ref}`, label: 'Open the bill' } : { to: '/billing', label: 'Open Billing' };
  }
  if (type.startsWith('appointment')) {
    if (ref && hasAccess('appointments')) return { to: `/appointments/${ref}`, label: 'Open the appointment' };
    if (hasAccess('my_consultations')) return { to: '/consultations?tab=upcoming', label: 'Open My Consultations' };
  }
  return null;
};
