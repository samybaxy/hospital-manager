import React, { useState } from 'react';
import Modal from './Modal';
import LabRequestForm from './LabRequestForm';
import LabResultsForm from './LabResultsForm';
import laboratoryService from '../services/laboratoryService';

/**
 * mode "request": the doctor (or an administrator) edits what was asked for. Each change
 *                 is logged and the lab is told.
 * mode "results": the lab enters or corrects results; the doctor and patient are told.
 */
const EditLabInvestigation = ({ isOpen, onClose, onSuccess, investigation = null, mode = 'request' }) => {
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);

  if (!investigation) {
    return null;
  }

  const handleSubmit = async (payload) => {
    setLoading(true);
    setError(null);
    try {
      let message;
      if (mode === 'results') {
        await laboratoryService.updateResults(investigation.ID, payload);
        message = 'Results saved. The doctor and patient have been notified.';
      } else {
        const response = await laboratoryService.updateInvestigation(investigation.ID, payload);
        const changed = response.changes ? Object.keys(response.changes).length : 0;
        message = changed ? 'Request updated. The lab has been told what changed.' : 'Nothing changed.';
      }
      onSuccess?.(message);
      onClose();
    } catch (err) {
      setError(err.response?.data?.message || err.message || 'Could not save');
    } finally {
      setLoading(false);
    }
  };

  const close = () => {
    setError(null);
    onClose();
  };

  return (
    <Modal
      isOpen={isOpen}
      onClose={close}
      title={mode === 'results' ? `Results: request #${investigation.ID}` : `Edit lab request #${investigation.ID}`}
      size="xl"
    >
      {error && <div className="mb-4 rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800" role="alert">{error}</div>}
      {mode === 'results' ? (
        <LabResultsForm investigation={investigation} onSubmit={handleSubmit} onCancel={close} loading={loading} />
      ) : (
        <LabRequestForm investigation={investigation} onSubmit={handleSubmit} onCancel={close} loading={loading} />
      )}
    </Modal>
  );
};

export default EditLabInvestigation;
