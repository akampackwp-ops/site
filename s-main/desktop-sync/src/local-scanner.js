const fs = require('node:fs/promises');
const { constants } = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { getPathDisposition, isExcluded } = require('./path-policy');

const MANIFEST_VERSION = 1;
const DEFAULT_MAX_FILES = 100000;

function sameFileState(before, after) {
  return before.size === after.size &&
    before.mtimeMs === after.mtimeMs &&
    (before.ino === undefined || after.ino === undefined || before.ino === after.ino) &&
    (before.dev === undefined || after.dev === undefined || before.dev === after.dev);
}

async function hashStableFile(filePath, expectedStat) {
  const noFollow = constants.O_NOFOLLOW || 0;
  const handle = await fs.open(filePath, constants.O_RDONLY | noFollow);
  try {
    const openedStat = await handle.stat();
    if (!openedStat.isFile() || !sameFileState(expectedStat, openedStat)) {
      throw new Error('فایل هنگام اسکن تغییر کرده یا نوع آن عوض شده است؛ اسکن را دوباره اجرا کنید.');
    }
    const hash = crypto.createHash('sha256');
    const stream = handle.createReadStream({ autoClose: false });
    for await (const chunk of stream) hash.update(chunk);
    const finalStat = await handle.stat();
    if (!sameFileState(openedStat, finalStat)) {
      throw new Error('محتوای فایل هنگام محاسبه هش تغییر کرد؛ اسکن کامل نشد.');
    }
    return hash.digest('hex');
  } finally {
    await handle.close().catch(() => {});
  }
}

async function scanLocalRoot(rootPath, policy = {}, options = {}) {
  if (typeof rootPath !== 'string' || !path.isAbsolute(rootPath)) {
    throw new Error('مسیر ریشه اسکن باید یک مسیر مطلق معتبر باشد.');
  }
  const maxFiles = options.maxFiles ?? DEFAULT_MAX_FILES;
  if (!Number.isInteger(maxFiles) || maxFiles < 1 || maxFiles > 1000000) {
    throw new Error('محدودیت تعداد فایل‌های اسکن معتبر نیست.');
  }

  const root = await fs.realpath(rootPath);
  const rootStat = await fs.stat(root);
  if (!rootStat.isDirectory()) throw new Error('مسیر انتخاب‌شده پوشه نیست.');

  function assertInsideRoot(candidate) {
    const relative = path.relative(root, candidate);
    if (relative === '..' || relative.startsWith('..' + path.sep) || path.isAbsolute(relative)) {
      throw new Error('مسیر واقعی یکی از ورودی‌ها از ریشه سایت خارج شده است؛ اسکن متوقف شد.');
    }
  }

  const entries = [];
  const counts = { files: 0, protected: 0, excluded: 0, symlinksSkipped: 0, directories: 0 };
  let totalBytes = 0;

  async function walk(directory, relativeDirectory) {
    const children = await fs.readdir(directory, { withFileTypes: true });
    children.sort((a, b) => a.name.localeCompare(b.name, 'en'));
    for (const child of children) {
      if (!child.name || child.name === '.' || child.name === '..' || child.name.includes('/') || child.name.includes('\\')) {
        throw new Error('نام یکی از ورودی‌های پوشه معتبر نیست؛ اسکن متوقف شد.');
      }
      const relativePath = relativeDirectory ? relativeDirectory + '/' + child.name : child.name;
      const absolutePath = path.join(directory, child.name);
      const stat = await fs.lstat(absolutePath);

      if (stat.isSymbolicLink() || child.isSymbolicLink()) {
        counts.symlinksSkipped++;
        continue;
      }

      if (stat.isDirectory()) {
        if (isExcluded(relativePath, policy) || isExcluded(relativePath + '/__sync_directory_probe__', policy)) {
          counts.excluded++;
          continue;
        }
        const resolvedDirectory = await fs.realpath(absolutePath);
        assertInsideRoot(resolvedDirectory);
        const verifiedDirectory = await fs.lstat(absolutePath);
        if (!verifiedDirectory.isDirectory() || verifiedDirectory.isSymbolicLink() ||
            (stat.ino && verifiedDirectory.ino && stat.ino !== verifiedDirectory.ino)) {
          throw new Error('ساختار پوشه هنگام اسکن تغییر کرده است؛ اسکن متوقف شد.');
        }
        counts.directories++;
        await walk(resolvedDirectory, relativePath);
        continue;
      }

      if (!stat.isFile()) continue;
      const disposition = getPathDisposition(relativePath, policy);
      if (disposition === 'excluded') {
        counts.excluded++;
        continue;
      }

      counts.files++;
      if (counts.files > maxFiles) {
        throw new Error('تعداد فایل‌ها از سقف امن اسکن (' + maxFiles + ') بیشتر شد؛ هیچ manifest جدیدی ذخیره نشد.');
      }

      const resolvedFile = await fs.realpath(absolutePath);
      assertInsideRoot(resolvedFile);
      const verifiedFile = await fs.lstat(absolutePath);
      if (!verifiedFile.isFile() || verifiedFile.isSymbolicLink()) {
        throw new Error('نوع فایل هنگام اسکن تغییر کرده است؛ اسکن متوقف شد.');
      }

      const entry = {
        path: relativePath,
        type: 'file',
        size: stat.size,
        mtimeMs: stat.mtimeMs,
        disposition,
        sha256: null
      };

      if (disposition === 'protected') {
        counts.protected++;
      } else {
        entry.sha256 = await hashStableFile(resolvedFile, verifiedFile);
        totalBytes += stat.size;
      }
      entries.push(entry);
    }
  }

  await walk(root, '');
  entries.sort((a, b) => a.path.localeCompare(b.path, 'en'));
  return {
    schemaVersion: MANIFEST_VERSION,
    createdAt: new Date().toISOString(),
    entries,
    summary: {
      ...counts,
      managed: counts.files - counts.protected,
      hashedBytes: totalBytes
    }
  };
}

module.exports = { MANIFEST_VERSION, DEFAULT_MAX_FILES, scanLocalRoot };
