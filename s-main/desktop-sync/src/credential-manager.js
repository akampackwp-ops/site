const SECRET_VERSION = 3;
const FORMAT = 'electron-safeStorage-v1';

function clone(value) {
  return JSON.parse(JSON.stringify(value));
}

function createCredentialManager(adapter) {
  function hasCredential(data, id) {
    return Boolean(data?.entries?.[id]?.ciphertext);
  }

  function update(data, id, { password = '', clear = false } = {}) {
    const next = clone(data);
    if (clear) {
      delete next.entries[id];
      return next;
    }
    if (!password) return next;
    if (typeof password !== 'string' || password.length > 4096) {
      throw new Error('رمز اتصال معتبر نیست.');
    }
    if (!adapter.isAvailable()) {
      throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ رمز ذخیره نشد.');
    }
    next.entries[id] = {
      ciphertext: adapter.encrypt(password),
      format: FORMAT,
      updatedAt: new Date().toISOString()
    };
    return next;
  }

  function get(data, id) {
    const entry = data?.entries?.[id];
    if (!entry || typeof entry.ciphertext !== 'string' || entry.format !== FORMAT) return null;
    if (!adapter.isAvailable()) {
      throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ رمز اتصال قابل خواندن نیست.');
    }
    try {
      return adapter.decrypt(entry.ciphertext);
    } catch {
      throw new Error('رمز ذخیره‌شده با حساب سیستم‌عامل فعلی قابل بازگشایی نیست.');
    }
  }

  function remove(data, id) {
    const next = clone(data);
    delete next.entries[id];
    return next;
  }

  function rotate(data) {
    const ids = Object.keys(data.entries || {});
    if (!ids.length) return { data: clone(data), count: 0 };
    if (!adapter.isAvailable()) {
      throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ چرخش رمزها انجام نشد.');
    }

    // Decrypt every entry before encrypting or writing anything: failure is all-or-nothing.
    const plaintext = ids.map(id => {
      const entry = data.entries[id];
      if (!entry || typeof entry.ciphertext !== 'string' || entry.format !== FORMAT) {
        throw new Error('قالب یکی از رمزهای ذخیره‌شده پشتیبانی نمی‌شود؛ هیچ رمزی تغییر نکرد.');
      }
      try {
        return [id, adapter.decrypt(entry.ciphertext)];
      } catch {
        throw new Error('یکی از رمزهای ذخیره‌شده با حساب سیستم‌عامل فعلی قابل بازگشایی نیست؛ چرخش متوقف شد.');
      }
    });

    const next = clone(data);
    for (const [id, secret] of plaintext) {
      next.entries[id] = {
        ciphertext: adapter.encrypt(secret),
        format: FORMAT,
        updatedAt: new Date().toISOString()
      };
    }
    next.version = SECRET_VERSION;
    return { data: next, count: ids.length };
  }

  return { hasCredential, get, update, remove, rotate };
}

module.exports = { createCredentialManager, SECRET_VERSION, FORMAT };
