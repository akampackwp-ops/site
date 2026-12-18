const crypto = require('node:crypto');
const path = require('node:path').posix;
const { Writable } = require('node:stream');
const { getPathDisposition, isExcluded } = require('./path-policy');

const MAX_FILES = 100000;
async function scanRemoteRoot(adapter, remoteRoot, policy = {}, options = {}) {
  if (!adapter || typeof adapter.list !== 'function' || typeof adapter.readStream !== 'function') throw new Error('Remote scanner adapter is incomplete.');
  if (typeof remoteRoot !== 'string' || !remoteRoot.startsWith('/') || remoteRoot.includes('\\') || remoteRoot.split('/').includes('..')) throw new Error('مسیر ریشه ریموت معتبر نیست.');
  const maxFiles = options.maxFiles ?? MAX_FILES;
  if (!Number.isInteger(maxFiles) || maxFiles < 1 || maxFiles > 1000000) throw new Error('محدودیت تعداد فایل‌های ریموت معتبر نیست.');
  const root = path.normalize(remoteRoot);
  const entries = [];
  const summary = { files: 0, protected: 0, excluded: 0, symlinksSkipped: 0, directories: 0, managed: 0, hashedBytes: 0 };
  async function walk(directory, relativeDirectory) {
    const children = await adapter.list(directory);
    if (!Array.isArray(children)) throw new Error('فهرست ریموت معتبر نیست.');
    children.sort((a,b)=>String(a.name).localeCompare(String(b.name),'en'));
    for (const child of children) {
      if (!child || typeof child.name !== 'string' || !child.name || child.name === '.' || child.name === '..' || child.name.includes('/') || child.name.includes('\\')) throw new Error('نام ورودی ریموت معتبر نیست؛ اسکن متوقف شد.');
      const relativePath = relativeDirectory ? relativeDirectory + '/' + child.name : child.name;
      const remotePath = path.join(directory, child.name);
      if (child.type === 'symlink' || child.type === 'l') { summary.symlinksSkipped++; continue; }
      if (child.type === 'directory' || child.type === 'd') {
        if (isExcluded(relativePath, policy) || isExcluded(relativePath + '/__sync_directory_probe__', policy)) { summary.excluded++; continue; }
        summary.directories++; await walk(remotePath, relativePath); continue;
      }
      if (child.type !== 'file' && child.type !== '-') continue;
      const disposition = getPathDisposition(relativePath, policy);
      if (disposition === 'excluded') { summary.excluded++; continue; }
      summary.files++;
      if (summary.files > maxFiles) throw new Error('تعداد فایل‌های ریموت از سقف امن اسکن بیشتر شد؛ manifest جدید ذخیره نشد.');
      const size = Number.isFinite(child.size) && child.size >= 0 ? child.size : null;
      const entry = { path: relativePath, type: 'file', size, mtimeMs: Number.isFinite(child.mtimeMs) ? child.mtimeMs : null, disposition, sha256: null };
      if (disposition === 'protected') summary.protected++;
      else {
        const hash = crypto.createHash('sha256'); let bytes = 0;
        const sink = new Writable({ write(chunk, enc, callback) { hash.update(chunk); bytes += chunk.length; callback(); } });
        await adapter.readStream(remotePath, sink);
        if (size !== null && bytes !== size) throw new Error('اندازه فایل ریموت هنگام اسکن تغییر کرده است؛ اسکن کامل نشد.');
        entry.sha256 = hash.digest('hex'); summary.hashedBytes += bytes; summary.managed++;
      }
      entries.push(entry);
    }
  }
  await walk(root, '');
  entries.sort((a,b)=>a.path.localeCompare(b.path,'en'));
  return { schemaVersion: 1, createdAt: new Date().toISOString(), source: 'remote', entries, summary };
}
module.exports = { scanRemoteRoot, MAX_FILES };
