/**
 * What to tell whoever cancelled an appointment about the patient's email
 * (PUT /appointments/:id returns patient_email: sent | no_email | failed).
 */
export const cancelEmailNote = (data, role) => {
  const status = data && data.patient_email;
  if (role === 'patient') {
    return status === 'sent' ? ' We have emailed you a confirmation.' : '';
  }
  if (status === 'sent') return ' A cancellation email was sent to the patient.';
  if (status === 'no_email') return ' The patient has no email on file, so please let them know.';
  if (status === 'failed') return ' The cancellation email could not be sent, so please let the patient know.';
  return '';
};
