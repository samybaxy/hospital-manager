import React, { useState, useEffect, useCallback } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import VisitForm from './VisitForm';
import Card from '../../components/Card';
import Button from '../../components/Button';
import { useUserAccess } from '../../hooks/useUserAccess';
import { api } from '../../services/apiService';
import LabRequestForm from '../../components/LabRequestForm';
import laboratoryService from '../../services/laboratoryService';

const AddVisit = () => {
  const [submitLoading, setSubmitLoading] = useState(false);
  const [error, setError] = useState(null);
  const [initialData, setInitialData] = useState(null); // Changed to null initially
  const [loading, setLoading] = useState(true);
  // Lab tests ordered during the consultation; sent to the lab once the visit is saved
  const [labOpen, setLabOpen] = useState(false);
  const [labRequest, setLabRequest] = useState(null);
  const onLabChange = useCallback((req) => setLabRequest(req), []);
  const labTests = labOpen && labRequest ? labRequest.tests : [];
  
  const { hasAccess, role } = useUserAccess();
  const { patientId } = useParams();
  const navigate = useNavigate();

  // Fetch patient details when component mounts
  useEffect(() => {
    const fetchPatientData = async () => {
      if (!patientId) {
        navigate('/patients?error=Please select a patient first');
        return;
      }
      
      try {
        setLoading(true);
        console.log('Fetching patient data for ID:', patientId);
        const response = await api.get(`/patients/${patientId}`);
        
        if (response.data?.success) {
          const patientData = response.data.data;
          // A consultation is recorded as it happens: start from today and now
          const now = new Date();
          const pad = (n) => String(n).padStart(2, '0');
          const patientFormData = {
            patient_id: patientData.ID,
            patient_name: `${patientData.first_name} ${patientData.last_name}`,
            date: `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`,
            time: `${pad(now.getHours())}:${pad(now.getMinutes())}`,
          };
          console.log('Successfully loaded patient data:', patientFormData);
          setInitialData(patientFormData);
        } else {
          setError('Failed to load patient data');
          setInitialData({ patient_id: patientId });
        }
      } catch (err) {
        console.error('Error fetching patient data:', err);
        setError('Failed to load patient data');
        setInitialData({ patient_id: patientId });
      } finally {
        setLoading(false);
      }
    };
    
    fetchPatientData();
  }, [patientId, navigate]);

  // Handle form submission
  const handleSubmit = async (formData) => {
    if (!hasAccess('add_visitation')) {
      setError('You do not have permission to add visits');
      return;
    }

    setSubmitLoading(true);
    setError(null);

    try {
      const response = await api.post('/visitations', formData);

      if (response.data?.success) {
        // Get the ID of the newly created visit if available, or use a generic message
        const newVisitId = response.data.data?.ID || '';
        const patientName = initialData?.patient_name || `Patient #${initialData.patient_id}`;
        let successMessage = newVisitId 
          ? `Visit #${newVisitId} for ${patientName} has been added successfully` 
          : `New visit for ${patientName} has been added successfully`;

        // Lab tests ordered in the consultation go to the lab now (the lab is notified)
        if (labTests.length && newVisitId) {
          try {
            await laboratoryService.createInvestigation({
              visitation_id: newVisitId,
              tests: labTests,
              priority: labRequest.priority,
              provisional_diagnosis: labRequest.provisional_diagnosis || formData.diagnosis || '',
              request_notes: labRequest.request_notes,
            });
            successMessage += labTests.length === 1
              ? '. 1 lab test was sent to the lab.'
              : `. ${labTests.length} lab tests were sent to the lab.`;
          } catch (labErr) {
            successMessage += `. The lab request could not be sent (${labErr.response?.data?.message || labErr.message}); open the visit and choose "Request lab tests" to try again.`;
          }
        }
          
        // Redirect back to visitations page with success message
        navigate(`/visitations?success=${encodeURIComponent(successMessage)}`);
      } else {
        throw new Error(response.data?.message || 'Failed to add visit');
      }
    } catch (err) {
      console.error('Error adding visit:', err);
      setError(err.response?.data?.message || err.message || 'Failed to add visit');
    } finally {
      setSubmitLoading(false);
    }
  };

  // Check access permissions
  // add_visitation comes from GET /access, derived from the API's AccessPolicy
  if (!hasAccess('add_visitation')) {
    return (
      <div className="max-w-2xl mx-auto py-8">
        <Card>
          <div className="text-center py-8">
            <p className="text-red-600">You do not have permission to add visits.</p>
            <Button variant="secondary" className="mt-4" onClick={() => navigate('/visitations')}>
              Back to Visitations
            </Button>
          </div>
        </Card>
      </div>
    );
  }

  // Show loading indicator while patient data is being fetched
  if (loading || initialData === null) {
    return (
      <div className="flex justify-center items-center py-16">
        <div className="animate-spin rounded-full h-12 w-12 border-t-2 border-b-2 border-primary-600"></div>
        <span className="ml-3 text-gray-700">Loading patient data...</span>
      </div>
    );
  }

  return (
    <VisitForm
      initialData={initialData}
      onSubmit={handleSubmit}
      submitButtonText={labTests.length ? `Save & send ${labTests.length} lab test${labTests.length > 1 ? 's' : ''}` : 'Add Visit'}
      title="Add New Visit"
      subtitle="Record a new patient visit and consultation details"
      loading={submitLoading}
      error={error}
      validate={(form) => (
        labTests.length && !(labRequest.provisional_diagnosis || (form.diagnosis || '').trim())
          ? 'The lab needs a diagnosis: fill in the Diagnosis, or the provisional diagnosis under Lab tests.'
          : null
      )}
    >
      {hasAccess('request_lab_investigations') && (
        <section className="rounded-lg border border-blue-200 bg-blue-50/40" aria-labelledby="consult-lab-heading">
          <div className="flex flex-wrap items-center justify-between gap-3 p-4">
            <div className="min-w-0">
              <h3 id="consult-lab-heading" className="text-base font-semibold text-gray-900">Lab tests</h3>
              <p className="text-sm text-gray-600">
                {labOpen
                  ? 'Chosen tests go to the lab, and the lab is notified, as soon as you save this consultation.'
                  : 'Order investigations for this consultation. The lab is notified as soon as you save.'}
              </p>
            </div>
            <Button
              type="button"
              variant={labOpen ? 'secondary' : 'primary'}
              onClick={() => { setLabOpen((v) => !v); if (labOpen) setLabRequest(null); }}
              className="shrink-0"
            >
              {labOpen ? 'Remove lab tests' : '+ Request lab tests'}
            </Button>
          </div>
          {labOpen && (
            <div className="border-t border-blue-200 bg-white p-4 rounded-b-lg">
              <LabRequestForm embedded onChange={onLabChange} />
            </div>
          )}
        </section>
      )}
    </VisitForm>
  );
};

export default AddVisit;