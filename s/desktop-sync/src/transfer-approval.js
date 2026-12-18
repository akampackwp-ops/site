function selectDestructiveOperations(plan, fingerprint, operationIds) {
  if (!plan || plan.mode !== 'dry-run' || plan.executionEnabled !== false ||
      typeof plan.fingerprint !== 'string' || plan.fingerprint !== fingerprint ||
      !/^[a-f0-9]{64}$/.test(fingerprint)) {
    throw new Error('طرح انتقال تغییر کرده یا دیگر معتبر نیست.');
  }
  if (!Array.isArray(operationIds) || operationIds.length < 1 || operationIds.length > 500 ||
      operationIds.some(id => typeof id !== 'string' || !/^[a-f0-9]{20}$/.test(id)) ||
      new Set(operationIds).size !== operationIds.length) {
    throw new Error('فهرست عملیات انتخاب‌شده معتبر نیست.');
  }
  const selected = operationIds.map(id => plan.operations.find(item => item.id === id));
  if (selected.some(item => !item || item.destructive !== true || item.requiresSeparateApproval !== true)) {
    throw new Error('فقط عملیات مخرب موجود در همین طرح قابل تأیید هستند.');
  }
  return selected;
}

module.exports = { selectDestructiveOperations };
