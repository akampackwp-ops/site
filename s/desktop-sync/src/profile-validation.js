const path = require('node:path');
const fs = require('node:fs/promises');

function text(value, field, max = 500) {
  if (typeof value !== 'string' || value.length > max) throw new Error(`مقدار فیلد «${field}» معتبر نیست.`);
  return value.trim();
}

function normalizeProfile(input) {
  if (!input || typeof input !== 'object' || Array.isArray(input)) throw new Error('اطلاعات سایت معتبر نیست.');
  const name = text(input.name, 'نام سایت', 80);
  const localRoot = text(input.localRoot, 'مسیر لوکال', 2048);
  const publicUrl = text(input.publicUrl || '', 'آدرس سایت', 2048);
  const transport = input.transport || 'sftp';
  if (!['sftp', 'ftps'].includes(transport)) throw new Error('FTP ناامن پشتیبانی نمی‌شود؛ از SFTP یا FTPS استفاده کن.');
  const remoteHost = text(input.remoteHost || '', 'میزبان هاست', 255);
  const remoteRoot = text(input.remoteRoot || '', 'مسیر مقصد', 2048);
  const username = text(input.username || '', 'نام کاربری', 255);
  const portValue = Number(input.port || (transport === 'sftp' ? 22 : 21));
  if (!name || !localRoot) throw new Error('نام سایت و پوشه لوکال الزامی هستند.');
  if (!path.isAbsolute(localRoot)) throw new Error('مسیر پوشه لوکال باید مطلق باشد.');
  if (/[\u0000-\u001f]/.test(localRoot)) throw new Error('مسیر لوکال شامل نویسه غیرمجاز است.');
  if (!Number.isInteger(portValue) || portValue < 1 || portValue > 65535) throw new Error('شماره پورت باید بین 1 تا 65535 باشد.');
  if (publicUrl) {
    let parsed;
    try { parsed = new URL(publicUrl); } catch { throw new Error('آدرس عمومی سایت معتبر نیست.'); }
    if (!['http:', 'https:'].includes(parsed.protocol) || !parsed.hostname || parsed.username || parsed.password) {
      throw new Error('آدرس عمومی فقط باید یک URL معتبر HTTP یا HTTPS باشد.');
    }
  }
  if (remoteHost && (/[\s/@\\]/.test(remoteHost) || remoteHost.includes('://'))) {
    throw new Error('میزبان هاست باید فقط نام دامنه یا IP باشد.');
  }
  if (remoteRoot && (!remoteRoot.startsWith('/') || remoteRoot.includes('\\') || /[\u0000-\u001f]/.test(remoteRoot) || remoteRoot.split('/').includes('..'))) {
    throw new Error('مسیر مقصد ریموت باید مطلق و بدون بخش‌های پیمایش والد باشد.');
  }
  return { name, localRoot, publicUrl, transport, remoteHost: remoteHost.toLowerCase(), port: portValue, remoteRoot, username };
}

function normalizeLocalKey(value, platform = process.platform) {
  const resolved = path.resolve(value).replace(/[\\/]+$/, '') || path.parse(path.resolve(value)).root;
  return platform === 'win32' ? resolved.toLocaleLowerCase('en-US') : resolved;
}

function normalizeRemoteKey(profile) {
  if (!profile.remoteHost || !profile.remoteRoot) return null;
  return [profile.transport, profile.remoteHost.toLowerCase(), profile.port, profile.username, path.posix.normalize(profile.remoteRoot)]
    .join('|');
}

async function canonicalLocalRoot(value) {
  const real = await fs.realpath(path.resolve(value));
  const stat = await fs.stat(real);
  if (!stat.isDirectory()) throw new Error('مسیر انتخاب‌شده پوشه نیست.');
  return real;
}

function assertNoDuplicate(profiles, candidate, candidateId) {
  const localKey = normalizeLocalKey(candidate.localRoot);
  const remoteKey = normalizeRemoteKey(candidate);
  for (const item of profiles) {
    if (item.id === candidateId) continue;
    if (normalizeLocalKey(item.localRoot) === localKey) {
      throw new Error(`این پوشه لوکال قبلاً برای سایت «${item.name}» ثبت شده است.`);
    }
    const existingRemote = normalizeRemoteKey(item);
    if (remoteKey && existingRemote && remoteKey === existingRemote) {
      throw new Error(`این مقصد ریموت قبلاً برای سایت «${item.name}» ثبت شده است.`);
    }
  }
}

module.exports = { normalizeProfile, normalizeLocalKey, normalizeRemoteKey, canonicalLocalRoot, assertNoDuplicate };
