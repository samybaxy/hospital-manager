import React, { useState } from 'react';
import Modal from './Modal';
import LabRequestForm from './LabRequestForm';
import laboratoryService from '../services/laboratoryService';

/**
 * A doctor asks the lab for tests for one visit. All chosen tests go in one request,
 * so the lab gets one notification for them.
 */
const AddLabInvestigation = ({ isOpen, onClose, onSuccess, visitationId = null }) => {
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);

  const handleSubmit = async (payload) => {
    setLoading(true);
    setError(null);
    try {
      const response = await laboratoryService.createInvestigation(payload);
      onSuccess?.(response.investigations || [response.data], response.message);
      onClose();
    } catch (err) {
      setError(err.response?.data?.message || err.message || 'Could not send the request to the lab');
    } finally {
      setLoading(false);
    }
  };

  const close = () => {
    setError(null);
    onClose();
  };

  return (
    <Modal isOpen={isOpen} onClose={close} title="Request lab tests" size="xl">
      {error && <div className="mb-4 rounded-md bg-red-50 border border-red-200 p-3 text-sm text-red-800" role="alert">{error}</div>}
      {!visitationId ? (
        <p className="text-sm text-gray-600">Lab tests are requested from a visit. Open the patient's visit and choose "Request lab tests".</p>
      ) : (
        <LabRequestForm visitationId={visitationId} onSubmit={handleSubmit} onCancel={close} loading={loading} />
      )}
    </Modal>
  );
};

export default AddLabInvestigation;
