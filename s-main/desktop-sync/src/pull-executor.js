const crypto = require('node:crypto');
const fs = require('node:fs');
const fsp = require('node:fs/promises');
const path = require('node:path');
const { randomUUID } = require('node:crypto');
const { finished } = require('node:stream/promises');
const { validPath } = require('./transfer-plan');

const HASH = /^[a-f0-9]{64}$/;
const MAX_BATCH = 25;
const MAX_RETRIES = 1;

function inside(root, target) {
  const relative = path.relative(root, target);
  return relative !== '' && relative !== '..' && !relative.startsWith('..' + path.sep) && !path.isAbsolute(relative);
}

async function resolveSafeTarget(rootPath, relativePath, { createParents = false, allowMissing = true } = {}) {
  if (!validPath(relativePath)) throw new Error('مسیر مقصد محلی معتبر نیست.');
  const root = await fsp.realpath(rootPath);
  const target = path.resolve(root, ...relativePath.split('/'));
  if (!inside(root, target)) throw new Error('مسیر مقصد از ریشه سایت خارج است.');
  const parent = path.dirname(target);
  const relativeParent = path.relative(root, parent);
  let cursor = root;
  for (const part of relativeParent ? relativeParent.split(path.sep) : []) {
    cursor = path.join(cursor, part);
    try {
      const stat = await fsp.lstat(cursor);
      if (!stat.isDirectory() || stat.isSymbolicLink()) throw new Error('پوشه والد مقصد باید پوشه عادی باشد؛ symlink مجاز نیست.');
      const real = await fsp.realpath(cursor);
      if (!inside(root, real) && real !== root) throw new Error('مسیر واقعی پوشه مقصد از ریشه سایت خارج است.');
    } catch (error) {
      if (error.code !== 'ENOENT' || !createParents) throw error;
      await fsp.mkdir(cursor, { mode: 0o755 });
    }
  }
  try {
    const stat = await fsp.lstat(target);
    if (!stat.isFile() || stat.isSymbolicLink()) throw new Error('فایل مقصد باید فایل عادی باشد؛ symlink یا پوشه مجاز نیست.');
    const real = await fsp.realpath(target);
    if (!inside(root, real)) throw new Error('مسیر واقعی فایل مقصد از ریشه سایت خارج است.');
    return { root, target, exists: true, stat };
  } catch (error) {
    if (error.code === 'ENOENT' && allowMissing) return { root, target, exists: false, stat: null };
    throw error;
  }
}

async function hashLocalFile(root, relativePath) {
  const resolved = await resolveSafeTarget(root, relativePath, { allowMissing: false });
  const before = resolved.stat;
  const digest = crypto.createHash('sha256');
  let size = 0;
  for await (const chunk of fs.createReadStream(resolved.target)) { digest.update(chunk); size += chunk.length; }
  const after = await fsp.stat(resolved.target);
  if (before.size !== after.size || before.mtimeMs !== after.mtimeMs || before.ino !== after.ino || size !== after.size) {
    throw new Error('فایل محلی حین بررسی تغییر کرده است.');
  }
  return { sha256: digest.digest('hex'), size, mtimeMs: after.mtimeMs, ino: after.ino };
}

function isRetryable(error) {
  return Boolean(error && (error.retryable === true ||
    ['ETIMEDOUT','ECONNRESET','EPIPE','ECONNABORTED','ENETUNREACH','EAI_AGAIN'].includes(error.code)));
}

function assertSameFileSnapshot(stat, snapshot, message) {
  if (!stat || !snapshot || stat.size !== snapshot.size ||
      stat.mtimeMs !== snapshot.mtimeMs || stat.ino !== snapshot.ino) {
    throw new Error(message || 'فایل محلی هم‌زمان تغییر کرده است؛ عملیات متوقف شد.');
  }
}


async function downloadToTemporary(adapter, remotePath, temporaryPath, expectedHash, expectedSize) {
  const sink = fs.createWriteStream(temporaryPath, { flags:'wx', mode:0o600 });
  const writing = finished(sink);
  try {
    await adapter.download(remotePath, sink);
    if (!sink.writableEnded) sink.end();
    await writing;
    const digest = crypto.createHash('sha256');
    let size = 0;
    for await (const chunk of fs.createReadStream(temporaryPath)) { digest.update(chunk); size += chunk.length; }
    const downloaded = { sha256:digest.digest('hex'), size };
    if (downloaded.sha256 !== expectedHash || downloaded.size !== expectedSize) {
      throw new Error('راستی‌آزمایی SHA-256 یا اندازه فایل دریافت‌شده ناموفق بود.');
    }
    return downloaded;
  } catch (error) {
    sink.destroy();
    await writing.catch(() => {});
    await fsp.rm(temporaryPath, { force: true }).catch(() => {});
    throw error;
  }
}

async function executePullBatch({
  operations, localRoot, remoteRoot, adapter, backupSession,
  approvedOperationIds = [], onProgress = () => {}
}) {
  if (!Array.isArray(operations) || operations.length < 1 || operations.length > MAX_BATCH ||
      !adapter || !['exists','hash','download'].every(key => typeof adapter[key] === 'function')) {
    throw new Error('بسته Pull یا اتصال امن مبدأ معتبر نیست؛ حداکثر ۲۵ عملیات در هر بسته مجاز است.');
  }
  if (typeof remoteRoot !== 'string' || !remoteRoot.startsWith('/') || remoteRoot.includes('\\') || remoteRoot.includes('\0') || path.posix.normalize(remoteRoot) !== remoteRoot || remoteRoot.split('/').includes('..')) {
    throw new Error('ریشه مبدأ ریموت معتبر نیست.');
  }
  const approved = new Set(approvedOperationIds);
  const backupItems = new Set((backupSession?.items || [])
    .filter(item => item.side === 'local').map(item => item.operationId));
  if (operations.some(op => op.destructive && (!approved.has(op.id) || !backupItems.has(op.id)))) {
    throw new Error('هر عملیات مخرب Pull باید جداگانه تأیید و Backup محلی کامل داشته باشد.');
  }

  const results = [];
  for (const operation of operations) {
    if (!operation || operation.direction !== 'pull' ||
        !['download','delete-local','rename-local'].includes(operation.action) ||
        typeof operation.id !== 'string' || !/^[a-f0-9]{20}$/.test(operation.id) ||
        !validPath(operation.targetPath) ||
        (operation.action === 'rename-local' && (!validPath(operation.fromPath) || !validPath(operation.toPath)))) {
      throw new Error('یکی از عملیات Pull دارای مسیر یا نوع نامعتبر است؛ بسته اجرا نشد.');
    }
    if (operation.destructive && (!HASH.test(operation.expectedTargetHash || '') ||
        operation.requiresSeparateApproval !== true)) {
      throw new Error('عملیات مخرب Pull بدون hash مقصد معتبر قابل اجرا نیست.');
    }
    if (!HASH.test(operation.sourceHash || '') || !Number.isSafeInteger(operation.size) || operation.size < 0) {
      throw new Error('hash یا اندازه منبع ریموت معتبر نیست.');
    }

    const remotePath = relative => path.posix.join(remoteRoot, ...relative.split('/'));
    const sourcePath = remotePath(operation.sourcePath);
    const targetRelative = operation.action === 'rename-local' ? operation.toPath : operation.targetPath;
    const target = await resolveSafeTarget(localRoot, targetRelative, { createParents: true, allowMissing: true });
    const from = operation.action === 'rename-local'
      ? await resolveSafeTarget(localRoot, operation.fromPath, { allowMissing: false }) : null;

    let completed = false;
    let lastError;
    for (let attempt = 0; attempt <= MAX_RETRIES && !completed; attempt++) {
      try {
        if (operation.action === 'download') {
          const remoteExists = await adapter.exists(sourcePath);
          if (!remoteExists) throw new Error('فایل منبع ریموت دیگر وجود ندارد.');
          const remote = await adapter.hash(sourcePath);
          if (remote.sha256 !== operation.sourceHash || remote.size !== operation.size) {
            throw new Error('فایل منبع ریموت پس از Dry-run تغییر کرده است.');
          }
          const current = await resolveSafeTarget(localRoot, operation.targetPath, { allowMissing: true });
          if (current.exists) {
            const local = await hashLocalFile(localRoot, operation.targetPath);
            if (local.sha256 === operation.sourceHash && local.size === operation.size) {
              results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.targetPath });
              completed = true;
              break;
            }
            if (!operation.expectedTargetHash || local.sha256 !== operation.expectedTargetHash) {
              throw new Error('فایل مقصد محلی از زمان Dry-run تغییر کرده است؛ overwrite متوقف شد.');
            }
          } else if (operation.expectedTargetHash) {
            throw new Error('فایل مقصد محلی پس از Dry-run حذف شده است؛ overwrite متوقف شد.');
          }
          const tempName = '.' + path.basename(current.target) + '.sync-pull-' + randomUUID() + '.tmp';
          const temporary = path.join(path.dirname(current.target), tempName);
          await downloadToTemporary(adapter, sourcePath, temporary, operation.sourceHash, operation.size);
          try {
            const rechecked = await resolveSafeTarget(localRoot, operation.targetPath, { allowMissing: true });
            if (rechecked.exists !== current.exists) throw new Error('وضعیت فایل مقصد هنگام دریافت تغییر کرد؛ جایگزینی انجام نشد.');
            if (rechecked.exists) {
              const after = await hashLocalFile(localRoot, operation.targetPath);
              if (after.sha256 !== operation.expectedTargetHash) throw new Error('فایل مقصد هنگام دریافت تغییر کرد؛ جایگزینی انجام نشد.');
              const latestStat = await fsp.lstat(current.target);
              assertSameFileSnapshot(latestStat, after, 'فایل مقصد درست پیش از جایگزینی تغییر کرد؛ فایل جدید اعمال نشد.');
            }
            await fsp.chmod(temporary, current.exists ? (current.stat.mode & 0o777) : 0o644);
            await fsp.rename(temporary, current.target);
            const final = await hashLocalFile(localRoot, operation.targetPath);
            if (final.sha256 !== operation.sourceHash || final.size !== operation.size) {
              throw new Error('راستی‌آزمایی نهایی فایل پس از Pull ناموفق بود.');
            }
          } catch (error) {
            await fsp.rm(temporary, { force:true }).catch(() => {});
            throw error;
          }
        } else if (operation.action === 'delete-local') {
          if (await adapter.exists(sourcePath)) throw new Error('فایل ریموت هنوز وجود دارد؛ حذف محلی با طرح فعلی سازگار نیست.');
          const current = await resolveSafeTarget(localRoot, operation.targetPath, { allowMissing: true });
          if (!current.exists) {
            results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.targetPath });
            completed = true;
            break;
          }
          const local = await hashLocalFile(localRoot, operation.targetPath);
          if (local.sha256 !== operation.expectedTargetHash) throw new Error('فایل محلی پیش از حذف تغییر کرده است؛ حذف متوقف شد.');
          assertSameFileSnapshot(await fsp.lstat(current.target), local, 'فایل محلی درست پیش از حذف تغییر کرد؛ حذف متوقف شد.');
          await fsp.unlink(current.target);
          if ((await resolveSafeTarget(localRoot, operation.targetPath, { allowMissing: true })).exists) {
            throw new Error('پس از حذف، فایل محلی هنوز وجود دارد.');
          }
        } else {
          const remoteExists = await adapter.exists(sourcePath);
          if (!remoteExists) throw new Error('فایل مقصد جدید در هاست وجود ندارد.');
          const remote = await adapter.hash(sourcePath);
          if (remote.sha256 !== operation.sourceHash || remote.size !== operation.size) {
            throw new Error('فایل منبع ریموت برای rename با طرح انتقال منطبق نیست.');
          }
          const currentFrom = await resolveSafeTarget(localRoot, operation.fromPath, { allowMissing: true });
          const currentTo = await resolveSafeTarget(localRoot, operation.toPath, { allowMissing: true });
          if (!currentFrom.exists && currentTo.exists) {
            const moved = await hashLocalFile(localRoot, operation.toPath);
            if (moved.sha256 === operation.sourceHash && moved.size === operation.size) {
              results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.toPath });
              completed = true;
              break;
            }
          }
          if (!currentFrom.exists) throw new Error('فایل قدیمی محلی برای rename وجود ندارد.');
          if (currentTo.exists) throw new Error('مسیر جدید rename در لوکال از قبل وجود دارد.');
          const old = await hashLocalFile(localRoot, operation.fromPath);
          if (old.sha256 !== operation.expectedTargetHash) throw new Error('فایل مبدأ rename محلی پس از Backup تغییر کرده است.');
          assertSameFileSnapshot(await fsp.lstat(currentFrom.target), old, 'فایل قدیمی محلی درست پیش از rename تغییر کرد.');
          await fsp.rename(currentFrom.target, currentTo.target);
          const moved = await hashLocalFile(localRoot, operation.toPath);
          if (moved.sha256 !== operation.sourceHash || moved.size !== operation.size) {
            throw new Error('راستی‌آزمایی hash فایل پس از rename محلی ناموفق بود.');
          }
        }
        results.push({ id:operation.id, status:'complete', action:operation.action, path:targetRelative });
        completed = true;
      } catch (error) {
        lastError = error;
        if (attempt >= MAX_RETRIES || !isRetryable(error)) break;
      }
    }
    if (!completed) {
      results.push({ id:operation.id, status:'failed', action:operation.action, path:targetRelative,
        error:'عملیات کامل نشد؛ وضعیت فایل محلی را دوباره اسکن کن.' });
      onProgress({ completed:results.length, total:operations.length, operationId:operation.id, status:'failed' });
      throw Object.assign(new Error('اجرای Pull در یک عملیات متوقف شد؛ عملیات بعدی اجرا نشد. ' +
        (lastError?.message || 'خطای نامشخص')), { results, failedOperationId:operation.id });
    }
    onProgress({ completed:results.length, total:operations.length, operationId:operation.id, status:results.at(-1).status });
  }
  return { status:'complete', executionEnabled:true, total:operations.length, results };
}

module.exports = { executePullBatch, hashLocalFile, resolveSafeTarget, MAX_BATCH, MAX_RETRIES };
